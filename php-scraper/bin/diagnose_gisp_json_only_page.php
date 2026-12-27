#!/usr/bin/env php
<?php
/**
 * @file
 * Диагностика JSON-only страницы ГИСП: что возвращает Guzzle,
 * какие на странице ссылки и что видит FileLinkCollector.
 *
 * Запуск:
 *   docker compose exec php-scraper php bin/diagnose_gisp_json_only_page.php
 *
 * Результаты:
 *   storage/logs/diagnose_gisp_json_only.html
 *   storage/logs/diagnose_gisp_json_only.txt
 */

use GispScraper\core\DateExtractor;
use GispScraper\relevance\services\FileLinkCollector;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Symfony\Component\DomCrawler\Crawler;

require_once __DIR__ . '/../vendor/autoload.php';

$url = trim((string) ($argv[1] ?? 'https://gisp.gov.ru/nmp/measure/9172745'));
$logDir = '/var/www/storage/logs';
$base = 'diagnose_gisp_json_only';

$report = [];
$report[] = "URL: {$url}";

$client = new Client([
    'timeout' => 30,
    'headers' => [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    ],
    'cookies' => new CookieJar(),
]);

try {
    $response = $client->get($url, ['http_errors' => false]);
    $status = $response->getStatusCode();
    $html = (string) $response->getBody();
    $report[] = "HTTP-статус: {$status}";
    $report[] = 'Длина HTML: ' . strlen($html);
} catch (Throwable $e) {
    $report[] = 'Ошибка Guzzle: ' . get_class($e) . ': ' . $e->getMessage();
    $output = implode(PHP_EOL, $report) . PHP_EOL;
    echo $output;
    @file_put_contents($logDir . '/' . $base . '.txt', $output);
    exit(1);
}

@file_put_contents($logDir . '/' . $base . '.html', $html);

$crawler = new Crawler($html);
$title = $crawler->filter('title')->count() > 0
    ? trim($crawler->filter('title')->text(''))
    : '';
$report[] = 'Title: ' . $title;

$anchors = [];
$anchorLines = [];
foreach ($crawler->filter('a') as $node) {
    $text = trim(preg_replace('/\s+/u', ' ', (string) $node->textContent));
    $href = trim((string) $node->getAttribute('href'));
    $titleAttr = trim((string) $node->getAttribute('title'));
    $anchors[] = ['text' => $text, 'href' => $href, 'title' => $titleAttr];
    $anchorLines[] = "TEXT: {$text}\nHREF: {$href}\nTITLE: {$titleAttr}\n";
}
$report[] = 'Всего ссылок <a>: ' . count($anchors);
@file_put_contents($logDir . '/' . $base . '_anchors.txt', implode("\n", $anchorLines));

$interesting = array_values(array_filter($anchors, static function (array $a): bool {
    $haystack = mb_strtolower($a['text'] . ' ' . $a['title'] . ' ' . $a['href'], 'UTF-8');
    return str_contains($haystack, 'скачать')
        || str_contains($haystack, 'услов')
        || str_contains($haystack, 'upload/docs')
        || preg_match('/\.(pdf|docx?|odt|rtf)(\?|$)/i', $a['href']) === 1;
}));
$report[] = 'Интересных ссылок (скачать/услов/файл): ' . count($interesting);
foreach ($interesting as $a) {
    $report[] = '  TEXT: ' . $a['text'] . ' | HREF: ' . $a['href'] . ' | TITLE: ' . $a['title'];
}

$bodyHtml = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
$text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $bodyHtml)));
$report[] = 'Длина текста без script/style: ' . mb_strlen($text, 'UTF-8');
$report[] = 'Начало текста: ' . mb_substr($text, 0, 2000, 'UTF-8');

foreach (['Скачать', 'условия', 'Условия'] as $needle) {
    $report[] = "Вхождения '{$needle}' в тексте:";
    $offset = 0;
    $count = 0;
    while (($pos = mb_stripos($text, $needle, $offset, 'UTF-8')) !== false && $count < 20) {
        $from = max(0, $pos - 100);
        $report[] = '  ...' . mb_substr($text, $from, 260, 'UTF-8') . '...';
        $offset = $pos + mb_strlen($needle, 'UTF-8');
        $count++;
    }
    if ($count === 0) {
        $report[] = '  (нет)';
    }
}

$report[] = '';
$report[] = 'Проверка FileLinkCollector с target_words = "Скачать условия":';
try {
    $urls = (new FileLinkCollector(new DateExtractor()))->collect($html, $url, 'Скачать условия', '', '');
    $report[] = '  найдено: ' . count($urls);
    foreach ($urls as $foundUrl) {
        $report[] = '  ' . $foundUrl;
    }
} catch (Throwable $e) {
    $report[] = '  ' . get_class($e) . ': ' . $e->getMessage();
}

$output = implode(PHP_EOL, $report) . PHP_EOL;
echo $output;
if (@file_put_contents($logDir . '/' . $base . '.txt', $output) === false) {
    fwrite(STDERR, "Не удалось записать {$logDir}/{$base}.txt\n");
    exit(1);
}
echo "Сохранено: {$logDir}/{$base}.txt" . PHP_EOL;
echo "HTML: {$logDir}/{$base}.html" . PHP_EOL;
