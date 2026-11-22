<?php

/**
 * @file
 * Содержит интерфейс MeasureProcessorInterface для обработки одной меры поддержки.
 */

namespace GispScraper\scrapers\gisp\interfaces;

/**
 * Интерфейс MeasureProcessorInterface
 *
 * Определяет метод для полной обработки одной меры: парсинг, сохранение, скачивание документов,
 * извлечение дат. Единый контракт позволяет подменять реализацию для разных источников.
 */
interface MeasureProcessorInterface
{
    /**
     * Обрабатывает одну меру: получает детали, сохраняет в БД,
     * скачивает документы (если есть), извлекает даты.
     *
     * @param string $measureId Идентификатор меры
     * @return void
     */
    public function process(string $measureId): void;

    /**
     * Сохраняет ошибку, связанную с мерой, в базу данных.
     *
     * Используется оркестратором Scraper при падении обработки меры
     * и внутри самого MeasureProcessor при неразрешимых ситуациях.
     *
     * @param string $measureId Идентификатор меры.
     * @param string $errorType Тип ошибки (например, 'processing_error').
     * @param string $errorText Текст ошибки.
     * @return void
     */
    public function saveError(string $measureId, string $errorType, string $errorText): void;
}
