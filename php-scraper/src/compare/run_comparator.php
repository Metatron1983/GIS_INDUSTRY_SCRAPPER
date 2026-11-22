<?php
// docker exec -it gisp_php php //var/www/html/src/compare/run_comparator.php // запуск сомпаратора

require_once __DIR__ . '/../../vendor/autoload.php';
$config = require __DIR__ . '/../../config/config.php';

$db = new PDO(
    "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
    $config['db']['user'],
    $config['db']['pass']
);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$llmComparator = new \GispScraper\compare\LLMComparator();
$comparator = new \GispScraper\compare\Comparator($config, $db, $llmComparator);
$comparator->run();