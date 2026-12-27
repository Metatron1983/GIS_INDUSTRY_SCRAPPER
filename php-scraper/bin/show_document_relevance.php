#!/usr/bin/env php
<?php
/**
 * @file
 * Диагностический вывод document_relevance и measure_errors по мере.
 *
 * Запуск:
 *   docker compose exec php-scraper php bin/show_document_relevance.php 10902776
 *
 * Результат дублируется в storage/logs/relevance_<measure_id>.txt.
 */

use GispScraper\infrastructure\Config;

require_once __DIR__ . '/../vendor/autoload.php';

$measureId = trim((string) ($argv[1] ?? '10902776'));
if ($measureId === '') {
    fwrite(STDERR, "Укажите measure_id\n");
    exit(1);
}

$config = new Config(require __DIR__ . '/../config/config.php');

$db = new PDO(
    "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
    $config['db']['user'],
    $config['db']['pass']
);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$lines = [];
$lines[] = "measure_id: {$measureId}";

$lines[] = '';
$lines[] = '=== document_relevance ===';
$stmt = $db->prepare('SELECT * FROM document_relevance WHERE measure_id = ? ORDER BY document_name');
$stmt->execute([$measureId]);
$rows = $stmt->fetchAll();
$lines[] = 'rows: ' . count($rows);
foreach ($rows as $row) {
    $lines[] = '---';
    foreach ($row as $key => $value) {
        $lines[] = $key . ': ' . ($value === null ? 'NULL' : (string) $value);
    }
}

$lines[] = '';
$lines[] = '=== measure_errors ===';
try {
    $stmt = $db->prepare('SELECT * FROM measure_errors WHERE measure_id = ? ORDER BY id');
    $stmt->execute([$measureId]);
    $rows = $stmt->fetchAll();
    $lines[] = 'rows: ' . count($rows);
    foreach ($rows as $row) {
        $lines[] = '---';
        foreach ($row as $key => $value) {
            $lines[] = $key . ': ' . ($value === null ? 'NULL' : (string) $value);
        }
    }
} catch (Throwable $e) {
    $lines[] = 'ошибка чтения measure_errors: ' . $e->getMessage();
}

$output = implode(PHP_EOL, $lines) . PHP_EOL;
echo $output;

$logDir = rtrim((string) $config['storage_path'], '/') . '/logs';
if (is_dir($logDir)) {
    $reportPath = $logDir . '/relevance_' . preg_replace('/[^0-9A-Za-z_-]/', '_', $measureId) . '.txt';
    if (file_put_contents($reportPath, $output) === false) {
        fwrite(STDERR, "Не удалось записать {$reportPath}\n");
        exit(1);
    }
    echo "Сохранено: {$reportPath}" . PHP_EOL;
}
