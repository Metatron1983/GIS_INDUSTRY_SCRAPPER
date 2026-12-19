<?php

namespace GispScraper\helpers\selenium;

use GispScraper\helpers\Logger;

/**
 * @file
 * Проверка и нормализация конфигурации Selenium.
 *
 * Отвечает за обязательный host и необязательные options/headless/
 * accept_insecure_certs. Браузер, окно, язык и стратегия загрузки
 * выбираются RotationSelector.
 */
final class SeleniumConfigValidator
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
     * Нормализует конфигурацию.
     *
     * @return array{host: string, options: array, headless: bool, accept_insecure_certs: bool}
     * @throws \RuntimeException Если не задан host.
     */
    public function validate(): array
    {
        $host = $this->seleniumConfig['host'] ?? null;
        if ($host === null) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: SELENIUM_HOST не задан в .env.");
            throw new \RuntimeException("SELENIUM_HOST не определён в конфигурации окружения.");
        }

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
            $acceptInsecureCerts = true;
        } else {
            $acceptInsecureCerts = filter_var($acceptInsecureCerts, FILTER_VALIDATE_BOOLEAN);
        }

        return [
            'host' => (string) $host,
            'options' => $options,
            'headless' => (bool) $headless,
            'accept_insecure_certs' => (bool) $acceptInsecureCerts,
        ];
    }
}
