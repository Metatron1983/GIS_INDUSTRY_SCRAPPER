<?php

namespace GispScraper\helpers\selenium;

use GispScraper\helpers\Logger;

/**
 * @file
 * Выбор браузера, размера окна, языка и стратегии загрузки
 * с учётом ротации.
 *
 * Если ротация выключена или список пуст — возвращается базовое
 * значение из конфига. Обязательные значения проверяются здесь.
 */
final class RotationSelector
{
    /**
     * Конфигурация Selenium.
     * @var array
     */
    private array $seleniumConfig;

    /**
     * Конструктор.
     *
     * @param array $seleniumConfig Конфигурация Selenium.
     */
    public function __construct(array $seleniumConfig)
    {
        $this->seleniumConfig = $seleniumConfig;
    }

    /**
     * Выбирает браузер.
     *
     * @return string
     * @throws \RuntimeException Если SELENIUM_BROWSER не задан.
     */
    public function getBrowser(): string
    {
        $browser = $this->seleniumConfig['browser'] ?? null;
        if ($browser === null) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_BROWSER не задан в .env.");
            throw new \RuntimeException("SELENIUM_BROWSER не определён в конфигурации окружения.");
        }

        $rotation = $this->seleniumConfig['browser_rotation'] ?? null;
        if ($rotation === null) {
            Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_BROWSER_ROTATION не задан, ротация отключена.");
            $rotation = false;
        } else {
            $rotation = filter_var($rotation, FILTER_VALIDATE_BOOLEAN);
        }

        $browserList = $this->seleniumConfig['browser_list'] ?? null;
        if ($browserList !== null && is_string($browserList)) {
            $browserList = array_filter(explode(',', $browserList));
        } else {
            $browserList = [];
        }

        if ($rotation && !empty($browserList)) {
            $browser = $browserList[array_rand($browserList)];
            Logger::log("Ротация браузеров: выбран {$browser}");
        }

        return (string) $browser;
    }

    /**
     * Выбирает размер окна.
     *
     * @return string
     * @throws \RuntimeException Если SELENIUM_WINDOW_SIZE не задан.
     */
    public function getWindowSize(): string
    {
        $windowSize = $this->seleniumConfig['window_size'] ?? null;
        if ($windowSize === null) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_WINDOW_SIZE не задан в .env.");
            throw new \RuntimeException("SELENIUM_WINDOW_SIZE не определён в конфигурации окружения.");
        }

        $rotation = $this->seleniumConfig['window_size_rotation'] ?? null;
        if ($rotation === null) {
            Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_WINDOW_SIZE_ROTATION не задан, ротация размера окна отключена.");
            $rotation = false;
        } else {
            $rotation = filter_var($rotation, FILTER_VALIDATE_BOOLEAN);
        }

        $sizeList = $this->seleniumConfig['window_size_list'] ?? null;
        if ($sizeList !== null && is_string($sizeList)) {
            $sizeList = array_filter(explode(',', $sizeList));
        } else {
            $sizeList = [];
        }

        if ($rotation && !empty($sizeList)) {
            $windowSize = $sizeList[array_rand($sizeList)];
            Logger::log("Ротация размера окна: {$windowSize}");
        }

        return (string) $windowSize;
    }

    /**
     * Выбирает язык.
     *
     * @return string
     * @throws \RuntimeException Если SELENIUM_LANGUAGE не задан.
     */
    public function getLanguage(): string
    {
        $language = $this->seleniumConfig['language'] ?? null;
        if ($language === null) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_LANGUAGE не задан в .env.");
            throw new \RuntimeException("SELENIUM_LANGUAGE не определён в конфигурации окружения.");
        }

        $rotation = $this->seleniumConfig['language_rotation'] ?? null;
        if ($rotation === null) {
            Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_LANGUAGE_ROTATION не задан, ротация языка отключена.");
            $rotation = false;
        } else {
            $rotation = filter_var($rotation, FILTER_VALIDATE_BOOLEAN);
        }

        $languageList = $this->seleniumConfig['language_list'] ?? null;
        if ($languageList !== null && is_string($languageList)) {
            $languageList = array_filter(explode(',', $languageList));
        } else {
            $languageList = [];
        }

        if ($rotation && !empty($languageList)) {
            $language = $languageList[array_rand($languageList)];
            Logger::log("Ротация языка: {$language}");
        }

        return (string) $language;
    }

    /**
     * Выбирает стратегию загрузки.
     *
     * @return string
     * @throws \RuntimeException Если SELENIUM_PAGE_LOAD_STRATEGY не задан.
     */
    public function getPageLoadStrategy(): string
    {
        $strategy = $this->seleniumConfig['page_load_strategy'] ?? null;
        if ($strategy === null) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_PAGE_LOAD_STRATEGY не задан в .env.");
            throw new \RuntimeException("SELENIUM_PAGE_LOAD_STRATEGY не определён в конфигурации окружения.");
        }

        $rotation = $this->seleniumConfig['page_load_strategy_rotation'] ?? null;
        if ($rotation === null) {
            Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_PAGE_LOAD_STRATEGY_ROTATION не задан, ротация стратегии отключена.");
            $rotation = false;
        } else {
            $rotation = filter_var($rotation, FILTER_VALIDATE_BOOLEAN);
        }

        $strategyList = $this->seleniumConfig['page_load_strategy_list'] ?? null;
        if ($strategyList !== null && is_string($strategyList)) {
            $strategyList = array_filter(explode(',', $strategyList));
        } else {
            $strategyList = [];
        }

        if ($rotation && !empty($strategyList)) {
            $strategy = $strategyList[array_rand($strategyList)];
            Logger::log("Ротация стратегии загрузки: {$strategy}");
        }

        return (string) $strategy;
    }
}
