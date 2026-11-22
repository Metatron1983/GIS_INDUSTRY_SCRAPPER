<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Эмуляция человеческого поведения в браузере.
 *
 * Класс знает только о Selenium WebDriver. Не знает ни о правовых
 * системах, ни о структуре конкретных сайтов, ни о загрузке страниц.
 * Все операции — универсальные антипарсерные приёмы: скролл, паузы,
 * движение мыши.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * HumanEmulator работает с актуальным драйвером, а не со старым
 * мёртвым.
 */

use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\Interactions\WebDriverActions;
use GispScraper\helpers\Logger;

/**
 * Класс HumanEmulator — эмуляция человеческого поведения.
 *
 * Используется для мимикрии под реального пользователя при работе
 * через Selenium. Включает скролл по странице, случайные паузы
 * и (опционально) движение мыши.
 */
class HumanEmulator
{
    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждой операции.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Включать ли эмуляцию движения мыши.
     * @var bool
     */
    private bool $emulateMouse;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder Держатель Selenium WebDriver.
     * @param bool         $emulateMouse Включать эмуляцию движения мыши.
     */
    public function __construct(DriverHolder $driverHolder, bool $emulateMouse = false)
    {
        $this->driverHolder = $driverHolder;
        $this->emulateMouse = $emulateMouse;
    }

    /**
     * Выполняет полный цикл эмуляции поведения: скролл, паузы,
     * опционально — движение мыши.
     *
     * @return void
     */
    public function emulate(): void
    {
        try {
            $driver = $this->driverHolder->getDriver();

            // Скролл вниз на половину высоты страницы
            $driver->executeScript("window.scrollTo(0, document.body.scrollHeight / 2);");
            usleep(rand(200000, 800000)); // 0.2–0.8 сек

            // Скролл вверх
            $driver->executeScript("window.scrollTo(0, 0);");
            usleep(rand(100000, 500000)); // 0.1–0.5 сек

            // Случайная пауза
            usleep(rand(500000, 1500000)); // 0.5–1.5 сек

            // Эмуляция движения мыши, если включена
            if ($this->emulateMouse) {
                $this->emulateMouseMovement();
            }
        } catch (WebDriverException $e) {
            Logger::log("HumanEmulator: ошибка при эмуляции поведения: " . $e->getMessage());
        }
    }

    /**
     * Эмулирует случайное движение мыши по странице.
     * Использует WebDriverActions для перемещения курсора.
     *
     * @return void
     */
    private function emulateMouseMovement(): void
    {
        try {
            $actions = new WebDriverActions($this->driverHolder->getDriver());
            // Первое движение (случайные координаты)
            $x = rand(100, 800);
            $y = rand(100, 600);
            $actions->moveByOffset($x, $y)->perform();
            usleep(rand(100000, 300000)); // 0.1–0.3 сек

            // Второе движение (другие координаты)
            $x = rand(200, 900);
            $y = rand(200, 500);
            $actions->moveByOffset($x, $y)->perform();
            usleep(rand(100000, 300000));
        } catch (WebDriverException $e) {
            Logger::log("HumanEmulator: ошибка при эмуляции движения мыши: " . $e->getMessage());
        }
    }
}