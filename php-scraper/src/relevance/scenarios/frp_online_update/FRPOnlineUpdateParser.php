<?php

namespace GispScraper\relevance\scenarios\frp_online_update;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;

/**
 * @file
 * Парсер документов по сценарию FRP_online_update.
 *
 * Сценарий: ссылка GISP_url ведёт на файл на сайте ФРП (БОД,
 * bod.frprf.ru). БОД всегда содержит актуальную версию документа,
 * поэтому никакого сравнения с другими источниками не требуется.
 *
 * Файл уже скачан в модуле scrapers/gisp (DownloaderOrchestrator)
 * при первичном сборе карточки. Парсер не скачивает его повторно.
 * Путь к файлу и извлечённая дата передаются через $cardDocument
 * (поля file_path и extracted_date).
 *
 * Парсер — тонкий оркестратор. Он не качает файлы сам, не занимается
 * файловой системой. Все операции делегируются:
 *   - чтение файла    — FileTextReader;
 *   - извлечение даты — DateExtractor (только если extracted_date
 *                       в $cardDocument отсутствует).
 *
 * Сам parse() читается сверху вниз как сценарий обработки одного
 * документа. Любая ошибка на любом шаге превращается в DTO со статусом
 * STATUS_ERROR; наружу исключения не выбрасываются (контракт
 * ParserInterface).
 */

/**
 * Класс FRPOnlineUpdateParser — парсер для сценария FRP_online_update.
 */
final class FRPOnlineUpdateParser implements ParserInterface
{
    /**
     * Читатель текста из файлов.
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Извлекатель дат из текстов и имён файлов. Используется как
     * fallback, если в $cardDocument['extracted_date'] даты нет.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param FileTextReaderInterface $fileTextReader Читатель текста из файлов.
     * @param DateExtractor  $dateExtractor  Извлекатель дат (fallback,
     *                                       если extracted_date отсутствует).
     */
    public function __construct(
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor,
    ) {
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Обрабатывает документ по сценарию FRP_online_update.
     *
     * Файл уже скачан в модуле scrapers/gisp (DownloaderOrchestrator).
     * Парсер не скачивает его повторно: путь берётся из
     * $cardDocument['file_path'], дата — из $cardDocument['extracted_date'].
     * Если extracted_date нет, дата извлекается из текста или имени
     * файла (fallback).
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function parse(string $measureId, array $documentConfig, array $cardDocument): DocumentRelevanceResult
    {
        $gispUrl = $documentConfig['GISP_url'] ?? '';
        $scenario = $documentConfig['scenario'] ?? 'FRP_online_update';
        $documentName = $cardDocument['document_name'] ?? $gispUrl;

        // ШАГ 1. Проверка, что файл уже скачан в scrapers/gisp.
        // Путь передан через $cardDocument['file_path'] из таблицы documents.
        $filePath = $cardDocument['file_path'] ?? null;
        if ($filePath === null || !is_file($filePath)) {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Файл не найден: документ не был скачан в модуле scrapers/gisp'
            );
        }

        // ШАГ 2. Извлечение текста из уже скачанного файла
        $text = $this->fileTextReader->extract($filePath);

        // ШАГ 3. Дата: берём из $cardDocument['extracted_date'].
        // Если её нет — fallback на извлечение из текста и имени файла.
        $date = $cardDocument['extracted_date'] ?? null;
        if ($date === null) {
            $date = $text !== '' ? $this->dateExtractor->extractFromText($text) : null;
        }
        if ($date === null) {
            $date = $this->dateExtractor->extractFromFilename(basename($filePath));
        }

        // ШАГ 4. Сборка результата со статусом «актуален»
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: $date,
            dateFromTarget: $date,
            status: DocumentRelevanceResult::STATUS_ACTUAL,
            sourceUrl: $filePath,
            comment: null,
            textContent: $text !== '' ? $text : null,
        );
    }

    /**
     * Формирует DTO со статусом «ошибка» и указанным комментарием.
     *
     * @param string $measureId    ID меры.
     * @param string $documentName Название документа.
     * @param string $gispUrl      Ссылка на документ.
     * @param string $scenario     Имя сценария.
     * @param string $comment      Комментарий с описанием ошибки.
     * @return DocumentRelevanceResult
     */
    private function errorResult(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        string $comment,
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
