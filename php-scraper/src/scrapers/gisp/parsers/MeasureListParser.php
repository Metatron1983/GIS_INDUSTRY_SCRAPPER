<?php

namespace GispScraper\scrapers\gisp\parsers;

/**
 * @file
 * Парсит список мер поддержки из HTML-страницы ГИС Промышленность.
 * Извлекает ID меры, название и URL детальной страницы.
 */

use Symfony\Component\DomCrawler\Crawler;

/**
 * Класс MeasureListParser отвечает за извлечение списка мер из HTML.
 * Удаляет дубликаты по ID меры.
 */
class MeasureListParser
{
    /**
     * Парсит HTML-страницу со списком мер.
     * Ищет все ссылки, содержащие "/nmp/measure/", извлекает ID, название и относительный URL.
     *
     * @param string $html HTML-код страницы со списком
     * @return array{
     *     count: int,                          // Количество уникальных мер
     *     items: array<int, array{             // Массив мер
     *         id: string,                      // Идентификатор меры (числовой)
     *         title: string,                   // Название меры
     *         url: string                      // Относительный URL детальной страницы
     *     }>
     * }
     */
    public function parse(string $html): array
    {
        $crawler = new Crawler($html);
        $items = [];

        // Ищем все ссылки с /nmp/measure/
        $crawler->filter('a[href*="/nmp/measure/"]')->each(function ($node) use (&$items) {
            $href = $node->attr('href');
            if ($href && strpos($href, '/nmp/measure/') !== false) {
                // Извлекаем числовой ID из URL
                preg_match('/\/nmp\/measure\/(\d+)/', $href, $matches);
                $id = $matches[1] ?? null;
                if ($id) {
                    $items[] = [
                        'id' => $id,
                        'title' => trim($node->text()) ?: "Мера {$id}",
                        'url' => $href,
                    ];
                }
            }
        });

        // Удаляем дубликаты по ID (возможны повторные ссылки на одной странице)
        $unique = [];
        $seen = [];
        foreach ($items as $item) {
            if (!in_array($item['id'], $seen)) {
                $seen[] = $item['id'];
                $unique[] = $item;
            }
        }

        return ['count' => count($unique), 'items' => $unique];
    }
}
