<?php

namespace GispScraper\scrapers\gisp\helpers;

/**
 * @file
 * Предоставляет универсальный метод для получения HTML-кода страницы.
 * Выбирает между Guzzle (быстро) и Selenium (для динамического контента).
 * Поддерживает ротацию User-Agent, Accept-Language, Referer.
 */

use GuzzleHttp\Client;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverFactory;
use GispScraper\helpers\selenium\PageLoader;

/**
 * Класс HtmlFetcher инкапсулирует логику выбора способа загрузки HTML.
 * Использует Guzzle для статических страниц и Selenium для динамического контента.
 * Заголовки и User-Agent ротируются для обхода блокировок.
 */
class HtmlFetcher
{
    /**
     * Конфигурация HTTP (секция 'http' из config.php).
     * @var array
     */
    private array $httpConfig;

    /**
     * Фабрика для создания драйвера Selenium.
     * @var DriverFactory
     */
    private DriverFactory $driverFactory;

    /**
     * Загрузчик страниц через Selenium.
     * @var PageLoader
     */
    private PageLoader $pageLoader;

    /**
     * HTTP-клиент Guzzle.
     * @var Client
     */
    private Client $guzzleClient;

    /**
     * Конструктор.
     * Все обязательные параметры должны быть заданы в .env.
     *
     * @param array $httpConfig           Конфигурация HTTP (должна содержать user_agents, headers, timeout)
     * @param DriverFactory $driverFactory
     * @param PageLoader $pageLoader
     * @throws \RuntimeException Если отсутствуют обязательные параметры (user_agents, timeout)
     */
    public function __construct(
        array $httpConfig,
        DriverFactory $driverFactory,
        PageLoader $pageLoader
    ) {
        $this->httpConfig = $httpConfig;
        $this->driverFactory = $driverFactory;
        $this->pageLoader = $pageLoader;

        // ----- Обработка User-Agent'ов (обязательный параметр) -----
        if (!isset($this->httpConfig['user_agents'])) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: USER_AGENTS не задан в .env.");
            throw new \RuntimeException("USER_AGENTS не определён в конфигурации окружения.");
        }

        // Если пришла строка – преобразуем в массив через разделитель "|"
        if (is_string($this->httpConfig['user_agents'])) {
            $this->httpConfig['user_agents'] = array_filter(explode('|', $this->httpConfig['user_agents']));
        }

        // Проверяем, что после преобразования список не пуст
        if (empty($this->httpConfig['user_agents'])) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: USER_AGENTS не содержит ни одного допустимого User-Agent.");
            throw new \RuntimeException("USER_AGENTS пуст или содержит только пустые строки.");
        }

        // ----- Обработка таймаута (обязательный параметр) -----
        if (!isset($this->httpConfig['timeout'])) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: HTTP_TIMEOUT не задан в .env.");
            throw new \RuntimeException("HTTP_TIMEOUT не определён в конфигурации окружения.");
        }
        $timeout = (int)$this->httpConfig['timeout'];

        // ----- Создание Guzzle-клиента -----
        $this->guzzleClient = new Client([
            'timeout' => $timeout,
            'headers' => $this->buildGuzzleHeaders(),
        ]);
    }

    /**
     * Загружает HTML-код страницы.
     *
     * @param string $url           URL страницы
     * @param bool $useSelenium     true – использовать Selenium, false – Guzzle
     * @param string|null $waitSelector CSS-селектор для ожидания (только для Selenium)
     * @return string|null          HTML-код или null при ошибке
     */
    public function fetchHtml(string $url, bool $useSelenium = false, ?string $waitSelector = null): ?string
    {
        if ($useSelenium) {
            return $this->fetchViaSelenium($url, $waitSelector);
        }

        return $this->fetchViaGuzzle($url);
    }

    /**
     * Загружает HTML через Guzzle.
     * Ротирует заголовки перед каждым запросом.
     *
     * @param string $url
     * @return string|null
     */
    private function fetchViaGuzzle(string $url): ?string
    {
        try {
            $this->rotateGuzzleHeaders();
            $response = $this->guzzleClient->get($url);
            return (string) $response->getBody();
        } catch (\Exception $e) {
            Logger::log("Guzzle ошибка при загрузке {$url}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Загружает HTML через Selenium.
     * Создаёт драйвер через фабрику, загружает страницу через PageLoader.
     *
     * @param string $url
     * @param string|null $waitSelector
     * @return string|null
     */
    private function fetchViaSelenium(string $url, ?string $waitSelector): ?string
    {
        try {
            $driver = $this->driverFactory->create();
            if (!$driver) {
                Logger::log("Не удалось создать Selenium драйвер для {$url}");
                return null;
            }

            $html = $this->pageLoader->loadPage($url, $waitSelector);
            $driver->quit();

            return $html;
        } catch (\Exception $e) {
            Logger::log("Selenium ошибка при загрузке {$url}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Формирует начальные заголовки для Guzzle.
     * Включает ротацию User-Agent, Accept-Language, Referer.
     *
     * @return array
     */
    private function buildGuzzleHeaders(): array
    {
        $headers = $this->httpConfig['headers'] ?? [];
        $headers['User-Agent'] = $this->getRandomUserAgent();
        $headers['Accept-Language'] = $this->getRandomAcceptLanguage();
        $headers['Referer'] = $this->getRandomReferer();
        $headers['Accept-Encoding'] = 'gzip, deflate, br';

        return $headers;
    }

    /**
     * Ротирует заголовки Guzzle (User-Agent, Accept-Language, Referer) перед каждым запросом.
     *
     * @return void
     */
    private function rotateGuzzleHeaders(): void
    {
        $this->guzzleClient->setHeader('User-Agent', $this->getRandomUserAgent());
        $this->guzzleClient->setHeader('Accept-Language', $this->getRandomAcceptLanguage());
        $this->guzzleClient->setHeader('Referer', $this->getRandomReferer());
    }

    /**
     * Возвращает случайный User-Agent из списка.
     * Список уже проверен в конструкторе, поэтому он не пуст.
     *
     * @return string
     * @throws \RuntimeException Если список внезапно оказался пустым
     */
    private function getRandomUserAgent(): string
    {
        $userAgents = $this->httpConfig['user_agents'];
        if (empty($userAgents)) {
            Logger::log("КРИТИЧЕСКАЯ ОШИБКА: Список User-Agent'ов пуст.");
            throw new \RuntimeException("User-Agent список пуст, хотя должен быть задан.");
        }
        return $userAgents[array_rand($userAgents)];
    }

    /**
     * Возвращает случайный Accept-Language из жёстко заданного списка.
     *
     * @return string
     */
    private function getRandomAcceptLanguage(): string
    {
        $languages = ['ru-RU,ru;q=0.9,en;q=0.8', 'en-US,en;q=0.9', 'fr-FR,fr;q=0.8', 'de-DE,de;q=0.8'];
        return $languages[array_rand($languages)];
    }

    /**
     * Возвращает случайный Referer из жёстко заданного списка.
     *
     * @return string
     */
    private function getRandomReferer(): string
    {
        $referers = ['https://gisp.gov.ru/', 'https://yandex.ru/', 'https://google.com/', 'https://mail.ru/'];
        return $referers[array_rand($referers)];
    }
}
