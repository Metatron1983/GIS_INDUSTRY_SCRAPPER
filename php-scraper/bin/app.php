#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/app.php
/**
 * @file
 * Точка входа для запуска скраппера (CLI).
 * Создаёт все зависимости, инстанцирует Scraper и запускает его.
 *
 * Драйверы Selenium создаются здесь один раз и оборачиваются в
 * DriverHolder. Все потребители (парсеры, PageLoader, HumanEmulator,
 * ParserFactory, MeasureProcessor, Scraper) получают DriverHolder.
 * При смерти сессии Scraper вызывает DriverHolder::recreate() —
 * драйвер пересоздаётся через ту же DriverFactory, прогон
 * продолжается.
 *
 * HtmlFetcher пока получает DriverFactory и PageLoader (внедрённый
 * PageLoader с общим DriverHolder). Внутри fetchViaSelenium() он
 * создаёт лишний драйвер — это известный баг, отдельная задача
 * после 2.15.7 (см. 07_ТУДУ, 7.4).
 */

use GispScraper\helpers\Logger;
use GispScraper\helpers\FileNameSanitizer;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GispScraper\scrapers\gisp\services\MeasureFetcher;
use GispScraper\scrapers\gisp\repositories\MeasureSaver;
use GispScraper\scrapers\gisp\services\DateExtractorService;
use GispScraper\scrapers\gisp\services\MeasureProcessor;
use GispScraper\scrapers\gisp\helpers\HtmlFetcher;
use GispScraper\scrapers\gisp\orchestrators\DownloaderOrchestrator;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\scrapers\gisp\downloaders\FileNamer;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\gisp\parsers\MeasureListParser;
use GispScraper\scrapers\gisp\parsers\MeasureDetailParser;
use GispScraper\scrapers\gisp\parsers\TabParser;
use GispScraper\scrapers\gisp\parsers\NpaParser;
use GispScraper\scrapers\gisp\orchestrators\Scraper;
use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\relevance\ParserFactory;
use GispScraper\relevance\RelevanceChecker;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\helpers\selenium\DriverFactory;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\helpers\selenium\HumanEmulator;
use GispScraper\scrapers\legalreference\services\LegalSystemDetector;
use GispScraper\relevance\RegionalParserRegistry;

require_once __DIR__ . '/../vendor/autoload.php';

// Загрузка конфигурации
$config = require __DIR__ . '/../config/config.php';

// ============================================
// СОЗДАНИЕ ЗАВИСИМОСТЕЙ
// ============================================

// База данных
$db = new \PDO(
    "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
    $config['db']['user'],
    $config['db']['pass']
);
$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

// HTTP-клиент с cookie jar — проходим cookie challenge на gisp.gov.ru
$client = new Client([
    'timeout' => 30,
    'cookies' => new CookieJar(),
    'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'],
]);

// Selenium драйвер через фабрику
$driverFactory = new DriverFactory(
    $config['selenium'],
    $config['human_behavior']
);
$driver = $driverFactory->create();
if (!$driver) {
    Logger::log("Не удалось создать Selenium драйвер. Завершение.");
    exit(1);
}

// Оборачиваем основной драйвер в DriverHolder. Единственный
// владелец — Scraper: при смерти сессии он вызывает recreate().
// Все потребители получают DriverHolder и берут актуальный
// драйвер через getDriver() при каждой операции.
$driverHolder = new DriverHolder($driver, $driverFactory);

// Парсеры
$listParser = new MeasureListParser();
$detailParser = new MeasureDetailParser($driverHolder);
$tabParser = new TabParser($driverHolder);
$npaParser = new NpaParser($driverHolder, $config['base_url'], $config['selenium']['wait_timeout']);

// Эмулятор человеческого поведения (создаётся, если включён в конфиге)
$humanEmulator = null;
if (!empty($config['human_behavior']['emulate'])) {
    $humanEmulator = new HumanEmulator(
        $driverHolder,
        (bool)($config['human_behavior']['emulate_mouse'] ?? false)
    );
}

// Создаём PageLoader с явной передачей настроек из конфига
$pageLoader = new PageLoader(
    $driverHolder,
    (int)$config['selenium']['wait_timeout'],   // таймаут ожидания элементов
    (int)$config['selenium']['retries'],         // количество повторных попыток
    $humanEmulator                                // эмулятор (или null)
);

// Второй драйвер — только для Гаранта. Стратегия загрузки «eager»,
// ротация отключена. Причина: на base.garant.ru висит реклама
// (moe.video, adfox, yandex), при normal браузер ждёт её загрузки
// и падает по таймауту. eager возвращает управление после построения
// DOM, чего достаточно для парсинга.
$seleniumConfigGarant = $config['selenium'];
$seleniumConfigGarant['page_load_strategy'] = 'eager';
$seleniumConfigGarant['page_load_strategy_rotation'] = false;
$seleniumConfigGarant['page_load_strategy_list'] = null;

$driverFactoryGarant = new DriverFactory(
    $seleniumConfigGarant,
    $config['human_behavior']
);
$driverGarant = $driverFactoryGarant->create();
if (!$driverGarant) {
    Logger::log("Не удалось создать второй Selenium драйвер для Гаранта. Завершение.");
    exit(1);
}

// Отдельный DriverHolder для Гаранта — со своей DriverFactory.
// recreate() для Гаранта пересоздаст драйвер с теми же настройками
// (eager, без ротации).
$driverHolderGarant = new DriverHolder($driverGarant, $driverFactoryGarant);

$pageLoaderGarant = new PageLoader(
    $driverHolderGarant,
    (int)$config['selenium']['wait_timeout'],
    (int)$config['selenium']['retries'],
    null
);

// HtmlFetcher пока получает DriverFactory и PageLoader (с общим
// DriverHolder). Внутри fetchViaSelenium() создаёт лишний драйвер —
// известный баг, отдельная задача после 2.15.7 (см. 07_ТУДУ, 7.4).
$htmlFetcher = new HtmlFetcher(
    $config['http'],
    $driverFactory,
    $pageLoader
);

// Компоненты для скачивания.
// FileDownloader — единая точка скачивания (GET с sink, реальный
// Content-Type из ответа). DocumentValidator — утилита без состояния
// и зависимостей: определение расширения по Content-Type и magic
// bytes. Guzzle-клиент в него больше не передаётся: HEAD-проверка
// удалена, на gisp.gov.ru HEAD отдавал ложный text/html и блокировал
// реальный документ.
$validator = new DocumentValidator();
$fileDownloader = new FileDownloader($client, (int)$config['http']['timeout']);
$fileNameSanitizer = new FileNameSanitizer();
$namer = new FileNamer($fileNameSanitizer);
$docRepository = new DocumentRepository($db);

// Оркестратор скачивания.
// Вместо Guzzle Client передаётся FileDownloader — единая точка
// скачивания в проекте. Оркестратор не знает про Guzzle.
$downloader = new DownloaderOrchestrator(
    $fileDownloader,
    $validator,
    $namer,
    $docRepository,
    $config
);

// Сервисы
$measureFetcher = new MeasureFetcher($htmlFetcher, $config);
$saver = new MeasureSaver($db);
$dateExtractorService = new DateExtractorService($db, null, null, $docRepository);

// ============================================
// МОДУЛЬ ПРОВЕРКИ АКТУАЛЬНОСТИ (RELEVANCE)
// ============================================

// Права доступа к папкам: поддержка восьмеричной нотации (0755) и десятичной (493)
$folderPermissions = (str_starts_with((string) $config['folder_permissions'], '0'))
    ? octdec((string) $config['folder_permissions'])
    : (int) $config['folder_permissions'];

// Общие зависимости парсеров relevance
$fileTextReader = new FileTextReader();
$dateExtractor = new DateExtractor();

// Матчер сценариев — читает measure_scenarios.json
$scenarioMatcher = new ScenarioMatcher($config['relevance']['scenarios_path']);

// Определитель правовой системы по домену URL — нужен фабрике для
// сценария legal_act_online_update (Консультант / Гарант / Кодекс / pravo).
$legalSystemDetector = new LegalSystemDetector();

// Реестр региональных парсеров. Пока конфиг пустой — реестр
// загружается, но парсеров не содержит. Заполняется по мере
// реализации сценариев other_act_* на внешних сайтах (этап 2).
$regionalParserRegistry = new RegionalParserRegistry(
    __DIR__ . '/../config/regional_parsers.php'
);

// Фабрика парсеров — собирает цепочки зависимостей для каждого сценария.
// Для Гаранта передаётся отдельный DriverHolder с eager-стратегией,
// чтобы не ждать висящую рекламу на base.garant.ru.
// Также передаётся реестр региональных парсеров (пока пустой, конфиг
// regional_parsers.php). Заполняется по мере реализации сценариев
// other_act_* на внешних сайтах.
//
// FileDownloader, DocumentRepository, documentsPath нужны для
// RemoteFilesDateProvider (сценарий legal_act_offline_update_Link) —
// он скачивает файлы с внешнего сайта и регистрирует их в documents.
// Класс раздут, рефакторинг — после всех 12 сценариев (07_ТУДУ 7.4).
//
// Правовые системы получают отдельные конфиги:
//   $config['relevance']['consultant'] — КонсультантПлюс;
//   $config['relevance']['garant']     — Гарант;
//   $config['relevance']['kodeks']     — Кодекс;
//   $config['relevance']['pravo']      — pravo.gov.ru.
// Переиспользование конфига одной системы для другой запрещено.
$parserFactory = new ParserFactory(
    $client,
    $fileTextReader,
    $dateExtractor,
    $validator,
    $fileNameSanitizer,
    $config['relevance']['temp_path'],
    $folderPermissions,
    $driverHolder,
    $pageLoader,
    $config['relevance']['consultant'],
    $config['relevance']['garant'],
    $config['relevance']['kodeks'],
    $config['relevance']['pravo'],
    $legalSystemDetector,
    $driverHolderGarant,
    $pageLoaderGarant,
    $regionalParserRegistry,
    $fileDownloader,
    $docRepository,
    $config['documents_path'],
    new OtherSitesDocumentsRepository($db)
);

// Репозитории для записи результатов проверки
$relevanceRepository = new DocumentRelevanceRepository($db);
$textRepository = new MeasureTextRepository($db);

// Оркестратор проверки актуальности
$relevanceChecker = new RelevanceChecker(
    $scenarioMatcher,
    $parserFactory,
    $relevanceRepository,
    $textRepository,
    new \GispScraper\helpers\UrlNormalizer()
);

// MeasureProcessor с новыми парсерами.
// DocumentRepository передаётся для чтения file_path и extracted_date
// из таблицы documents перед проверкой актуальности: relevance-модуль
// не должен скачивать файл из ГИСП повторно.
$measureProcessor = new MeasureProcessor(
    $detailParser,
    $tabParser,
    $npaParser,
    $saver,
    $downloader,
    $dateExtractorService,
    $relevanceChecker,
    $scenarioMatcher,
    $driverHolder,
    $config,
    new \GispScraper\helpers\UrlNormalizer(),
    $docRepository
);

// Scraper – оркестратор
$scraper = new Scraper(
    $config,
    $db,
    $client,
    $driverHolder,
    $measureFetcher,
    $measureProcessor,
    $listParser,
    $detailParser,
    $tabParser,
    $npaParser
);

// ============================================
// ЗАПУСК
// ============================================

$scraper->run();