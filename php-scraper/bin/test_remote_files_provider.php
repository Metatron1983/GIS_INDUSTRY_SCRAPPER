#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/test_remote_files_provider.php
/**
 * @file
 * ВРЕМЕННЫЙ CLI-скрипт для изолированной проверки
 * RemoteFilesDateProvider (подмодель B) на реальной странице
 * publication.pravo.gov.ru.
 *
 * Не участвует в рабочем пайплайне. Не вызывается из bin/app.php
 * или bin/document_relevance_checker.php. Создан только для того,
 * чтобы убедиться, что B:
 *   - загружает страницу (Guzzle → Selenium fallback);
 *   - собирает ссылки на файлы;
 *   - скачивает;
 *   - извлекает даты;
 *   - выбирает файл с максимальной датой;
 *   - перемещает в storage/documents/12446725/;
 *   - записывает в таблицу documents.
 *
 * После проверки файл удалить.
 */

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileNameSanitizer;
use GispScraper\helpers\selenium\DriverFactory;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\RemoteFilesDateProvider;
use GispScraper\relevance\services\WebPageFetcher;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\legalreference\downloaders\FileNamer;
use GuzzleHttp\Client;

require_once __DIR__ . '/../vendor/autoload.php';

mb_internal_encoding('UTF-8');

$config = require __DIR__ . '/../config/config.php';

// PDO
$db = new \PDO(
    "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
    $config['db']['user'],
    $config['db']['pass']
);
$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

// Guzzle
$client = new Client([
    'timeout' => 30,
    'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'],
]);

// Selenium: драйвер, держатель, загрузчик
$driverFactory = new DriverFactory($config['selenium'], $config['human_behavior']);
$driver = $driverFactory->create();
if (!$driver) {
    echo "Не удалось создать Selenium драйвер.\n";
    exit(1);
}
$driverHolder = new DriverHolder($driver, $driverFactory);
$pageLoader = new PageLoader(
    $driverHolder,
    (int)$config['selenium']['wait_timeout'],
    (int)$config['selenium']['retries'],
    null
);

// Сборка B
$webPageFetcher = new WebPageFetcher($client, $pageLoader, (int)$config['http']['timeout']);
$fileLinkCollector = new FileLinkCollector();
$fileDownloader = new FileDownloader($client, (int)$config['http']['timeout']);
$fileDateResolver = new FileDateResolver(new FileTextReader(), new DateExtractor());
$fileNameSanitizer = new FileNameSanitizer();
$fileNamer = new FileNamer($fileNameSanitizer);
$documentRepository = new DocumentRepository($db);
$documentValidator = new DocumentValidator();

$folderPermissions = str_starts_with((string)$config['folder_permissions'], '0')
    ? octdec((string)$config['folder_permissions'])
    : (int)$config['folder_permissions'];

$provider = new RemoteFilesDateProvider(
    $webPageFetcher,
    $fileLinkCollector,
    $fileDownloader,
    $fileDateResolver,
    $fileNamer,
    $documentRepository,
    $documentValidator,
    (string)$config['documents_path'],
    (string)$config['relevance']['temp_path'],
    $folderPermissions
);

// Тестовые данные — документ publication.pravo.gov.ru из меры 12446725
$measureId = '12446725';
$documentConfig = [
    'GISP_url' => 'http://publication.pravo.gov.ru/Document/View/7400201602110002',
    'scenario' => 'legal_act_offline_update_Link',
    'params' => [
        'target_url' => 'http://publication.pravo.gov.ru/Document/View/7400201602110002?pageSize=100&index=1',
        'document_url' => 'https://docs.cntd.ru/document/432886234',
        'target_words' => 'Загрузить документ',
    ],
];
$cardDocument = [
    'document_name' => 'Распоряжение Правительства Челябинской области от 11.02.2016 № 65-рп',
    'full_title' => 'Распоряжение Правительства Челябинской области от 11.02.2016 № 65-рп «О создании автономной некоммерческой организации...»',
    'file_path' => null,
    'extracted_date' => null,
];

echo "=== Тест RemoteFilesDateProvider ===\n";
echo "Мера: {$measureId}\n";
echo "GISP_url: {$documentConfig['GISP_url']}\n";
echo "target_url: {$documentConfig['params']['target_url']}\n";
echo "target_words: {$documentConfig['params']['target_words']}\n\n";

$t0 = microtime(true);
$result = $provider->resolve($measureId, $documentConfig, $cardDocument);
$elapsed = round(microtime(true) - $t0, 2);

echo "Результат (за {$elapsed} сек):\n";
echo "  date: " . ($result->date ?? 'null') . "\n";
echo "  filePath: " . ($result->filePath ?? 'null') . "\n";
echo "  savedFilename: " . ($result->savedFilename ?? 'null') . "\n";
echo "  sourceUrl: " . ($result->sourceUrl ?? 'null') . "\n";
echo "  errorComment: " . ($result->errorComment ?? 'null') . "\n";

if ($result->filePath !== null && is_file($result->filePath)) {
    echo "  файл существует: да, размер " . filesize($result->filePath) . " байт\n";
} else {
    echo "  файл существует: НЕТ\n";
}

echo "\n--- Проверка записи в documents ---\n";
$stmt = $db->prepare("
    SELECT gisp_url, document_name, file_path, saved_filename, extracted_date, document_type
    FROM documents
    WHERE measure_id = ? AND gisp_url = ?
");
$stmt->execute([$measureId, $documentConfig['GISP_url']]);
$row = $stmt->fetch(\PDO::FETCH_ASSOC);

if ($row === false) {
    echo "Запись в documents НЕ найдена\n";
} else {
    foreach ($row as $key => $value) {
        echo "  {$key}: " . ($value ?? 'null') . "\n";
    }
}

$driverHolder->quit();