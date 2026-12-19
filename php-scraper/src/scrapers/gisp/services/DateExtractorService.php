<?php

namespace GispScraper\scrapers\gisp\services;

/**
 * @file
 * Содержит класс DateExtractorService для извлечения дат из документов меры.
 * Исправления: внедрение зависимостей через конструктор.
 */

use PDO;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\Logger;
use GispScraper\scrapers\gisp\interfaces\DateExtractorServiceInterface;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use Throwable;

/**
 * Класс DateExtractorService управляет процессом извлечения даты из скачанных документов.
 * Реализует интерфейс DateExtractorServiceInterface.
 */
class DateExtractorService implements DateExtractorServiceInterface
{
    private PDO $db;
    private FileTextReaderInterface $reader;
    private DateExtractor $extractor;
    private ?DocumentRepository $documentRepository;

    /**
     * Конструктор.
     *
     * @param PDO                     $db
     * @param FileTextReader|null     $reader
     * @param DateExtractor|null      $extractor
     * @param DocumentRepository|null $documentRepository Репозиторий документов: запись текста в document_contents.
     */
    public function __construct(
        PDO $db,
        ?FileTextReaderInterface $reader = null,
        ?DateExtractor $extractor = null,
        ?DocumentRepository $documentRepository = null
    ) {
        $this->db = $db;
        $this->reader = $reader ?? new FileTextReader();
        $this->extractor = $extractor ?? new DateExtractor();
        $this->documentRepository = $documentRepository;
    }

    /**
     * Сохраняет извлечённый текст документа в document_contents.
     *
     * Одна запись на документ (upsert по document_id). Ошибка записи
     * не блокирует извлечение даты.
     *
     * @param int    $documentId ID документа (documents.id).
     * @param string $text       Извлечённый текст.
     * @return void
     */
    private function saveContent(int $documentId, string $text): void
    {
        if ($this->documentRepository === null || $text === '' || $documentId <= 0) {
            return;
        }

        try {
            $this->documentRepository->saveDocumentContent($documentId, $text);
        } catch (Throwable $e) {
            Logger::log(
                "DateExtractorService: ошибка записи document_contents "
                    . "для документа {$documentId}: " . $e->getMessage()
            );
        }
    }

    /**
     * Извлекает дату из каждого документа меры и обновляет запись в БД.
     *
     * @param string $measureId
     * @return void
     */
    public function extractAndSaveDate(string $measureId): void
    {
        $stmt = $this->db->prepare("SELECT id, file_path, full_title, document_name FROM documents WHERE measure_id = ?");
        $stmt->execute([$measureId]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($files as $file) {
            $filePath = $file['file_path'];
            if (!$filePath || !file_exists($filePath)) {
                continue;
            }

            $text = $this->reader->extract($filePath);
            $this->saveContent((int) $file['id'], $text);
            $date = $this->extractor->extractEditionDate($text);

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
