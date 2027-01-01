#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/app.php
/**
 * @file
 * Точка входа для запуска скраппера (CLI).
 *
 * Общая сборка приложения (конфиг, PDO, Guzzle-клиент с cookie jar,
 * оба драйвера Selenium, Dependencies, фабрики, диспетчер парсеров,
 * ScenarioMatcher, RelevanceChecker, MeasureSaver) выполняется в
 * bin/assemble.php. Здесь собирается только то, что относится
 * к полному циклу: парсеры карточки ГИСП, HtmlFetcher, скачивание,
 * MeasureProcessor и Scraper.
 *
 * HtmlFetcher получает DriverFactory и PageLoader (внедрённый
 * PageLoader с общим DriverHolder). Внутри fetchViaSelenium() он
 * создаёт лишний драйвер — это известный баг, отдельная задача
 * после 2.15.7 (см. 07_ТУДУ, 7.4).
 */

use GispScraper\scrapers\gisp\services\MeasureFetcher;
use GispScraper\scrapers\gisp\services\DateExtractorService;
use GispScraper\scrapers\gisp\services\MeasureProcessor;
use GispScraper\scrapers\gisp\helpers\HtmlFetcher;
use GispScraper\scrapers\gisp\orchestrators\DownloaderOrchestrator;
use GispScraper\scrapers\gisp\downloaders\FileNamer;
use GispScraper\scrapers\gisp\parsers\MeasureListParser;
use GispScraper\scrapers\gisp\parsers\MeasureDetailParser;
use GispScraper\scrapers\gisp\parsers\TabParser;
use GispScraper\scrapers\gisp\parsers\NpaParser;
use GispScraper\scrapers\gisp\orchestrators\Scraper;
use GispScraper\relevance\repositories\LlmReadinessRepository;

// ============================================
// ОБЩАЯ СБОРКА ПРИЛОЖЕНИЯ
// ============================================

// true — Guzzle-клиент с CookieJar (cookie challenge на gisp.gov.ru).
$app = (require __DIR__ . '/assemble.php')(true);

$config = $app['config'];
$db = $app['db'];
$httpClient = $app['httpClient'];
$driverFactory = $app['driverFactory'];
$driverHolder = $app['driverHolder'];
$pageLoader = $app['pageLoader'];
$dependencies = $app['dependencies'];
$documentRepository = $app['documentRepository'];
$measureSaver = $app['measureSaver'];
$scenarioMatcher = $app['scenarioMatcher'];
$relevanceChecker = $app['relevanceChecker'];
$urlNormalizer = $app['urlNormalizer'];

// ============================================
// ПАРСЕРЫ КАРТОЧКИ ГИСП
// ============================================

$listParser = new MeasureListParser();
$detailParser = new MeasureDetailParser($driverHolder);
$tabParser = new TabParser($driverHolder);
$npaParser = new NpaParser($driverHolder, $config['base_url'], $config['selenium']['wait_timeout']);

// HtmlFetcher пока получает DriverFactory и PageLoader (с общим
// DriverHolder). Внутри fetchViaSelenium() создаёт лишний драйвер —
// известный баг, отдельная задача после 2.15.7 (см. 07_ТУДУ, 7.4).
$htmlFetcher = new HtmlFetcher(
    $config['http'],
    $driverFactory,
    $pageLoader
);

// ============================================
// СКАЧИВАНИЕ ДОКУМЕНТОВ
// ============================================

// FileDownloader — единая точка скачивания (GET с sink, реальный
// Content-Type из ответа). DocumentValidator — утилита без состояния
// и зависимостей: определение расширения по Content-Type и magic
// bytes. Guzzle-клиент в него больше не передаётся: HEAD-проверка
// удалена, на gisp.gov.ru HEAD отдавал ложный text/html и блокировал
// реальный документ.
$fileDownloader = $dependencies->fileDownloader;
$validator = $dependencies->documentValidator;
$namer = new FileNamer($dependencies->fileNameSanitizer);

// Оркестратор скачивания.
// Вместо Guzzle Client передаётся FileDownloader — единая точка
// скачивания в проекте. Оркестратор не знает про Guzzle.
$downloader = new DownloaderOrchestrator(
    $fileDownloader,
    $validator,
    $namer,
    $documentRepository,
    $config
);

// ============================================
// СЕРВИСЫ
// ============================================

$measureFetcher = new MeasureFetcher($htmlFetcher, $config);
$dateExtractorService = new DateExtractorService($db, null, null, $documentRepository);

// ============================================
// ОБРАБОТКА МЕРЫ И ЗАПУСК
// ============================================

// MeasureProcessor.
// DocumentRepository передаётся для чтения file_path и extracted_date
// из таблицы documents перед проверкой актуальности: relevance-модуль
// не должен скачивать файл из ГИСП повторно.
$measureProcessor = new MeasureProcessor(
    $detailParser,
    $tabParser,
    $npaParser,
    $measureSaver,
    $downloader,
    $dateExtractorService,
    $relevanceChecker,
    $scenarioMatcher,
    $driverHolder,
    $config,
    $urlNormalizer,
    $documentRepository,
    new LlmReadinessRepository($db)
);

// Scraper – оркестратор
$scraper = new Scraper(
    $config,
    $db,
    $httpClient,
    $driverHolder,
    $measureFetcher,
    $measureProcessor,
    $listParser,
    $detailParser,
    $tabParser,
    $npaParser,
    $scenarioMatcher
);

$scraper->run();
