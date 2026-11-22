<?php

namespace GispScraper\scrapers\gisp\services;

/**
 * @file
 * Содержит класс DateExtractorService для извлечения дат из документов меры.
 * Исправления: внедрение зависимостей через конструктор.
 */

use PDO;
use GispScraper\core\FileTextReader;
use GispScraper\core\DateExtractor;
use GispScraper\helpers\Logger;
use GispScraper\scrapers\gisp\interfaces\DateExtractorServiceInterface;

/**
 * Класс DateExtractorService управляет процессом извлечения даты из скачанных документов.
 * Реализует интерфейс DateExtractorServiceInterface.
 */
class DateExtractorService implements DateExtractorServiceInterface
{
    private PDO $db;
    private FileTextReader $reader;
    private DateExtractor $extractor;

    /**
     * Конструктор.
     *
     * @param PDO $db
     * @param FileTextReader|null $reader
     * @param DateExtractor|null $extractor
     */
    public function __construct(
        PDO $db,
        ?FileTextReader $reader = null,
        ?DateExtractor $extractor = null
    ) {
        $this->db = $db;
        $this->reader = $reader ?? new FileTextReader();
        $this->extractor = $extractor ?? new DateExtractor();
    }

    /**
     * Извлекает дату из каждого документа меры и обновляет запись в БД.
     *
     * @param string $measureId
     * @return void
     */
    public function extractAndSaveDate(string $measureId): void
    {
        $stmt = $this->db->prepare("SELECT file_path, full_title, document_name FROM documents WHERE measure_id = ?");
        $stmt->execute([$measureId]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($files as $file) {
            $filePath = $file['file_path'];
            if (!$filePath || !file_exists($filePath)) {
                continue;
            }

            $text = $this->reader->extract($filePath);
            $date = $this->extractor->extractFromText($text);

            if (!$date && !empty($file['full_title'])) {
                $date = $this->extractor->extractFromText($file['full_title']);
            }

            if (!$date) {
                $filename = $file['document_name'] ?? basename($filePath);
                $date = $this->extractor->extractFromFilename($filename);
            }

            if ($date) {
                Logger::log("Извлечена дата: {$date} для файла {$filePath}");
                $updateStmt = $this->db->prepare("UPDATE documents SET extracted_date = ? WHERE file_path = ?");
                $updateStmt->execute([$date, $filePath]);
                Logger::log("Дата сохранена в БД для файла {$filePath}");
            }
        }
    }
}
