<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Фабрика для создания экземпляра Selenium WebDriver с антипарсерными
 * настройками.
 *
 * Поддерживает выбор браузера, ротацию параметров, дополнительные
 * опции, размер окна, язык, стратегию загрузки, таймауты, повторные
 * попытки.
 *
 * Все настройки передаются из конфига одним массивом. Ротация
 * параметров выполняется при каждом вызове create(). Класс
 * нестатический, зависимости передаются через конструктор.
 */

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Firefox\FirefoxOptions;
use GispScraper\helpers\Logger;

/**
 * Класс DriverFactory создаёт и настраивает RemoteWebDriver.
 * Параметры берутся из массива конфигурации (секция 'selenium' и 'human_behavior').
 */
class DriverFactory
{
    /**
     * Конфигурация Selenium (секция 'selenium' из config.php).
     * Содержит настройки браузера, ротации, размеров окна, языка, стратегии загрузки и т.д.
     *
     * @var array
     */
    private array $seleniumConfig;

    /**
     * Конфигурация эмуляции человеческого поведения (секция 'human_behavior' из config.php).
     * Включает эмуляцию скролла, кликов, пауз и движения мыши.
     *
     * @var array
     */
    private array $humanBehaviorConfig;

    /**
     * Конструктор.
     *
     * @param array $seleniumConfig      Конфигурация Selenium
     * @param array $humanBehaviorConfig Конфигурация эмуляции поведения
     */
    public function __construct(
        array $seleniumConfig,
        array $humanBehaviorConfig
    ) {
        $this->seleniumConfig = $seleniumConfig;
        $this->humanBehaviorConfig = $humanBehaviorConfig;
    }

    /**
     * Создаёт и возвращает экземпляр RemoteWebDriver.
     * Реализована ротация для браузеров, размера окна, языка, стратегии загрузки.
     * В случае ошибки логирует сообщение и возвращает null.
     *
     * @return RemoteWebDriver|null Экземпляр драйвера или null при ошибке
     */
    public function create(): ?RemoteWebDriver
    {
        try {
            // Хост Selenium – обязательный параметр
            $host = $this->seleniumConfig['host'] ?? null;
            if ($host === null) {
                Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_HOST не задан в .env.");
                throw new \RuntimeException("SELENIUM_HOST не определён в конфигурации окружения.");
            }

            $browser = $this->getBrowser();
            $windowSize = $this->getWindowSize();
            $language = $this->getLanguage();
            $pageLoadStrategy = $this->getPageLoadStrategy();

            // Необязательные параметры с логированием предупреждений при отсутствии
            $options = $this->seleniumConfig['options'] ?? null;
            if ($options === null) {
                Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_OPTIONS не задан, список опций пуст.");
                $options = [];
            } elseif (is_string($options)) {
                $options = array_filter(explode(',', $options));
            } else {
                $options = [];
            }

            $headless = $this->seleniumConfig['headless'] ?? null;
            if ($headless === null) {
                Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_HEADLESS не задан, отключён headless-режим.");
                $headless = false;
            } else {
                $headless = filter_var($headless, FILTER_VALIDATE_BOOLEAN);
            }

            $acceptInsecureCerts = $this->seleniumConfig['accept_insecure_certs'] ?? null;
            if ($acceptInsecureCerts === null) {
                Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_ACCEPT_INSECURE_CERTS не задан, принимаем недействительные сертификаты.");
                $acceptInsecureCerts = true; // обычно нужно для тестов
            } else {
                $acceptInsecureCerts = filter_var($acceptInsecureCerts, FILTER_VALIDATE_BOOLEAN);
            }

            $retries = $this->seleniumConfig['retries'] ?? null;
            if ($retries === null) {
                Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_RETRIES не задан, используется значение по умолчанию 3.");
                $retries = 3;
            } else {
                $retries = (int)$retries;
            }

            $waitTimeout = $this->seleniumConfig['wait_timeout'] ?? null;
            if ($waitTimeout === null) {
                Logger::log("ПРЕДУПРЕЖДЕНИЕ: SELENIUM_WAIT_TIMEOUT не задан, используется значение по умолчанию 10.");
                $waitTimeout = 10;
            } else {
                $waitTimeout = (int)$waitTimeout;
            }

            $capabilities = $this->buildCapabilities(
                $browser,
                $options,
                $headless,
                $windowSize,
                $language,
                $pageLoadStrategy,
                $acceptInsecureCerts
            );

            $driver = RemoteWebDriver::create($host, $capabilities);

            Logger::log("Selenium драйвер создан (браузер: {$browser}, размер: {$windowSize}, язык: {$language}, стратегия: {$pageLoadStrategy})");

            return $driver;
        } catch (\Exception $e) {
            Logger::log("Ошибка создания Selenium драйвера: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Выбирает браузер с учётом ротации (если включена).
     * Если SELENIUM_BROWSER не задан – выбрасывает исключение.
     * Если SELENIUM_BROWSER_ROTATION не задан – по умолчанию false.
     * Если SELENIUM_BROWSER_LIST не задан – список браузеров пуст.
     *
     * @return string Имя браузера (chrome, firefox, edge)
     * @throws \RuntimeException Если SELENIUM_BROWSER не задан в .env
     */
    private function getBrowser(): string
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
        return $browser;
    }

    /**
     * Выбирает размер окна браузера с учётом ротации (если включена).
     * Если SELENIUM_WINDOW_SIZE не задан – выбрасывает исключение.
     * Если SELENIUM_WINDOW_SIZE_ROTATION не задан – по умолчанию false.
     * Если SELENIUM_WINDOW_SIZE_LIST не задан – список размеров пуст.
     *
     * @return string Размер окна в формате "ширинаxвысота" (например, "1920x1080")
     * @throws \RuntimeException Если SELENIUM_WINDOW_SIZE не задан в .env
     */
    private function getWindowSize(): string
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
        return $windowSize;
    }

    /**
     * Выбирает язык браузера с учётом ротации (если включена).
     * Если SELENIUM_LANGUAGE не задан – выбрасывает исключение.
     * Если SELENIUM_LANGUAGE_ROTATION не задан – по умолчанию false.
     * Если SELENIUM_LANGUAGE_LIST не задан – список языков пуст.
     *
     * @return string Код языка (например, "ru-RU", "en-US")
     * @throws \RuntimeException Если SELENIUM_LANGUAGE не задан в .env
     */
    private function getLanguage(): string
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
        return $language;
    }

    /**
     * Выбирает стратегию загрузки страницы с учётом ротации (если включена).
     * Если SELENIUM_PAGE_LOAD_STRATEGY не задан – выбрасывает исключение.
     * Если SELENIUM_PAGE_LOAD_STRATEGY_ROTATION не задан – по умолчанию false.
     * Если SELENIUM_PAGE_LOAD_STRATEGY_LIST не задан – список стратегий пуст.
     *
     * @return string Стратегия загрузки: normal, eager, none
     * @throws \RuntimeException Если SELENIUM_PAGE_LOAD_STRATEGY не задан в .env
     */
    private function getPageLoadStrategy(): string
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
        return $strategy;
    }

    /**
     * Формирует DesiredCapabilities для указанного браузера с учётом опций.
     *
     * @param string $browser             Имя браузера (chrome, firefox, edge)
     * @param array  $options             Дополнительные аргументы командной строки
     * @param bool   $headless            Запускать в headless-режиме
     * @param string $windowSize          Размер окна
     * @param string $language            Язык браузера
     * @param string $pageLoadStrategy    Стратегия загрузки страницы
     * @param bool   $acceptInsecureCerts Принимать недействительные SSL-сертификаты
     * @return DesiredCapabilities        Настроенные capabilities для WebDriver
     */
    private function buildCapabilities(
        string $browser,
        array $options,
        bool $headless,
        string $windowSize,
        string $language,
        string $pageLoadStrategy,
        bool $acceptInsecureCerts
    ): DesiredCapabilities {
        switch (strtolower($browser)) {
            case 'firefox':
                $capabilities = DesiredCapabilities::firefox();
                $firefoxOptions = new FirefoxOptions();
                $firefoxArgs = [];
                if ($headless) {
                    $firefoxArgs[] = '--headless';
                }
                if (!empty($options) && is_array($options)) {
                    $firefoxArgs = array_merge($firefoxArgs, $options);
                }
                if (!empty($firefoxArgs)) {
                    $firefoxOptions->addArguments($firefoxArgs);
                }
                $capabilities->setCapability(FirefoxOptions::CAPABILITY, $firefoxOptions);
                break;
            case 'edge':
                $capabilities = DesiredCapabilities::microsoftEdge();
                $capabilities->setCapability('browserName', 'MicrosoftEdge');
                $capabilities->setCapability('platformName', 'linux');
                $chromeOptions = new ChromeOptions();
                $edgeArgs = [
                    '--no-sandbox',
                    '--disable-dev-shm-usage',
                    "--window-size={$windowSize}",
                    "--lang={$language}",
                ];
                if ($headless) {
                    $edgeArgs[] = '--headless';
                }
                if (!empty($options)) {
                    $edgeArgs = array_merge($edgeArgs, $options);
                }
                $chromeOptions->addArguments($edgeArgs);
                $capabilities->setCapability('ms:edgeOptions', $chromeOptions);
                break;
            case 'chrome':
            default:
                $capabilities = DesiredCapabilities::chrome();
                $chromeOptions = new ChromeOptions();
                if ($headless) {
                    $chromeOptions->addArguments(['--headless']);
                }
                if (!empty($options)) {
                    $chromeOptions->addArguments($options);
                }
                $chromeOptions->addArguments(["--window-size={$windowSize}", "--lang={$language}"]);
                $capabilities->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);
                break;
        }
        $capabilities->setCapability('acceptInsecureCerts', $acceptInsecureCerts);
        $capabilities->setCapability('pageLoadStrategy', $pageLoadStrategy);
        return $capabilities;
    }
}
