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
        $datesMatch = $dateFromGisp === $dateFromTarget;

        $status = $datesMatch
            ? DocumentRelevanceResult::STATUS_ACTUAL
            : DocumentRelevanceResult::STATUS_OUTDATED;

        $comment = $datesMatch
            ? null
            : "Дата из первичного источника ({$dateFromGisp}) не совпадает "
            . "с датой из эталона ({$dateFromTarget})";

        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: $dateFromGisp,
            dateFromTarget: $dateFromTarget,
            status: $status,
            sourceUrl: $sourceUrl,
            comment: $comment,
            textContent: $textContent,
        );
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
