<?php

namespace GispScraper\relevance\repositories;

use PDO;

/**
 * Хранение ошибок проверки целостности JSON.
 */
final class IntegrityErrorRepository
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Создаёт таблицу при необходимости.
     */
    public function ensureTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS integrity_errors (
                id INT AUTO_INCREMENT PRIMARY KEY,
                region_id VARCHAR(50) NOT NULL,
                measure_id VARCHAR(50) NOT NULL,
                error_type VARCHAR(100) NOT NULL,
                gisp_url VARCHAR(1000) NULL,
                document_name VARCHAR(500) NULL,
                message TEXT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_integrity_region (region_id),
                INDEX idx_integrity_measure (measure_id)
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * Удаляет ошибки предыдущего прогона по региону.
     */
    public function clearRegion(string $regionId): void
    {
        $stmt = $this->db->prepare('DELETE FROM integrity_errors WHERE region_id = ?');
        $stmt->execute([$regionId]);
    }

    /**
     * Сохраняет одну ошибку.
     */
    public function save(
        string $regionId,
        string $measureId,
        string $errorType,
        ?string $gispUrl = null,
        ?string $documentName = null,
        ?string $message = null
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO integrity_errors
                (region_id, measure_id, error_type, gisp_url, document_name, message)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$regionId, $measureId, $errorType, $gispUrl, $documentName, $message]);
    }
}
