<?php

namespace GispScraper\scrapers\gisp\services;

/**
 * @file
 * Содержит класс MeasureFetcher для получения списка мер с пагинацией.
 */

use GispScraper\infrastructure\Config;
use GispScraper\helpers\Logger;
use GispScraper\scrapers\gisp\helpers\HtmlFetcher;
use GispScraper\scrapers\gisp\parsers\MeasureListParser;
use GispScraper\scrapers\gisp\interfaces\MeasureFetcherInterface;

/**
 * Класс MeasureFetcher отвечает за получение списка мер с пагинацией.
 * Использует HtmlFetcher для загрузки HTML и MeasureListParser для извлечения данных.
 * Реализует интерфейс MeasureFetcherInterface.
 */
class MeasureFetcher implements MeasureFetcherInterface
{
    private HtmlFetcher $htmlFetcher;
    private Config $config;

    /**
     * Конструктор.
     *
     * @param HtmlFetcher $htmlFetcher
     * @param array $config
     */
    public function __construct(HtmlFetcher $htmlFetcher, Config $config)
    {
        $this->htmlFetcher = $htmlFetcher;
        $this->config = $config;
    }

    /**
     * Получает список мер для указанной страницы.
     *
     * @param int $page Номер страницы (начиная с 1)
     * @return array{
     *     count: int,                          // Количество найденных мер на странице
     *     items: array<int, array{             // Массив мер
     *         id: string,                      // Идентификатор меры (числовой)
     *         title: string,                   // Название меры
     *         url: string                      // Относительный URL детальной страницы
     *     }>
     * }
     */
    public function getMeasureList(int $page): array
    {
        $fullUrl = $this->config['navigator_url'];
        $parsed = parse_url($fullUrl);
        $path = rtrim($parsed['path'], '/');
        $query = $parsed['query'] ?? '';

        $regionId = $this->config->regionId();
        if ($regionId !== '') {
            $query = preg_replace(
                '/(^|&)region(?:%5B%5D|\[\])=[^&]*/',
                '',
                $query
            ) ?? $query;
            $query = ltrim($query, '&');
            $regionParam = 'region%5B%5D=' . rawurlencode($regionId);
            $query = $query === '' ? $regionParam : $query . '&' . $regionParam;
        }

        if ($page === 1) {
            $relative = $path . '/?' . $query;
        } else {
            $relative = $path . '/' . $page . '?' . $query;
        }

        $url = $this->config['base_url'] . $relative;
        Logger::log("Загрузка страницы {$page}: {$url}");

        // Сначала пробуем Guzzle
        $html = $this->htmlFetcher->fetchHtml($url, false);
        if (!$html || !strpos($html, 'catalog__list')) {
            Logger::log("Пробуем Selenium...");
            $html = $this->htmlFetcher->fetchHtml($url, true, 'ul.catalog__list');
        }

        if ($html) {
            $parser = new MeasureListParser();
            return $parser->parse($html);
        }

        return ['count' => 0, 'items' => []];
    }
}