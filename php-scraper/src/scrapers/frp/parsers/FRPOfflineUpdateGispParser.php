<?php

namespace GispScraper\scrapers\frp\parsers;

use GispScraper\core\FileTextReader;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\DirectFileDateProvider;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Оркестратор сценария FRP_offline_update_GISP.
 *
 * Сценарий: документ размещён в хранилище ГИСП, его актуальность
 * неизвестна, а актуальная редакция лежит на сайте ФРП. В отличие от
 * сценариев *_Link, на сайте ФРП даётся прямая ссылка на файл, а не
 * страница со списком файлов, поэтому страница не загружается и
 * ссылки не собираются.
 *
 * Парсер — тонкий оркестратор, собирающий готовые компоненты:
 *
 *   - ExtractedDateProvider (A) — дата файла ГИСП: файл скачан
 *     модулем gisp, дата извлечена DateExtractorService и лежит
 *     в cardDocument['extracted_date'];
 *   - DirectFileDateProvider в режиме resolveFromOtherSite() (B′) —
 *     скачивает файл по прямой ссылке params.official_url, извлекает
 *     из него дату, кладёт файл в папку меры и регистрирует в
 *     other_sites_documents; таблицу documents не трогает;
 *   - RelevanceResultBuilder (D) — сравнение двух дат и сборка DTO.
 *
 * Порядок работы:
 *   1. Взять дату из файла ГИСП (A). Не извлечена — ошибка:
 *      сравнивать не с чем.
 *   2. Скачать файл по params.official_url (B′). Параметр обязателен;
 *      ссылка ведёт прямо на файл, поэтому target_words не нужен.
 *   3. Дата с сайта ФРП не извлечена — ошибка: без второй даты
 *      сравнение невозможно (сравнение содержимого в этом сценарии
 *      не предусмотрено).
 *   4. Обе даты известны — сравнить их (D): совпали — «актуален»,
 *      не совпали — «не актуален» с обеими датами в комментарии.
 *
 * current_doc_date сценарий не использует: по описанию он всегда
 * false и игнорируется.
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 */
final class FRPOfflineUpdateGispParser implements ParserInterface
{
    /**
     * Приставка к имени файла, скачанного с сайта ФРП.
     *
     * Файл кладётся в ту же папку меры, где уже лежит файл ГИСП.
     * Без приставки имя совпало бы (оба имени строятся из названия
     * документа карточки), и файл ГИСП был бы затёрт.
     */
    private const OFFICIAL_FILE_PREFIX = 'frp_';

    /**
     * Поставщик даты из уже скачанного файла (cardDocument).
     * @var ExtractedDateProvider
     */
    private ExtractedDateProvider $extractedDateProvider;

    /**
     * Поставщик даты и файла по прямой ссылке.
     * @var DirectFileDateProvider
     */
    private DirectFileDateProvider $directFileDateProvider;

    /**
     * Сборщик результата: сравнение дат и DTO.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Читатель текста из файлов (для передачи текста в LLM).
     * @var FileTextReader
     */
    private FileTextReader $fileTextReader;

    /**
     * Конструктор.
     *
     * @param ExtractedDateProvider  $extractedDateProvider  Поставщик даты файла ГИСП.
     * @param DirectFileDateProvider $directFileDateProvider Поставщик файла и даты по прямой ссылке.
     * @param RelevanceResultBuilder $resultBuilder          Сборщик итогового DTO.
     * @param FileTextReader         $fileTextReader         Читатель текста из файлов.
     */
    public function __construct(
        ExtractedDateProvider $extractedDateProvider,
        DirectFileDateProvider $directFileDateProvider,
        RelevanceResultBuilder $resultBuilder,
        FileTextReader $fileTextReader
    ) {
        $this->extractedDateProvider = $extractedDateProvider;
        $this->directFileDateProvider = $directFileDateProvider;
        $this->resultBuilder = $resultBuilder;
        $this->fileTextReader = $fileTextReader;
    }

    /**
     * Обрабатывает один документ сценария FRP_offline_update_GISP.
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
        $scenario = (string) ($documentConfig['scenario'] ?? 'FRP_offline_update_GISP');
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $params = $documentConfig['params'] ?? [];

        // ШАГ 1. Дата файла ГИСП (A).
        $dateFromGisp = $this->extractedDateProvider->resolve($cardDocument);
        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из файла ГИСП не извлечена — сравнивать не с чем'
            );
        }

        // ШАГ 2. Прямая ссылка на файл на сайте ФРП.
        $officialUrl = (string) ($params['official_url'] ?? '');
        if ($officialUrl === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан params.official_url — прямая ссылка на файл на сайте ФРП'
            );
        }

        // ШАГ 3. Скачивание файла по прямой ссылке (B′).
        $fileNameBase = self::OFFICIAL_FILE_PREFIX
            . ($documentName !== '' ? $documentName : 'document');

        $frpResult = $this->directFileDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $officialUrl,
            $fileNameBase
        );

        if ($frpResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $frpResult->errorComment
            );
        }

        // ШАГ 4. Без второй даты сравнение невозможно.
        if ($frpResult->date === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из файла на сайте ФРП не извлечена — сравнивать не с чем'
            );
        }

        // ШАГ 5. Обе даты известны — сравнение (D).
        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $dateFromGisp,
            $frpResult->date,
            $frpResult->sourceUrl,
            $this->readText((string) $frpResult->filePath)
        );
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
