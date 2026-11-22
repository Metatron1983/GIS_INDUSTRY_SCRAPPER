<?php

namespace GispScraper\scrapers\gisp\parsers;

/**
 * @file
 * Парсит основную информацию с детальной страницы меры поддержки:
 * назначение, блок "Что вы можете получить", объединяя их в одно поле purpose.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * парсер работает с актуальным драйвером.
 */

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;

/**
 * Класс MeasureDetailParser извлекает назначение и блок "Что вы можете получить".
 * Использует Selenium для работы с динамическим контентом.
 *
 * DRY: дублирующаяся логика ожидания и извлечения текста по XPath вынесена
 * в приватный хелпер extractTextByXPathHelper.
 */
class MeasureDetailParser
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
     * Парсит назначение и блок "Что вы можете получить" со страницы меры.
     * Объединяет оба блока через разделитель "---".
     *
     * @return string Объединённый текст (назначение + "Что вы можете получить")
     */
    public function parse(): string
    {
        $driver = $this->driverHolder->getDriver();

        $purpose = $this->parsePurpose($driver);
        $whatYouGet = $this->parseWhatYouGet($driver);

        if (!empty($whatYouGet)) {
            $purpose .= "\n\n---\n\n" . $whatYouGet;
        }

        return $purpose;
    }

    /**
     * Извлекает текст из блока "Назначение".
     *
     * @param RemoteWebDriver $driver Актуальный драйвер Selenium.
     * @return string Текст назначения или пустая строка
     */
    private function parsePurpose(RemoteWebDriver $driver): string
    {
        return $this->extractTextByXPathHelper(
            $driver,
            "//h2[contains(text(),'Назначение')]/following-sibling::div[1]",
            "Блок 'Назначение' не найден на странице"
        );
    }

    /**
     * Извлекает текст из блока "Что вы можете получить".
     *
     * @param RemoteWebDriver $driver Актуальный драйвер Selenium.
     * @return string Текст блока или пустая строка
     */
    private function parseWhatYouGet(RemoteWebDriver $driver): string
    {
        return $this->extractTextByXPathHelper(
            $driver,
            "//h2[contains(text(),'Что вы можете получить')]/following-sibling::div[1]",
            "Блок 'Что вы можете получить' не найден на странице"
        );
    }

    /**
     * Вспомогательный метод для извлечения текста элемента по XPath с ожиданием.
     * Инкапсулирует повторяющуюся логику: ожидание появления элемента,
     * поиск, извлечение текста и логирование ошибки.
     *
     * Драйвер передаётся параметром, чтобы метод работал с тем
     * экземпляром, который актуален на момент вызова (после
     * recreate() в Scraper это уже новый драйвер).
     *
     * @param RemoteWebDriver $driver     Актуальный драйвер Selenium.
     * @param string          $xpath      XPath-выражение для поиска элемента
     * @param string          $logMessage Сообщение для лога в случае ошибки
     * @return string                     Текст элемента или пустая строка при ошибке
     */
    private function extractTextByXPathHelper(RemoteWebDriver $driver, string $xpath, string $logMessage): string
    {
        try {
            $driver->wait(10)->until(
                WebDriverExpectedCondition::presenceOfElementLocated(
                    WebDriverBy::xpath($xpath)
                )
            );
            $element = $driver->findElement(WebDriverBy::xpath($xpath));
            return $element->getText();
        } catch (\Exception $e) {
            Logger::log($logMessage . ": " . $e->getMessage());
            return '';
        }
    }
}