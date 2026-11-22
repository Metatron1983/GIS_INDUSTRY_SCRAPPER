<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Переключение между основным документом и вложенными iframe.
 *
 * Класс знает только о DOM и о Selenium. Не знает ни о правовых
 * системах, ни о структуре конкретных сайтов. Все операции —
 * универсальные: переключиться в iframe по CSS-селектору, вернуться
 * в основной документ.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * FrameSwitcher работает с актуальным драйвером, а не со старым
 * мёртвым.
 */

use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\WebDriverBy;
use GispScraper\helpers\Logger;

/**
 * Класс FrameSwitcher — переключение контекста между основным
 * документом и вложенными iframe.
 *
 * Все методы возвращают true при успехе и false при ошибке.
 * Ошибки логируются, наружу исключения не выбрасываются.
 */
class FrameSwitcher
{
    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждой операции.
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
     * Переключается в iframe, найденный по CSS-селектору.
     *
     * @param string $selector CSS-селектор iframe.
     * @return bool true — переключение успешно, false — iframe не найден
     *              или произошла ошибка.
     */
    public function switchToFrame(string $selector): bool
    {
        try {
            $driver = $this->driverHolder->getDriver();
            $iframe = $driver->findElement(WebDriverBy::cssSelector($selector));
            $driver->switchTo()->frame($iframe);
            return true;
        } catch (WebDriverException $e) {
            Logger::log(
                "FrameSwitcher: не удалось переключиться в iframe '{$selector}': "
                    . $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Возвращается в основной документ (верхний уровень контекста).
     *
     * @return bool true — переключение успешно, false — ошибка.
     */
    public function switchToDefault(): bool
    {
        try {
            $this->driverHolder->getDriver()->switchTo()->defaultContent();
            return true;
        } catch (WebDriverException $e) {
            Logger::log(
                "FrameSwitcher: не удалось вернуться в основной документ: "
                    . $e->getMessage()
            );
            return false;
        }
    }
}