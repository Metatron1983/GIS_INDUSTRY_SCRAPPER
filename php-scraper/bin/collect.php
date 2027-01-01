#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/collect.php
/**
 * @file
 * Точка входа: только сбор данных — карточки, документы, тексты, даты.
 *
 * Отличие от bin/app.php: после сбора не запускается проверка
 * актуальности (relevance) и, следовательно, LLM. MeasureProcessor
 * получает runRelevance=false, поэтому не создаёт записи в
 * document_relevance, measure_texts и measure_llm_readiness.
 *
 * Сбор документов по-прежнему сверяется с measure_scenarios.json
 * (CardScenarioMatcher/DownloadableLinksFilter) — без этого нельзя
 * решить, какие ссылки скачивать. Проверка актуальности запускается
 * отдельно командой bin/document_relevance_checker.php, LLM — отдельно
 * командой bin/llm_compare.php.
 *
 * Сборка общая — bin/assemble.php (конфиг, PDO, Guzzle, Selenium,
 * фабрики, ScenarioMatcher, RelevanceChecker).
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

$htmlFetcher = new HtmlFetcher(
    $config['http'],
    $driverFactory,
    $pageLoader
);

// ============================================
// СКАЧИВАНИЕ ДОКУМЕНТОВ
// ============================================

$fileDownloader = $dependencies->fileDownloader;
$validator = $dependencies->documentValidator;
$namer = new FileNamer($dependencies->fileNameSanitizer);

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
// ОБРАБОТКА МЕРЫ И ЗАПУСК (БЕЗ RELEVANCE)
// ============================================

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
    null,
    false
);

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
