<?php

namespace GispScraper\scrapers\gisp\repositories;

/**
 * @file
 * Содержит класс MeasureSaver для сохранения данных меры и ошибок в БД.
 */

use PDO;
use GispScraper\scrapers\gisp\interfaces\MeasureSaverInterface;

/**
 * Класс MeasureSaver отвечает за сохранение информации о мере поддержки
 * в таблицу measures, а также за запись ошибок в таблицу measure_errors.
 * Использует PDO для выполнения запросов.
 * Реализует интерфейс MeasureSaverInterface для единого контракта сохранения.
 */
class MeasureSaver implements MeasureSaverInterface
{
    /**
     * Подключение к базе данных.
     * @var PDO
     */
    private PDO $db;

    /**
     * Конструктор.
     *
     * @param PDO $db Активное подключение к БД (уже с настроенным PDO::ERRMODE_EXCEPTION).
     */
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Сохраняет данные меры в таблицу measures.
     * Если запись с таким measure_id уже существует, обновляет её.
     *
     * @param array{
     *     id: string,
     *     title: string,
     *     url: string,
     *     purpose: string,
     *     requirements: string,
     *     required_docs: string,
     *     procedure_steps: string,
     *     npa_section_exists: int
     * } $data Ассоциативный массив с данными меры
     *
     * @return void
     */
    public function saveMeasure(array $data): void
    {
        $sql = "INSERT INTO measures (
            measure_id, title, purpose, requirements, required_docs, procedure_steps, 
            npa_section_exists, url
        ) VALUES (
            :id, :title, :purpose, :requirements, :required_docs, :procedure_steps,
            :npa_section_exists, :url
        ) ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            purpose = VALUES(purpose),
            requirements = VALUES(requirements),
            required_docs = VALUES(required_docs),
            procedure_steps = VALUES(procedure_steps),
            npa_section_exists = VALUES(npa_section_exists)";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($data);
    }

    /**
     * Записывает ошибку для конкретной меры в таблицу measure_errors.
     * Перед вставкой проверяет, существует ли запись меры в таблице measures.
     * Если меры нет – логирует ошибку в консоль и не выполняет вставку,
     * чтобы избежать нарушения внешнего ключа.
     *
     * @param string $measureId  Идентификатор меры
     * @param string $errorType  Тип ошибки (например, 'no_npa_section')
     * @param string $errorText  Текст ошибки
     *
     * @return void
     */
    public function saveError(string $measureId, string $errorType, string $errorText): void
    {
        // Проверяем, существует ли мера в таблице measures
        $check = $this->db->prepare("SELECT 1 FROM measures WHERE measure_id = ?");
        $check->execute([$measureId]);
        if (!$check->fetch()) {
            // Меры нет – логируем и выходим, чтобы не нарушать внешний ключ
            \GispScraper\helpers\Logger::log("Ошибка сохранения: мера {$measureId} не найдена. Текст ошибки: {$errorText}");
            return;
        }
        $stmt = $this->db->prepare("INSERT INTO measure_errors (measure_id, error_type, error_text) VALUES (?, ?, ?)");
        $stmt->execute([$measureId, $errorType, $errorText]);
    }
}
