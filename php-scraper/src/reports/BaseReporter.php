<?php

namespace GispScraper\reports;

/**
 * @file
 * Базовый абстрактный класс для всех генераторов отчётов.
 * 
 * Предоставляет общие методы для подключения к базе данных и получения
 * типовых данных, которые используются во всех отчётах:
 * - список мер
 * - список документов
 * - ошибки мер
 * - расхождения из сравнения
 * - ошибки документов
 * 
 * Наследники могут использовать эти данные для формирования конкретных отчётов
 * (Excel, JSON, рекомендации и т.д.).
 */

use PDO;

/**
 * Абстрактный класс BaseReporter содержит общую логику для всех отчётов.
 * 
 * Все отчёты наследуют этот класс, что позволяет:
 * - не дублировать подключение к БД
 * - не дублировать методы получения данных
 * - унифицировать структуру отчётов
 */
abstract class BaseReporter
{
    /**
     * Конфигурация проекта (содержит пути, параметры БД и т.д.).
     * @var array
     */
    protected array $config;

    /**
     * Подключение к базе данных (PDO).
     * @var PDO
     */
    protected PDO $db;

    /**
     * Конструктор.
     * 
     * Создаёт подключение к БД на основе конфигурации.
     * Ошибки PDO будут выбрасываться как исключения.
     *
     * @param array $config Конфигурация проекта (секция 'db').
     */
    public function __construct(array $config)
    {
        $this->config = $config;
        $this->db = new PDO(
            "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
            $config['db']['user'],
            $config['db']['pass']
        );
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /**
     * Возвращает все записи из таблицы measures.
     *
     * @return array Ассоциативный массив всех мер.
     */
    protected function getMeasures(): array
    {
        return $this->db->query("SELECT * FROM measures ORDER BY measure_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Возвращает все записи из таблицы documents.
     *
     * @return array Ассоциативный массив всех документов.
     */
    protected function getDocuments(): array
    {
        $stmt = $this->db->query("SELECT measure_id, document_name, download_error, file_path FROM documents");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Возвращает все ошибки из таблицы measure_errors.
     *
     * @return array Ассоциативный массив ошибок мер.
     */
    protected function getMeasureErrors(): array
    {
        $stmt = $this->db->query("SELECT measure_id, error_type, error_text, created_at FROM measure_errors");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Возвращает расхождения из таблицы comparison_results.
     * Только те записи, где has_discrepancies = 1.
     *
     * @return array Ассоциативный массив расхождений.
     */
    protected function getDiscrepancies(): array
    {
        $stmt = $this->db->query("SELECT measure_id, discrepancies_json, summary FROM comparison_results WHERE has_discrepancies = 1");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Возвращает ошибки документов из таблицы documents.
     * Только те записи, где download_error не NULL.
     *
     * @return array Ассоциативный массив ошибок документов.
     */
    protected function getDocumentErrors(): array
    {
        $stmt = $this->db->query("SELECT measure_id, document_name, download_error FROM documents WHERE download_error IS NOT NULL");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}