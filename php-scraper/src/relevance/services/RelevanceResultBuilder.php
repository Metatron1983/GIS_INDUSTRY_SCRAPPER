<?php

namespace GispScraper\relevance\services;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\dto\DocumentsContentComparisonResult;

/**
 * @file
 * Сборщик итогового результата проверки актуальности документа.
 *
 * Содержит три роли, все — чистая логика без внешних зависимостей:
 *
 *   1. Сравнить две даты (дата первичного источника и дата эталона)
 *      и определить статус: «актуален» при совпадении, «не актуален»
 *      при расхождении.
 *   2. Собрать DocumentRelevanceResult — единый DTO результата,
 *      который затем сохраняется RelevanceChecker'ом в таблицы
 *      document_relevance и measure_texts.
 *   3. Собрать результат по сравнению содержимого (buildByContent()) —
 *      для случаев, когда дату не удалось извлечь и сценарий сравнил
 *      сам текст документов: статус выставляется по совпадению
 *      содержимого, схожесть и режим сравнения пишутся в комментарий.
 *
 * Дополнительно собирает DTO со статусом «ошибка» — для случаев,
 * когда одну из дат получить не удалось или при обработке документа
 * произошёл сбой. Это отдельный метод buildError(), чтобы не
 * смешивать нормальный результат и ошибку.
 *
 * Не знает, откуда пришла каждая из дат: это забота оркестратора
 * сценария. Не знает про правовые системы, ГИСП, файлы и сайты.
 * Используется всеми offline_update-сценариями через композицию.
 */

/**
 * Класс RelevanceResultBuilder — сравнение дат и сборка DTO.
 */
final class RelevanceResultBuilder
{
    /**
     * Сравнивает две даты и собирает результат со статусом
     * «актуален» или «не актуален».
     *
     * Обе даты должны быть непустыми строками. Если хотя бы одна
     * из них null — это ошибка бизнес-логики выше по стеку:
     * оркестратор обязан вызвать buildError() в этом случае.
     * Тип аргументов это гарантирует.
     *
     * @param string      $measureId      ID меры в ГИСП.
     * @param string      $documentName   Название документа из карточки ГИСП.
     * @param string      $gispUrl        Ссылка на документ в ГИСП (из JSON).
     * @param string      $scenario       Имя сценария проверки актуальности.
     * @param string      $dateFromGisp   Дата из первичного источника (не null).
     * @param string      $dateFromTarget Дата из эталона (не null).
     * @param string|null $sourceUrl      Ссылка на источник эталона (URL правовой системы и т.п.).
     * @param string|null $textContent    Текст эталонной редакции для последующей передачи в LLM.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function build(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        string $dateFromGisp,
        string $dateFromTarget,
        ?string $sourceUrl,
        ?string $textContent
    ): DocumentRelevanceResult {
        $typeFromGisp = DocumentValueResolver::type($dateFromGisp);
        $typeFromTarget = DocumentValueResolver::type($dateFromTarget);

        // Сравнивать можно только однотипные значения: дату с датой,
        // номер редакции с номером редакции, номер документа с номером.
        if ($typeFromGisp !== $typeFromTarget) {
            return new DocumentRelevanceResult(
                measureId: $measureId,
                documentName: $documentName,
                gispUrl: $gispUrl,
                scenario: $scenario,
                dateFromGisp: $dateFromGisp,
                dateFromTarget: $dateFromTarget,
                status: DocumentRelevanceResult::STATUS_ERROR,
                sourceUrl: $sourceUrl,
                comment: "Сравнить нечем: у первичного источника — "
                    . $this->typeLabel($typeFromGisp) . " ({$dateFromGisp}), "
                    . 'у эталона — ' . $this->typeLabel($typeFromTarget)
                    . " ({$dateFromTarget})",
                textContent: $textContent,
            );
        }

        $valuesMatch = $typeFromGisp === DocumentValueResolver::TYPE_EDITION
            ? $this->compareEditions($dateFromGisp, $dateFromTarget) === 0
            : $dateFromGisp === $dateFromTarget;

        $status = $valuesMatch
            ? DocumentRelevanceResult::STATUS_ACTUAL
            : DocumentRelevanceResult::STATUS_OUTDATED;

        $comment = $valuesMatch
            ? null
            : 'Значение первичного источника (' . $dateFromGisp . ') не совпадает '
                . 'со значением эталона (' . $dateFromTarget . ')';

        // Колонки значений строковые: пишем и дату, и номер редакции,
        // и номер документа — иначе кеш и отчёт теряют значение.
        $storedFromGisp = $dateFromGisp;
        $storedFromTarget = $dateFromTarget;

        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: $storedFromGisp,
            dateFromTarget: $storedFromTarget,
            status: $status,
            sourceUrl: $sourceUrl,
            comment: $comment,
            textContent: $textContent,
        );
    }

    /**
     * Человекочитаемый тип значения для комментария.
     *
     * @param string $type Тип значения.
     * @return string
     */
    private function typeLabel(string $type): string
    {
        return match ($type) {
            DocumentValueResolver::TYPE_DATE => 'дата',
            DocumentValueResolver::TYPE_EDITION => 'номер редакции',
            default => 'номер документа',
        };
    }

    /**
     * Сравнивает номера редакций числово: 8.0 > 5.0, 10.1 > 8.9.
     *
     * @param string $a Первая редакция.
     * @param string $b Вторая редакция.
     * @return int -1, 0 или 1.
     */
    private function compareEditions(string $a, string $b): int
    {
        $partsA = explode('.', str_replace(',', '.', $a));
        $partsB = explode('.', str_replace(',', '.', $b));
        $length = max(count($partsA), count($partsB));

        for ($i = 0; $i < $length; $i++) {
            $numberA = (int) ($partsA[$i] ?? 0);
            $numberB = (int) ($partsB[$i] ?? 0);

            if ($numberA !== $numberB) {
                return $numberA <=> $numberB;
            }
        }

        return 0;
    }

    /**
     * Собирает результат с явно заданным статусом.
     *
     * Нужен, когда статус документа известен из внешнего источника
     * (детектор правовой системы: «документ утратил силу», «отменён»,
     * «недействующая редакция»). В этом случае статус сильнее
     * сравнения дат: документ не может быть актуальным, даже если
     * даты совпали. Даты передаются как есть, в том числе null.
     *
     * @param string      $measureId      ID меры в ГИСП.
     * @param string      $documentName   Название документа из карточки ГИСП.
     * @param string      $gispUrl        Ссылка на документ в ГИСП (из JSON).
     * @param string      $scenario       Имя сценария проверки актуальности.
     * @param string|null $dateFromGisp   Дата из первичного источника (может быть null).
     * @param string|null $dateFromTarget Дата из эталона (может быть null).
     * @param string      $status         Статус (STATUS_ACTUAL или STATUS_OUTDATED).
     * @param string|null $comment        Комментарий источника статуса.
     * @param string|null $sourceUrl      Ссылка на источник эталона.
     * @param string|null $textContent    Текст эталонной редакции для LLM.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function buildWithStatus(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        ?string $dateFromGisp,
        ?string $dateFromTarget,
        string $status,
        ?string $comment,
        ?string $sourceUrl,
        ?string $textContent
    ): DocumentRelevanceResult {
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: $dateFromGisp,
            dateFromTarget: $dateFromTarget,
            status: $status,
            sourceUrl: $sourceUrl,
            comment: $this->appendDatesNote($comment, $dateFromGisp, $dateFromTarget),
            textContent: $textContent,
        );
    }

    /**
     * Дописывает к комментарию результат сравнения дат.
     *
     * Нужен для результатов с явным статусом: статус берётся из
     * детектора правовой системы, но даты всё равно сравниваются —
     * чтобы оператор видел, что парсер извлёк их корректно.
     *
     * @param string|null $comment        Комментарий источника статуса.
     * @param string|null $dateFromGisp   Дата из первичного источника.
     * @param string|null $dateFromTarget Дата из эталона.
     * @return string Комментарий с результатом сравнения дат.
     */
    private function appendDatesNote(
        ?string $comment,
        ?string $dateFromGisp,
        ?string $dateFromTarget
    ): string {
        $parts = [];
        if ($dateFromGisp !== null) {
            $parts[] = "дата из файла: {$dateFromGisp}";
        }
        if ($dateFromTarget !== null) {
            $parts[] = "дата эталона: {$dateFromTarget}";
        }

        if ($parts === []) {
            return (string) $comment;
        }

        $dates = implode(', ', $parts);
        $verdict = ($dateFromGisp !== null && $dateFromTarget !== null)
            ? ($dateFromGisp === $dateFromTarget ? 'совпадают' : 'расходятся')
            : 'сравнение невозможно';
        $note = "{$dates} — {$verdict}";
        $base = trim((string) $comment);

        return $base === '' ? $note : "{$base}. {$note}";
    }

    /**
     * Собирает результат по сравнению содержимого документов.
     *
     * Используется, когда дату не удалось извлечь хотя бы из одного
     * документа и сравнение дат невозможно: сценарий сравнил сам
     * текст. Статус выставляется по результату сравнения, в комментарий
     * пишется, чего не хватило для сравнения дат, совпало ли содержимое
     * и с какой схожестью — чтобы оператор понимал основание статуса.
     *
     * Даты передаются как есть, в том числе null: одна из них может
     * быть известна (например, дата из файла ГИСП есть, а с другого
     * сайта нет).
     *
     * @param string      $measureId      ID меры в ГИСП.
     * @param string      $documentName   Название документа из карточки ГИСП.
     * @param string      $gispUrl        Ссылка на документ в ГИСП (из JSON).
     * @param string      $scenario       Имя сценария проверки актуальности.
     * @param string|null $dateFromGisp   Дата из файла ГИСП (может быть null).
     * @param string|null $dateFromTarget Дата с другого сайта (может быть null).
     * @param bool        $contentMatches Совпало ли содержимое документов.
     * @param float       $similarity     Схожесть содержимого в процентах (0–100).
     * @param string      $mode           Режим сравнения (точное или по порогу, см. DocumentsContentComparisonResult::MODE_*).
     * @param string|null $sourceUrl      Ссылка на скачанный документ с другого сайта.
     * @param string|null $textContent    Текст документа с другого сайта для последующей передачи в LLM.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function buildByContent(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        ?string $dateFromGisp,
        ?string $dateFromTarget,
        bool $contentMatches,
        float $similarity,
        string $mode,
        ?string $sourceUrl,
        ?string $textContent
    ): DocumentRelevanceResult {
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: $dateFromGisp,
            dateFromTarget: $dateFromTarget,
            status: $contentMatches
                ? DocumentRelevanceResult::STATUS_ACTUAL
                : DocumentRelevanceResult::STATUS_OUTDATED,
            sourceUrl: $sourceUrl,
            comment: $this->buildContentComment(
                $dateFromGisp,
                $dateFromTarget,
                $contentMatches,
                $similarity,
                $mode
            ),
            textContent: $textContent,
        );
    }

    /**
     * Собирает комментарий к результату сравнения содержимого.
     *
     * @param string|null $dateFromGisp   Дата из файла ГИСП (может быть null).
     * @param string|null $dateFromTarget Дата с другого сайта (может быть null).
     * @param bool        $contentMatches Совпало ли содержимое документов.
     * @param float       $similarity     Схожесть содержимого в процентах.
     * @param string      $mode           Режим сравнения (MODE_EXACT или MODE_OCR).
     * @return string Комментарий для оператора.
     */
    private function buildContentComment(
        ?string $dateFromGisp,
        ?string $dateFromTarget,
        bool $contentMatches,
        float $similarity,
        string $mode
    ): string {
        if ($dateFromGisp !== null && $dateFromTarget === null) {
            $dateNote = 'Дата с другого сайта не извлечена';
        } elseif ($dateFromGisp === null && $dateFromTarget !== null) {
            $dateNote = 'Дата из файла ГИСП не извлечена';
        } else {
            $dateNote = 'Даты документов не извлечены';
        }

        $modeNote = $mode === DocumentsContentComparisonResult::MODE_OCR
            ? 'скан, сравнение по порогу'
            : 'точное сравнение текста';

        $verdict = $contentMatches
            ? 'содержимое совпадает'
            : 'содержимое различается';

        return "{$dateNote}. Сравнение по содержимому: {$verdict}, "
            . "схожесть {$similarity}% ({$modeNote})";
    }

    /**
     * Собирает результат «актуален без сравнения».
     *
     * Нужен сценариям, где внешний источник считается актуальным по
     * определению: сравнение с ГИСП не выполняется. Даты остаются
     * null, текст страницы или файла передаётся для LLM.
     *
     * @param string      $measureId    ID меры в ГИСП.
     * @param string      $documentName Название документа из карточки ГИСП.
     * @param string      $gispUrl      Ссылка на документ в ГИСП (из JSON).
     * @param string      $scenario     Имя сценария проверки актуальности.
     * @param string|null $sourceUrl    Ссылка на источник контента.
     * @param string|null $textContent  Текст для LLM.
     * @param string|null $comment      Комментарий для оператора.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function buildActualWithoutComparison(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        ?string $sourceUrl,
        ?string $textContent,
        ?string $comment = null
    ): DocumentRelevanceResult {
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: null,
            dateFromTarget: null,
            status: DocumentRelevanceResult::STATUS_ACTUAL,
            sourceUrl: $sourceUrl,
            comment: $comment,
            textContent: $textContent,
        );
    }

    /**
     * Собирает результат со статусом «ошибка».
     *
     * Используется, когда обработка документа не удалась: не задан
     * обязательный параметр, не удалось получить дату из первичного
     * источника или из эталона, произошёл сбой в парсере правовой
     * системы. Даты в DTO не передаются (null), sourceUrl и
     * textContent тоже null — их неоткуда взять.
     *
     * @param string $measureId    ID меры в ГИСП.
     * @param string $documentName Название документа из карточки ГИСП.
     * @param string $gispUrl      Ссылка на документ в ГИСП (из JSON).
     * @param string $scenario     Имя сценария проверки актуальности.
     * @param string $comment      Причина ошибки (для оператора).
     * @return DocumentRelevanceResult Результат со статусом «ошибка».
     */
    public function buildError(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        string $comment
    ): DocumentRelevanceResult {
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: null,
            dateFromTarget: null,
            status: DocumentRelevanceResult::STATUS_ERROR,
            sourceUrl: null,
            comment: $comment,
            textContent: null,
        );
    }
}
