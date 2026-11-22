<?php

/**
 * @file
 * Определяет контракт для парсинга мер поддержки из различных источников.
 * Интерфейс ParserInterface используется для реализации парсеров ГИСП,
 * Гаранта, Консультанта и других справочных систем.
 */

namespace GispScraper\scrapers\gisp\interfaces;

/**
 * Interface ParserInterface
 *
 * Определяет методы, которые должен реализовать любой парсер мер поддержки.
 * В текущей версии поддерживается парсинг списка мер и детальной страницы
 * с использованием Selenium для динамического контента.
 *
 * @package GispScraper\scrapers\gisp\interfaces
 */
interface ParserInterface
{
    /**
     * Парсит список мер из HTML-строки.
     *
     * @param string $html    HTML-код страницы со списком мер
     * @param string $baseUrl Базовый URL сайта (для формирования абсолютных ссылок)
     *
     * @return array{
     *     count: int,                          // Количество найденных мер
     *     items: array<int, array{             // Массив мер
     *         id: string,                      // Идентификатор меры
     *         title: string,                   // Название меры
     *         url: string                      // Относительный URL детальной страницы
     *     }>
     * }
     */
    public function parseMeasureList(string $html, string $baseUrl): array;

    /**
     * Парсит детальную страницу одной меры с использованием Selenium.
     *
     * @param \Facebook\WebDriver\Remote\RemoteWebDriver $driver   Экземпляр Selenium WebDriver
     * @param string $measureId                               ID меры (числовой, например "12425367")
     * @param string $baseUrl                                 Базовый URL сайта
     *
     * @return array{
     *     purpose: string,               // Текст назначения + "Что вы можете получить" (объединённые)
     *     requirements: string,          // Текст требований (или "вкладка отсутствует")
     *     required_docs: string,         // Текст необходимых документов (или "вкладка отсутствует")
     *     procedure_steps: string,       // Текст порядка получения (или "вкладка отсутствует")
     *     npa_links: array<int, array{   // Массив ссылок на НПА и другие документы
     *         url: string,               // Полный URL документа
     *         text: string,              // Короткое имя документа (до 100 символов)
     *         full_title: string         // Полное название документа
     *     }>,
     *     npa_section_exists: bool       // true, если на странице есть блок "НПА и другие документы"
     * }
     */
    public function parseMeasureDetailWithSelenium($driver, string $measureId, string $baseUrl): array;
}