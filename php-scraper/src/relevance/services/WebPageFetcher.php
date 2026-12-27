<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\PageLoader;
use GuzzleHttp\Client;
use Throwable;

/**
 * @file
 * Универсальный загрузчик HTML-страниц с fallback Guzzle → Selenium.
 *
 * Сначала пытается получить страницу через Guzzle (быстро). Если
 * Guzzle не справился или результат выглядит подозрительно — пробует
 * Selenium (медленнее, но обходит антибот и JS-рендеринг).
 *
 * Критерии «Guzzle не справился»:
 *   - исключение Guzzle (сетевая ошибка, таймаут);
 *   - HTTP-статус не 200;
 *   - размер тела меньше порога minBodySize (заглушка, редирект,
 *     пустая страница);
 *   - тело содержит маркеры антибота (cf-browser-verification,
 *     checking your browser, access denied, enable javascript,
 *     ddos-guard).
 *
 * Не знает ни о правовых системах, ни о ГИСП, ни о конкретных
 * сайтах. Не знает, что делать с полученным HTML: отдаёт его
 * вызывающему коду. Используется сценариями offline_update_*,
 * которым нужно загрузить страницу внешнего сайта.
 *
 * Загрузчик не создаёт собственный Selenium-драйвер: PageLoader
 * принимает DriverHolder, который владеет Scraper (единственный
 * владелец) и пересоздаёт драйвер при смерти сессии. Так загрузчик
 * работает с актуальным драйвером при каждом вызове.
 */

/**
 * Класс WebPageFetcher — загрузка HTML с fallback Guzzle → Selenium.
 */
final class WebPageFetcher
{
    /**
     * Маркеры антибота в теле ответа. Если найдены — переключаемся
     * на Selenium.
     * @var string[]
     */
    private const ANTIBOT_MARKERS = [
        'cf-browser-verification',
        'checking your browser',
        'access denied',
        'enable javascript and cookies to continue',
        'ddos-guard',
        'servicepipe.tech',
        'js-challenge-loader',
    ];

    /**
     * HTTP-клиент Guzzle.
     * @var Client
     */
    private Client $httpClient;

    /**
     * Загрузчик страниц через Selenium.
     * @var PageLoader
     */
    private PageLoader $pageLoader;

    /**
     * Таймаут HTTP-запроса Guzzle (сек).
     * @var int
     */
    private int $timeout;

    /**
     * Минимальный размер тела ответа Guzzle (байты). Если тело
     * меньше — считаем заглушкой и переключаемся на Selenium.
     * @var int
     */
    private int $minBodySize;

    /**
     * Конструктор.
     *
     * @param Client     $httpClient  HTTP-клиент Guzzle.
     * @param PageLoader $pageLoader  Загрузчик страниц через Selenium.
     * @param int        $timeout     Таймаут Guzzle (сек).
     * @param int        $minBodySize Минимальный размер тела ответа Guzzle (байты).
     */
    public function __construct(
        Client $httpClient,
        PageLoader $pageLoader,
        int $timeout = 30,
        int $minBodySize = 1000
    ) {
        $this->httpClient = $httpClient;
        $this->pageLoader = $pageLoader;
        $this->timeout = $timeout;
        $this->minBodySize = $minBodySize;
    }

    /**
     * Загружает HTML-код страницы.
     *
     * Сначала Guzzle. Если результат подозрителен (пустой, короткий,
     * с маркерами антибота, не 200) — Selenium. Если и Selenium не
     * смог — null.
     *
     * @param string $url URL страницы.
     * @return string|null HTML-код или null, если обе стратегии провалились.
     */
    public function fetch(string $url): ?string
    {
        $html = $this->fetchViaGuzzle($url);
        if ($html !== null && !$this->looksSuspicious($html)) {
            return $html;
        }

        Logger::log(
            "WebPageFetcher: Guzzle не подошёл для {$url}, пробую Selenium"
        );

        return $this->fetchViaSelenium($url);
    }

    /**
     * Загружает HTML через Guzzle.
     *
     * @param string $url URL страницы.
     * @return string|null HTML или null при ошибке / не-200.
     */
    private function fetchViaGuzzle(string $url): ?string
    {
        try {
            $response = $this->httpClient->get($url, [
                'timeout' => $this->timeout,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            Logger::log(
                "WebPageFetcher: ошибка Guzzle для {$url}: " . $e->getMessage()
            );
            return null;
        }

        $status = $response->getStatusCode();
        if ($status !== 200) {
            Logger::log(
                "WebPageFetcher: Guzzle вернул HTTP {$status} для {$url}"
            );
            return null;
        }

        return (string) $response->getBody();
    }

    /**
     * Загружает HTML через Selenium.
     *
     * @param string $url URL страницы.
     * @return string|null HTML или null при ошибке.
     */
    private function fetchViaSelenium(string $url): ?string
    {
        return $this->pageLoader->loadPage($url);
    }

    /**
     * Проверяет, что тело ответа Guzzle выглядит подозрительно.
     *
     * @param string $html HTML-код.
     * @return bool true — подозрительно, нужен Selenium.
     */
    private function looksSuspicious(string $html): bool
    {
        if (strlen($html) < $this->minBodySize) {
            return true;
        }

        $htmlLower = mb_strtolower($html, 'UTF-8');
        foreach (self::ANTIBOT_MARKERS as $marker) {
            if (str_contains($htmlLower, $marker)) {
                return true;
            }
        }

        return false;
    }
}
