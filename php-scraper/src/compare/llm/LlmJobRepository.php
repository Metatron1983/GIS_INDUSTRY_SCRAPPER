<?php

namespace GispScraper\compare\llm;

use PDO;
use PDOException;

/**
 * @file
 * MySQL-хранилище LLM-заданий: очередь, статусы и чекпоинты.
 *
 * Одно задание = одна мера + задача + хеш входных данных. При изменении
 * текста карточки, документов или профиля задачи хеш меняется, поэтому
 * создаётся новое задание, а старое выполненное остаётся историей.
 *
 * Задание с тем же хешем повторно не создаётся: выполненное считается
 * уже обработанным, ошибочное остаётся ошибкой до явного повтора.
 */
final class LlmJobRepository implements LlmJobRepositoryInterface
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_DONE = 'done';
    public const STATUS_ERROR = 'error';

    public function __construct(private PDO $db)
    {
        $this->ensureTable();
    }

    /**
     * Создаёт таблицу заданий при необходимости.
     *
     * @return void
     */
    public function ensureTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS llm_jobs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                measure_id VARCHAR(50) NOT NULL,
                task VARCHAR(50) NOT NULL,
                input_hash CHAR(64) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                attempts INT NOT NULL DEFAULT 0,
                last_error TEXT NULL,
                result_json JSON NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                started_at DATETIME NULL,
                finished_at DATETIME NULL,
                UNIQUE KEY uniq_llm_job_input (measure_id, task, input_hash),
                KEY idx_llm_jobs_status (task, status),
                CONSTRAINT fk_llm_jobs_measure FOREIGN KEY (measure_id)
                    REFERENCES measures(measure_id) ON DELETE CASCADE
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * Создаёт pending-задание, если задания с таким хешем ещё нет.
     *
     * Незавершённые pending-задания с другим хешем по этой же мере и
     * задаче удаляются: их входные данные устарели и в работу не пойдут.
     * Выполненные и ошибочные задания не удаляются (история).
     *
     * @param string $measureId
     * @param string $task
     * @param string $inputHash
     * @return string Статус существующего задания или 'created'.
     */
    public function prepare(string $measureId, string $task, string $inputHash): string
    {
        $existing = $this->findByInput($measureId, $task, $inputHash);
        if ($existing !== null) {
            return (string) $existing['status'];
        }

        $delete = $this->db->prepare(
            "DELETE FROM llm_jobs
             WHERE measure_id = ? AND task = ? AND status = ? AND input_hash <> ?"
        );
        $delete->execute([$measureId, $task, self::STATUS_PENDING, $inputHash]);

        $insert = $this->db->prepare(
            'INSERT INTO llm_jobs (measure_id, task, input_hash, status) VALUES (?, ?, ?, ?)'
        );

        try {
            $insert->execute([$measureId, $task, $inputHash, self::STATUS_PENDING]);
            return 'created';
        } catch (PDOException $e) {
            // Гонка двух процессов: строку уже вставил другой процесс.
            $existing = $this->findByInput($measureId, $task, $inputHash);
            if ($existing !== null) {
                return (string) $existing['status'];
            }
            throw $e;
        }
    }

    /**
     * Возвращает задание по ключу (мера, задача, хеш).
     *
     * @param string $measureId
     * @param string $task
     * @param string $inputHash
     * @return array<string, mixed>|null
     */
    public function findByInput(string $measureId, string $task, string $inputHash): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM llm_jobs WHERE measure_id = ? AND task = ? AND input_hash = ? LIMIT 1'
        );
        $stmt->execute([$measureId, $task, $inputHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Возвращает счётчики заданий по статусам.
     *
     * @param string $task
     * @return array<string, int>
     */
    public function countByStatus(string $task): array
    {
        $stmt = $this->db->prepare(
            'SELECT status, COUNT(*) AS n FROM llm_jobs WHERE task = ? GROUP BY status'
        );
        $stmt->execute([$task]);

        $result = [
            self::STATUS_PENDING => 0,
            self::STATUS_IN_PROGRESS => 0,
            self::STATUS_DONE => 0,
            self::STATUS_ERROR => 0,
        ];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['status']] = (int) $row['n'];
        }

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function recoverInProgress(string $task): int
    {
        $stmt = $this->db->prepare(
            'UPDATE llm_jobs
             SET status = ?, started_at = NULL, updated_at = NOW()
             WHERE task = ? AND status = ?'
        );
        $stmt->execute([self::STATUS_PENDING, $task, self::STATUS_IN_PROGRESS]);

        return $stmt->rowCount();
    }

    /**
     * {@inheritdoc}
     */
    public function claimNext(string $task): ?array
    {
        $this->db->beginTransaction();

        try {
            $select = $this->db->prepare(
                'SELECT * FROM llm_jobs
                 WHERE task = ? AND status = ?
                 ORDER BY id
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED'
            );
            $select->execute([$task, self::STATUS_PENDING]);
            $job = $select->fetch(PDO::FETCH_ASSOC);

            if (!is_array($job)) {
                $this->db->commit();
                return null;
            }

            $update = $this->db->prepare(
                'UPDATE llm_jobs
                 SET status = ?, attempts = attempts + 1,
                     started_at = NOW(), finished_at = NULL, updated_at = NOW()
                 WHERE id = ?'
            );
            $update->execute([self::STATUS_IN_PROGRESS, $job['id']]);

            $job['status'] = self::STATUS_IN_PROGRESS;
            $job['attempts'] = (int) $job['attempts'] + 1;

            $this->db->commit();

            return $job;
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function markDone(int $id, array $result = []): void
    {
        $json = json_encode(
            $result,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $stmt = $this->db->prepare(
            "UPDATE llm_jobs
             SET status = ?, result_json = ?, last_error = NULL,
                 finished_at = NOW(), updated_at = NOW()
             WHERE id = ?"
        );
        $stmt->execute([self::STATUS_DONE, $json !== false ? $json : null, $id]);
    }

    /**
     * {@inheritdoc}
     */
    public function markError(int $id, string $error): void
    {
        $stmt = $this->db->prepare(
            'UPDATE llm_jobs
             SET status = ?, last_error = ?, finished_at = NOW(), updated_at = NOW()
             WHERE id = ?'
        );
        $stmt->execute([self::STATUS_ERROR, $this->truncate($error), $id]);
    }

    /**
     * {@inheritdoc}
     */
    public function release(int $id, string $error): void
    {
        $stmt = $this->db->prepare(
            'UPDATE llm_jobs
             SET status = ?, last_error = ?, finished_at = NULL, updated_at = NOW()
             WHERE id = ?'
        );
        $stmt->execute([self::STATUS_PENDING, $this->truncate($error), $id]);
    }

    /**
     * Обрезает текст ошибки до безопасной длины для TEXT.
     *
     * @param string $error
     * @return string
     */
    private function truncate(string $error): string
    {
        return mb_substr($error, 0, 20000);
    }
}
