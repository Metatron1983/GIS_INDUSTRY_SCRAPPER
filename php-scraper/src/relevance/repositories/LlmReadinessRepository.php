<?php

namespace GispScraper\relevance\repositories;

use GispScraper\relevance\dto\RelevanceCheckResult;
use PDO;

/**
 * @file
 * Хранение признака llmReady по мере.
 *
 * llmReady вычисляется при проверке актуальности (RelevanceAggregator)
 * и сохраняется после каждого check(): результат проверки уже содержит
 * все счётчики и список исключений. LLM-процесс читает только эту
 * таблицу и не запускает Selenium/OCR/relevance повторно.
 *
 * Таблица привязана к measures внешним ключом: при удалении меры
 * (например, очистке региона) признак готовности удаляется вместе с ней.
 */
final class LlmReadinessRepository
{
    public function __construct(private PDO $db)
    {
        $this->ensureTable();
    }

    /**
     * Создаёт таблицу при необходимости.
     *
     * @return void
     */
    public function ensureTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS measure_llm_readiness (
                measure_id VARCHAR(50) NOT NULL PRIMARY KEY,
                llm_ready TINYINT(1) NOT NULL DEFAULT 0,
                documents_total INT NOT NULL DEFAULT 0,
                documents_checked INT NOT NULL DEFAULT 0,
                documents_actual INT NOT NULL DEFAULT 0,
                documents_outdated INT NOT NULL DEFAULT 0,
                documents_errors INT NOT NULL DEFAULT 0,
                documents_skipped INT NOT NULL DEFAULT 0,
                documents_backlog INT NOT NULL DEFAULT 0,
                exceptions_count INT NOT NULL DEFAULT 0,
                exceptions_json LONGTEXT NULL,
                checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_llm_readiness_measure FOREIGN KEY (measure_id)
                    REFERENCES measures(measure_id) ON DELETE CASCADE
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * Сохраняет итог проверки актуальности как признак готовности к LLM.
     *
     * @param RelevanceCheckResult $result
     * @return void
     */
    public function save(RelevanceCheckResult $result): void
    {
        $exceptionsJson = json_encode(
            $result->exceptions,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $stmt = $this->db->prepare(
            'INSERT INTO measure_llm_readiness
                (measure_id, llm_ready, documents_total, documents_checked,
                 documents_actual, documents_outdated, documents_errors,
                 documents_skipped, documents_backlog, exceptions_count,
                 exceptions_json, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                llm_ready = VALUES(llm_ready),
                documents_total = VALUES(documents_total),
                documents_checked = VALUES(documents_checked),
                documents_actual = VALUES(documents_actual),
                documents_outdated = VALUES(documents_outdated),
                documents_errors = VALUES(documents_errors),
                documents_skipped = VALUES(documents_skipped),
                documents_backlog = VALUES(documents_backlog),
                exceptions_count = VALUES(exceptions_count),
                exceptions_json = VALUES(exceptions_json),
                checked_at = NOW()'
        );

        $stmt->execute([
            $result->measureId,
            $result->llmReady ? 1 : 0,
            $result->documentsTotal,
            $result->documentsChecked,
            $result->documentsActual,
            $result->documentsOutdated,
            $result->documentsErrors,
            $result->documentsSkipped,
            $result->documentsBacklog,
            count($result->exceptions),
            $exceptionsJson !== false ? $exceptionsJson : null,
        ]);
    }

    /**
     * Возвращает ID мер с llmReady=true.
     *
     * @return string[]
     */
    public function getReadyMeasureIds(): array
    {
        $stmt = $this->db->query(
            'SELECT measure_id FROM measure_llm_readiness
             WHERE llm_ready = 1
             ORDER BY CAST(measure_id AS UNSIGNED), measure_id'
        );

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Возвращает сохранённое состояние готовности меры.
     *
     * @param string $measureId
     * @return array<string, mixed>|null
     */
    public function find(string $measureId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM measure_llm_readiness WHERE measure_id = ?');
        $stmt->execute([$measureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
