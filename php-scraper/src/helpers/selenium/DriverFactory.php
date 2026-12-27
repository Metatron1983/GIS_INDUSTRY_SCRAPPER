<?php

namespace GispScraper\helpers\selenium;

use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use GispScraper\helpers\Logger;

/**
 * @file
 * Фабрика экземпляра Selenium WebDriver.
 *
 * Проверка конфига — SeleniumConfigValidator, выбор браузера и
 * параметров с ротацией — RotationSelector, capabilities —
 * CapabilitiesBuilder. Фабрика только связывает их и создаёт драйвер.
 */
class DriverFactory
{
    /**
     * Проверка конфигурации.
     * @var SeleniumConfigValidator
     */
    private SeleniumConfigValidator $configValidator;

    /**
     * Выбор параметров с ротацией.
     * @var RotationSelector
     */
    private RotationSelector $rotationSelector;

    /**
     * Сборка capabilities.
     * @var CapabilitiesBuilder
     */
    private CapabilitiesBuilder $capabilitiesBuilder;

    /**
     * Конструктор.
     *
     * @param array $seleniumConfig      Конфигурация Selenium.
     * @param array $humanBehaviorConfig Конфигурация эмуляции поведения (не используется).
     */
    public function __construct(
        array $seleniumConfig,
        array $humanBehaviorConfig
    ) {
        $this->configValidator = new SeleniumConfigValidator($seleniumConfig);
        $this->rotationSelector = new RotationSelector($seleniumConfig);
        $this->capabilitiesBuilder = new CapabilitiesBuilder();
    }

    /**
     * Создаёт и возвращает экземпляр RemoteWebDriver.
     *
     * @return RemoteWebDriver|null Экземпляр драйвера или null при ошибке.
     */
    public function create(): ?RemoteWebDriver
    {
        try {
            $config = $this->configValidator->validate();
            $browser = $this->rotationSelector->getBrowser();
            $windowSize = $this->rotationSelector->getWindowSize();
            $language = $this->rotationSelector->getLanguage();
            $pageLoadStrategy = $this->rotationSelector->getPageLoadStrategy();

            $capabilities = $this->capabilitiesBuilder->build(
                $browser,
                $config['options'],
                $config['headless'],
                $windowSize,
                $language,
                $pageLoadStrategy,
                $config['accept_insecure_certs']
            );

            $driver = RemoteWebDriver::create($config['host'], $capabilities);

            if (strtolower($browser) === 'chrome') {
                try {
                    $devTools = new ChromeDevToolsDriver($driver);
                    $devTools->execute('Page.addScriptToEvaluateOnNewDocument', [
                        'source' => "Object.defineProperty(navigator, 'webdriver', { get: () => false });",
                    ]);
                    Logger::log('Selenium: CDP-скрипт скрытия navigator.webdriver добавлен');
                } catch (\Throwable $e) {
                    Logger::log('Selenium: не удалось добавить CDP-скрипт: ' . $e->getMessage());
                }
            }

            Logger::log("Selenium драйвер создан (браузер: {$browser}, размер: {$windowSize}, язык: {$language}, стратегия: {$pageLoadStrategy})");

            return $driver;
        } catch (\Exception $e) {
            Logger::log("Ошибка создания Selenium драйвера: " . $e->getMessage());
            return null;
        }
    }
}
