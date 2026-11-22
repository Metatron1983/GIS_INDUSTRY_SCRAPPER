<?php

namespace GispScraper\relevance\repositories;

use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * @file
 * Репозиторий для таблицы document_relevance.
 *
 * Принимает DTO DocumentRelevanceResult и сохраняет его данные
 * в таблицу document_relevance. Отвечает только за запись в БД —
 * никакой бизнес-логики, никаких проверок актуальности, никаких
 * решений. Только SQL и маппинг полей.
 *
 * Использование:
 *   $repo = new DocumentRelevanceRepository($pdo);
 *   $repo->save($result);
 */

/**
 * Класс DocumentRelevanceRepository — запись результатов проверки
 * актуальности одного документа в таблицу document_relevance.
 */
final class DocumentRelevanceRepository
{
    /**
     * Список допустимых статусов документа. Соответствует константам
     * DTO DocumentRelevanceResult и значениям ENUM в таблице
     * document_relevance.
     *
     * @var string[]
     */
    private const ALLOWED_STATUSES = [
        DocumentRelevanceResult::STATUS_ACTUAL,
        DocumentRelevanceResult::STATUS_OUTDATED,
        DocumentRelevanceResult::STATUS_ERROR,
    ];

    /**
     * Подключение к БД.
     * @var PDO
     */
    private PDO $pdo;

    /**
     * Конструктор.
     *
     * @param PDO $pdo Подключение к БД с настроенными атрибутами
     *                 (ERRMODE_EXCEPTION, FETCH_ASSOC).
     */
    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Сохраняет результат проверки одного документа в БД.
     *
     * Если запись с такой парой (measure_id, document_name) уже
     * существует — она обновляется (ON DUPLICATE KEY UPDATE).
     * Это гарантирует, что при повторной проверке дубликатов не будет.
     *
     * Перед вставкой проверяет, что статус входит в список допустимых
     * (ALLOWED_STATUSES). Если статус неизвестен — выбрасывает
     * InvalidArgumentException, чтобы ошибка стала явной, а не
     * проявилась как ошибка ENUM на стороне MySQL.
     *
     * @param DocumentRelevanceResult $result Результат проверки документа.
     * @return void
     * @throws InvalidArgumentException Если статус не входит в ALLOWED_STATUSES.
     * @throws PDOException При ошибке вставки в БД.
     */
    public function save(DocumentRelevanceResult $result): void
    {
        // Проверяем статус до похода в БД
        if (!in_array($result->status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException(
                "Недопустимый статус документа: '{$result->status}'. "
                . "Ожидается один из: " . implode(', ', self::ALLOWED_STATUSES)
            );
        }

        $sql = "
            INSERT INTO document_relevance (
                measure_id,
                document_name,
                gisp_url,
                scenario,
                date_from_gisp,
                date_from_target,
                status,
                source_url,
                comment
            ) VALUES (
                :measure_id,
                :document_name,
                :gisp_url,
                :scenario,
                :date_from_gisp,
                :date_from_target,
                :status,
                :source_url,
                :comment
            )
            ON DUPLICATE KEY UPDATE
                gisp_url = VALUES(gisp_url),
                scenario = VALUES(scenario),
                date_from_gisp = VALUES(date_from_gisp),
                date_from_target = VALUES(date_from_target),
                status = VALUES(status),
                source_url = VALUES(source_url),
                comment = VALUES(comment),
                checked_at = CURRENT_TIMESTAMP
        ";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':measure_id' => $result->measureId,
                ':document_name' => $result->documentName,
                ':gisp_url' => $result->gispUrl,
                ':scenario' => $result->scenario,
                ':date_from_gisp' => $result->dateFromGisp,
                ':date_from_target' => $result->dateFromTarget,
                ':status' => $result->status,
                ':source_url' => $result->sourceUrl,
                ':comment' => $result->comment,
            ]);
        } catch (PDOException $e) {
            Logger::log(
                "DocumentRelevanceRepository: ошибка сохранения для measure_id={$result->measureId}, "
                . "document_name='{$result->documentName}': " . $e->getMessage()
            );
            throw $e;
        }
    }
}