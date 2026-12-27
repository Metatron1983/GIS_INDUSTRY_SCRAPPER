<?php

namespace GispScraper\helpers\selenium;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Firefox\FirefoxOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;

/**
 * @file
 * Сборка DesiredCapabilities по браузеру и параметрам.
 *
 * Не создаёт драйвер и не занимается ротацией: получает уже
 * выбранные браузер, окно, язык и стратегию.
 */
final class CapabilitiesBuilder
{
    /**
     * Формирует DesiredCapabilities.
     *
     * @param string $browser             Имя браузера.
     * @param array  $options             Дополнительные аргументы.
     * @param bool   $headless            Headless-режим.
     * @param string $windowSize          Размер окна.
     * @param string $language            Язык браузера.
     * @param string $pageLoadStrategy    Стратегия загрузки.
     * @param bool   $acceptInsecureCerts Принимать недействительные сертификаты.
     * @return DesiredCapabilities
     */
    public function build(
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
                $firefoxOptions->setPreference('dom.webdriver.enabled', false);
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
                    '--disable-blink-features=AutomationControlled',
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
                $chromeOptions->setExperimentalOption('excludeSwitches', ['enable-automation']);
                $chromeOptions->setExperimentalOption('useAutomationExtension', false);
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
                $chromeOptions->addArguments([
                    '--disable-blink-features=AutomationControlled',
                    '--enable-webgl',
                    '--ignore-gpu-blocklist',
                    '--enable-unsafe-swiftshader',
                    '--use-angle=swiftshader',
                    "--window-size={$windowSize}",
                    "--lang={$language}",
                ]);
                $chromeOptions->setExperimentalOption('excludeSwitches', ['enable-automation']);
                $chromeOptions->setExperimentalOption('useAutomationExtension', false);
                $capabilities->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);
                break;
        }

        $capabilities->setCapability('acceptInsecureCerts', $acceptInsecureCerts);
        $capabilities->setCapability('pageLoadStrategy', $pageLoadStrategy);

        return $capabilities;
    }
}
