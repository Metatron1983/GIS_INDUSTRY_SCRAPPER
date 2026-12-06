<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_link_doc;

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\DirectFileDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\RemoteFilesDateProvider;
use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_Link_DOC.
 *
 * Сценарий: в карточке ГИСП документ оформлен прямой ссылкой на файл
 * (PDF, DOCX и т.п.) на внешнем сайте, не в хранилище ГИСП, не на ФРП
 * и не в правовой системе. Актуальность файла неизвестна.
 *
 * Парсер — тонкий оркестратор, комбинирующий готовые компоненты:
 *
 *   - DirectFileDateProvider (B′) — скачивает файл по GISP_url,
 *     извлекает дату, кладёт файл в папку меры и дописывает сведения
 *     в documents. Если дату извлечь не удалось, берётся
 *     params.current_doc_date;
 *   - эталон — два подсценария, выбор по params.document_url:
 *       * document_url заполнен — правовая система (C
 *         LegalSystemDateProvider): дата редакции, статус и текст;
 *         файлы не скачиваются;
 *       * document_url пуст — страница стороннего сайта по
 *         params.target_url (B RemoteFilesDateProvider в режиме
 *         resolveFromOtherSite): сбор ссылок, максимальная дата;
 *   - RelevanceResultBuilder (D) — сравнение дат и сборка DTO.
 *
 * Статус правовой системы сильнее дат: если детектор сообщает
 * «утратил силу», «отменён» или «недействующая редакция», итог —
 * «не актуален» с комментарием детектора. Даты при этом всё равно
 * извлекаются и сравниваются — результат сравнения дописывается в
 * комментарий, чтобы было видно, что парсер отработал корректно.
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 */
final class LegalActOfflineUpdateLinkDocParser implements ParserInterface
{
    /**
     * Приставка к имени файла, скачанного с целевой страницы.
     *
     * Файл кладётся в ту же папку меры, где уже лежит файл по GISP_url.
     * Без приставки имя совпало бы, и файл ГИСП-стороны был бы затёрт.
     */
    private const TARGET_FILE_PREFIX = 'current_';

    /**
     * Поставщик файла и даты по прямой ссылке (подмодель B′).
     * @var DirectFileDateProvider
     */
    private DirectFileDateProvider $directFileDateProvider;

    /**
     * Поставщик файла и даты со страницы стороннего сайта (подмодель B).
     * @var RemoteFilesDateProvider
     */
    private RemoteFilesDateProvider $remoteFilesDateProvider;

    /**
     * Поставщик даты и статуса из правовой системы (подмодель C).
     * @var LegalSystemDateProvider
     */
    private LegalSystemDateProvider $legalSystemDateProvider;

    /**
     * Извлекатель дат для разбора params.current_doc_date.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Читатель текста из файлов (для передачи текста в LLM).
     * @var FileTextReader
     */
    private FileTextReader $fileTextReader;

    /**
     * Сборщик результата: сравнение дат и DTO.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Конструктор.
     *
     * @param DirectFileDateProvider  $directFileDateProvider  Поставщик файла и даты по прямой ссылке.
     * @param RemoteFilesDateProvider $remoteFilesDateProvider Поставщик файла и даты со страницы сайта.
     * @param LegalSystemDateProvider $legalSystemDateProvider Поставщик даты и статуса из правовой системы.
     * @param DateExtractor           $dateExtractor           Извлекатель дат.
     * @param FileTextReader          $fileTextReader          Читатель текста из файлов.
     * @param RelevanceResultBuilder  $resultBuilder           Сборщик итогового DTO.
     */
    public function __construct(
        DirectFileDateProvider $directFileDateProvider,
        RemoteFilesDateProvider $remoteFilesDateProvider,
        LegalSystemDateProvider $legalSystemDateProvider,
        DateExtractor $dateExtractor,
        FileTextReader $fileTextReader,
        RelevanceResultBuilder $resultBuilder
    ) {
        $this->directFileDateProvider = $directFileDateProvider;
        $this->remoteFilesDateProvider = $remoteFilesDateProvider;
        $this->legalSystemDateProvider = $legalSystemDateProvider;
        $this->dateExtractor = $dateExtractor;
        $this->fileTextReader = $fileTextReader;
        $this->resultBuilder = $resultBuilder;
    }

    /**
     * Обрабатывает один документ сценария legal_act_offline_update_Link_DOC.
     *
     * Шаги:
     *   1. Скачать файл по GISP_url (B′) и получить дату; при неудаче —
     *      params.current_doc_date.
     *   2. Определить эталон: правовая система (document_url заполнен)
     *      или страница стороннего сайта (target_url).
     *   3. Статус правовой системы «не актуален» — итог «не актуален»
     *      с комментарием; даты всё равно сравниваются и попадают в
     *      комментарий.
     *   4. Иначе — сравнить две даты (D).
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function parse(
        string $measureId,
        array $documentConfig,
        array $cardDocument
    ): DocumentRelevanceResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        $scenario = (string) ($documentConfig['scenario'] ?? 'legal_act_offline_update_Link_DOC');
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $params = $documentConfig['params'] ?? [];

        // ШАГ 1. Файл по GISP_url и его дата (B′).
        $gispResult = $this->directFileDateProvider->resolveGispFile(
            $measureId,
            $documentConfig,
            $cardDocument,
            $gispUrl
        );

        if ($gispResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $gispResult->errorComment
            );
        }

        $dateFromGisp = $gispResult->date;
        if ($dateFromGisp === null) {
            $dateFromGisp = $this->resolveCurrentDocDate($params['current_doc_date'] ?? null);
            if ($dateFromGisp !== null) {
                Logger::log(
                    "LegalActOfflineUpdateLinkDoc [{$measureId}]: дата файла по GISP_url "
                        . "взята из params.current_doc_date: {$dateFromGisp}"
                );
            }
        }

        // ШАГ 2. Режим правовой системы: document_url заполнен.
        $documentUrl = trim((string) ($params['document_url'] ?? ''));
        if ($documentUrl !== '') {
            return $this->parseWithLegalSystem(
                $measureId,
                $documentConfig,
                $cardDocument,
                $gispUrl,
                $scenario,
                $documentName,
                $dateFromGisp
            );
        }

        // ШАГ 3. Файловый режим: страница стороннего сайта с файлами.
        return $this->parseWithTargetPage(
            $measureId,
            $documentConfig,
            $cardDocument,
            $gispUrl,
            $scenario,
            $documentName,
            $dateFromGisp,
            $params
        );
    }

    /**
     * Эталон — правовая система (как в legal_act_offline_update_GISP).
     *
     * @param string      $measureId      ID меры в ГИСП.
     * @param array       $documentConfig Данные документа из JSON.
     * @param array       $cardDocument   Данные документа из карточки ГИСП.
     * @param string      $gispUrl        Ссылка на документ в ГИСП.
     * @param string      $scenario       Имя сценария.
     * @param string      $documentName   Название документа.
     * @param string|null $dateFromGisp   Дата файла по GISP_url (может быть null).
     * @return DocumentRelevanceResult Результат проверки.
     */
    private function parseWithLegalSystem(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $gispUrl,
        string $scenario,
        string $documentName,
        ?string $dateFromGisp
    ): DocumentRelevanceResult {
        $legalResult = $this->legalSystemDateProvider->resolve(
            $measureId,
            $documentConfig,
            $cardDocument
        );

        if ($legalResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $legalResult->errorComment
            );
        }

        // Статус сильнее дат. Даты всё равно передаём — сборщик
        // допишет их сравнение в комментарий, чтобы было видно, что
        // парсер отработал.
        if ($legalResult->status === DocumentRelevanceResult::STATUS_OUTDATED) {
            return $this->resultBuilder->buildWithStatus(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $dateFromGisp,
                $legalResult->date,
                DocumentRelevanceResult::STATUS_OUTDATED,
                $legalResult->comment ?? 'Документ не действует',
                $legalResult->sourceUrl,
                $legalResult->textContent
            );
        }

        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из файла по GISP_url не извлечена — сравнивать не с чем'
            );
        }

        if ($legalResult->date === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата эталона из правовой системы не извлечена — сравнивать не с чем'
            );
        }

        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $dateFromGisp,
            $legalResult->date,
            $legalResult->sourceUrl,
            $legalResult->textContent
        );
    }

    /**
     * Файловый режим: эталон — страница стороннего сайта с файлами.
     *
     * @param string      $measureId      ID меры в ГИСП.
     * @param array       $documentConfig Данные документа из JSON.
     * @param array       $cardDocument   Данные документа из карточки ГИСП.
     * @param string      $gispUrl        Ссылка на документ в ГИСП.
     * @param string      $scenario       Имя сценария.
     * @param string      $documentName   Название документа.
     * @param string|null $dateFromGisp   Дата файла по GISP_url (может быть null).
     * @param array       $params         Параметры документа из JSON.
     * @return DocumentRelevanceResult Результат проверки.
     */
    private function parseWithTargetPage(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $gispUrl,
        string $scenario,
        string $documentName,
        ?string $dateFromGisp,
        array $params
    ): DocumentRelevanceResult {
        $targetUrl = trim((string) ($params['target_url'] ?? ''));
        if ($targetUrl === '' || $targetUrl === 'GISP_url') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан params.target_url — страница с актуальной версией'
            );
        }

        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из файла по GISP_url не извлечена — сравнивать не с чем'
            );
        }

        $fileNameBase = self::TARGET_FILE_PREFIX
            . ($documentName !== '' ? $documentName : 'document');

        $remoteResult = $this->remoteFilesDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $targetUrl,
            $fileNameBase
        );

        if ($remoteResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $remoteResult->errorComment
            );
        }

        if ($remoteResult->date === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата с целевой страницы не получена'
            );
        }

        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $dateFromGisp,
            $remoteResult->date,
            $remoteResult->filePath,
            $this->readText((string) $remoteResult->filePath)
        );
    }

    /**
     * Разбирает значение params.current_doc_date.
     *
     * Значение считается не заданным, если оно отсутствует, равно
     * false, пустое или равно строке FALSE (регистр не важен). Заданная
     * дата нормализуется в формат Y-m-d.
     *
     * @param mixed $value Значение params.current_doc_date из JSON.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function resolveCurrentDocDate(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || strtoupper($raw) === 'FALSE') {
            return null;
        }

        $date = $this->dateExtractor->extractFromText($raw);
        if ($date === null) {
            Logger::log(
                "LegalActOfflineUpdateLinkDoc: не удалось разобрать params.current_doc_date: '{$raw}'"
            );
        }

        return $date;
    }

    /**
     * Читает текст файла для последующей передачи в LLM.
     *
     * Ошибка чтения не прерывает проверку: текст — данные для
     * следующего этапа, а не причина менять статус документа.
     *
     * @param string $filePath Путь к файлу.
     * @return string|null Текст файла или null, если файла нет или текст пуст.
     */
    private function readText(string $filePath): ?string
    {
        if ($filePath === '' || !is_file($filePath)) {
            return null;
        }

        $text = $this->fileTextReader->extract($filePath);

        return $text === '' ? null : $text;
    }
}
