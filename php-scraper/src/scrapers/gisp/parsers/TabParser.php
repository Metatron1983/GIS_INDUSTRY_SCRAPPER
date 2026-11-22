<?php

namespace GispScraper\scrapers\gisp\parsers;

/**
 * @file
 * Парсит содержимое вкладок на детальной странице меры поддержки:
 * требования, порядок получения, необходимые документы.
 * Парсер предполагает, что драйвер уже находится на странице вкладки.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * парсер работает с актуальным драйвером.
 */

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;

/**
 * Класс TabParser извлекает текст из вкладки по CSS-селектору.
 * Не выполняет навигацию – только парсит текущую страницу.
 */
class TabParser
{
    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждом парсинге.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder Держатель Selenium WebDriver.
     */
    public function __construct(DriverHolder $driverHolder)
    {
        $this->driverHolder = $driverHolder;
    }

    /**
     * Парсит содержимое вкладки на текущей странице по заданному CSS-селектору.
     * Ожидает, что драйвер уже загрузил нужную страницу вкладки.
     *
     * @param string $selector CSS-селектор контента вкладки
     * @return string          Текст содержимого вкладки или '[контент не найден]'
     */
    public function parse(string $selector): string
    {
        try {
            $driver = $this->driverHolder->getDriver();

            // Ожидание появления элемента по CSS-селектору (видимый контент)
            $driver->wait(10)->until(
                WebDriverExpectedCondition::visibilityOfElementLocated(
                    WebDriverBy::cssSelector($selector)
                )
            );
            $contentEl = $driver->findElement(WebDriverBy::cssSelector($selector));
            return $contentEl->getText();
        } catch (\Exception $e) {
            Logger::log("Ошибка парсинга вкладки (селектор: {$selector}): " . $e->getMessage());
            return '[контент не найден]';
        }
    }
}