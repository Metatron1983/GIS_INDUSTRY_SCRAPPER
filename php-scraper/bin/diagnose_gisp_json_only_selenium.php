#!/usr/bin/env php
<?php
/**
 * @file
 * Диагностика JSON-only страницы ГИСП через Selenium:
 * что реально получает парсер сразу после загрузки и что появляется
 * на странице через несколько секунд.
 *
 * Запуск:
 *   docker compose exec php-scraper php bin/diagnose_gisp_json_only_selenium.php
 *
 * Результаты:
 *   storage/logs/diagnose_gisp_json_only_selenium_immediate.html
 *   storage/logs/diagnose_gisp_json_only_selenium_later.html
 *   storage/logs/diagnose_gisp_json_only_selenium.txt
 */

use GispScraper\core\DateExtractor;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\WebPageFetcher;
use Symfony\Component\DomCrawler\Crawler;

require_once __DIR__ . '/../vendor/autoload.php';

$url = trim((string) ($argv[1] ?? 'https://gisp.gov.ru/nmp/measure/9172745'));
$logDir = '/var/www/storage/logs';
$base = 'diagnose_gisp_json_only_selenium';

$app = (require __DIR__ . '/assemble.php')(true);

/** @var WebPageFetcher $fetcher */
$fetcher = new WebPageFetcher($app['httpClient'], $app['pageLoader'], 30, 1);

$report = [];
$report[] = "URL: {$url}";

$immediate = $fetcher->fetch($url);
if ($immediate === null) {
    $report[] = 'Selenium не вернул HTML';
} else {
    $report[] = 'Непосредственно после fetch: HTML ' . strlen($immediate) . ' байт';
    file_put_contents($logDir . '/' . $base . '_immediate.html', $immediate);
}

sleep(5);

$later = null;
try {
    $later = (string) $app['driverHolder']->getDriver()->getPageSource();
    $report[] = 'Через 5 секунд: HTML ' . strlen($later) . ' байт';
    file_put_contents($logDir . '/' . $base . '_later.html', $later);
} catch (Throwable $e) {
    $report[] = 'Не удалось прочитать HTML через 5 секунд: ' . $e->getMessage();
}

$collector = new FileLinkCollector(new DateExtractor());
$variants = array_values(array_filter([
    $immediate,
    $later,
], static fn (?string $html): bool => $html !== null && $html !== ''));

foreach ($variants as $index => $html) {
    $label = $index === 0 ? 'СРАЗУ' : 'ЧЕРЕЗ 5 СЕКУНД';
    $report[] = '';
    $report[] = "=== {$label} ===";

    $crawler = new Crawler($html);
    $title = $crawler->filter('title')->count() > 0
        ? trim($crawler->filter('title')->text(''))
        : '';
    $report[] = 'Title: ' . $title;

    $anchors = [];
    foreach ($crawler->filter('a') as $node) {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $node->textContent));
        $href = trim((string) $node->getAttribute('href'));
        $titleAttr = trim((string) $node->getAttribute('title'));
        $anchors[] = ['text' => $text, 'href' => $href, 'title' => $titleAttr];
    }
    $report[] = 'Ссылок <a>: ' . count($anchors);

    $interesting = array_values(array_filter($anchors, static function (array $a): bool {
        $haystack = mb_strtolower($a['text'] . ' ' . $a['title'] . ' ' . $a['href'], 'UTF-8');
        return str_contains($haystack, 'скачать')
            || str_contains($haystack, 'услов')
            || str_contains($haystack, 'upload/docs')
            || preg_match('/\.(pdf|docx?|odt|rtf)(\?|$)/i', $a['href']) === 1;
    }));
    $report[] = 'Интересных ссылок: ' . count($interesting);
    foreach (array_slice($interesting, 0, 40) as $a) {
        $report[] = '  TEXT: ' . $a['text'] . ' | HREF: ' . $a['href'] . ' | TITLE: ' . $a['title'];
    }

    $bodyHtml = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $bodyHtml)));
    $report[] = 'Длина текста без script/style: ' . mb_strlen($text, 'UTF-8');
    $report[] = 'Начало текста: ' . mb_substr($text, 0, 1500, 'UTF-8');

    foreach (['Скачать условия', 'Скачать', 'условия'] as $needle) {
        $pos = mb_stripos($text, $needle, 0, 'UTF-8');
        $report[] = "Вхождение '{$needle}': " . ($pos === false ? 'нет' : 'есть, позиция ' . $pos);
        if ($pos !== false) {
            $from = max(0, $pos - 120);
            $report[] = '  ...' . mb_substr($text, $from, 300, 'UTF-8') . '...';
        }
    }

    try {
        $urls = $collector->collect($html, $url, 'Скачать условия', '', '');
        $report[] = 'FileLinkCollector: найдено ' . count($urls);
        foreach ($urls as $foundUrl) {
            $report[] = '  ' . $foundUrl;
        }
    } catch (Throwable $e) {
        $report[] = 'FileLinkCollector: ' . get_class($e) . ': ' . $e->getMessage();
    }
}

$output = implode(PHP_EOL, $report) . PHP_EOL;
echo $output;
file_put_contents($logDir . '/' . $base . '.txt', $output);
echo "Сохранено: {$logDir}/{$base}.txt" . PHP_EOL;
