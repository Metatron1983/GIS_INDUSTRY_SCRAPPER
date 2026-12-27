<?php

/**
 * @file
 * Сборка приложения: конфиг → зависимости → фабрики → диспетчер.
 *
 * Скрипт читает конфиг, создаёт PDO, Guzzle-клиент (cookie jar —
 * по флагу), оба драйвера Selenium (основной и гарантовский с eager),
 * держатель зависимостей Dependencies, фабрики FilesProviderFactory и
 * LegalSystemProviderFactory, диспетчер ParserFactory, а также общие
 * для обеих точек входа объекты: ScenarioMatcher, RelevanceChecker,
 * MeasureSaver, репозитории, UrlNormalizer.
 *
 * Им пользуются bin/app.php (полный цикл) и
 * bin/document_relevance_checker.php (только проверка актуальности) —
 * дублирование сборки убрано. Всё, что относится только к полному
 * циклу (HtmlFetcher, DownloaderOrchestrator, MeasureProcessor,
 * Scraper), bin/app.php собирает из этих объектов.
 *
 * Файл возвращает замыкание, которое принимает один флаг —
 * нужен ли CookieJar в Guzzle-клиенте. bin/app.php передаёт true
 * (cookie challenge на gisp.gov.ru — поведение как раньше),
 * bin/document_relevance_checker.php — false (клиент без cookie,
 * как было до рефакторинга). Всё остальное — PDO, репозитории,
 * конфиг и ParserFactory — собирается одинаково для обеих точек
 * входа.
 *
 * Замыкание возвращает массив готовых объектов (ключи описаны в
 * конце файла). Драйверы создаются один раз; если Selenium недоступен,
 * скрипт завершает работу с кодом 1 — как раньше делали обе точки входа.
 */

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileNameSanitizer;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverFactory;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\HumanEmulator;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\helpers\UrlNormalizer;
use GispScraper\infrastructure\Config;
use GispScraper\infrastructure\Dependencies;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\infrastructure\LegalSystemProviderFactory;
use GispScraper\relevance\scenarios\frp_offline_update_gisp\FrpOfflineUpdateGispFactory;
use GispScraper\relevance\scenarios\frp_online_update\FrpOnlineUpdateFactory;
use GispScraper\relevance\scenarios\legal_act_offline_update_gisp\LegalActOfflineUpdateGispFactory;
use GispScraper\relevance\scenarios\legal_act_offline_update_link\LegalActOfflineUpdateLinkFactory;
use GispScraper\relevance\scenarios\legal_act_offline_update_link_doc\LegalActOfflineUpdateLinkDocFactory;
use GispScraper\relevance\scenarios\legal_act_online_update\LegalActOnlineUpdateFactory;
use GispScraper\relevance\scenarios\other_act_offline_update_gisp\OtherActOfflineUpdateGispFactory;
use GispScraper\relevance\scenarios\other_act_offline_update_link_doc\OtherActOfflineUpdateLinkDocFactory;
use GispScraper\relevance\ParserFactory;
use GispScraper\relevance\RegionalParserRegistry;
use GispScraper\relevance\RelevanceChecker;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\gisp\repositories\MeasureSaver;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

require_once __DIR__ . '/../vendor/autoload.php';

return (static function (bool $withCookieJar): array {
    // ============================================
    // КОНФИГ
    // ============================================

    $config = new Config(require __DIR__ . '/../config/config.php');

    // ============================================
    // БАЗА ДАННЫХ
    // ============================================

    $db = new \PDO(
        "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
        $config['db']['user'],
        $config['db']['pass']
    );
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    // ============================================
    // HTTP-КЛИЕНТ
    // ============================================

    // Cookie jar — только для bin/app.php: проходим cookie challenge
    // на gisp.gov.ru. Checker, как и раньше, работает без cookie.
    $clientOptions = [
        'timeout' => 30,
        'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'],
    ];
    if ($withCookieJar) {
        $clientOptions['cookies'] = new CookieJar();
    }

    $httpClient = new Client($clientOptions);

    // ============================================
    // ПРАВА НА ПАПКИ
    // ============================================

    // Поддержка восьмеричной нотации (0755) и десятичной (493).
    $folderPermissions = (str_starts_with((string) $config['folder_permissions'], '0'))
        ? octdec((string) $config['folder_permissions'])
        : (int) $config['folder_permissions'];

    // ============================================
    // ФАЙЛЫ, ТЕКСТ, ДАТЫ
    // ============================================

    $fileTextReader = new FileTextReader();
    $dateExtractor = new DateExtractor();
    $fileNameSanitizer = new FileNameSanitizer();
    $documentValidator = new DocumentValidator();
    $fileDownloader = new FileDownloader($httpClient, (int) $config['http']['timeout']);

    // ============================================
    // РЕПОЗИТОРИИ
    // ============================================

    $documentRepository = new DocumentRepository($db);
    $otherSitesDocumentsRepository = new OtherSitesDocumentsRepository($db);

    // ============================================
    // SELENIUM: ОСНОВНОЙ ДРАЙВЕР
    // ============================================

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

    // Эмулятор человеческого поведения (создаётся, если включён в конфиге)
    $humanEmulator = null;
    if (!empty($config['human_behavior']['emulate'])) {
        $humanEmulator = new HumanEmulator(
            $driverHolder,
            (bool) ($config['human_behavior']['emulate_mouse'] ?? false)
        );
    }

    $pageLoader = new PageLoader(
        $driverHolder,
        (int) $config['selenium']['wait_timeout'],
        (int) $config['selenium']['retries'],
        $humanEmulator
    );

    // ============================================
    // SELENIUM: ДРАЙВЕР ДЛЯ ГАРАНТА
    // ============================================

    // Второй драйвер — только для Гаранта. Стратегия загрузки «eager»,
    // ротация отключена. Причина: на base.garant.ru висит реклама
    // (moe.video, adfox, yandex), при normal браузер ждёт её загрузки
    // и падает по таймауту. eager возвращает управление после
    // построения DOM, чего достаточно для парсинга.
    $seleniumConfigGarant = $config['selenium'];
    // DDoS-Guard пропускает только реальный Chrome в headful-режиме.
    $seleniumConfigGarant['browser'] = 'chrome';
    $seleniumConfigGarant['browser_rotation'] = false;
    $seleniumConfigGarant['browser_list'] = null;
    $seleniumConfigGarant['headless'] = false;
    $seleniumConfigGarant['language'] = 'ru-RU';
    $seleniumConfigGarant['language_rotation'] = false;
    $seleniumConfigGarant['language_list'] = null;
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
        (int) $config['selenium']['wait_timeout'],
        (int) $config['selenium']['retries'],
        null
    );

    // ============================================
    // ДЕРЖАТЕЛЬ ЗАВИСИМОСТЕЙ И ФАБРИКИ
    // ============================================

    $dependencies = new Dependencies(
        $httpClient,
        $fileDownloader,
        $documentValidator,
        $fileNameSanitizer,
        $fileTextReader,
        $dateExtractor,
        $driverHolder,
        $pageLoader,
        $driverHolderGarant,
        $pageLoaderGarant,
        $documentRepository,
        $otherSitesDocumentsRepository,
        $config['documents_path'],
        $config['relevance']['temp_path'],
        $folderPermissions,
        $config
    );

    $filesProviderFactory = new FilesProviderFactory($dependencies);
    $legalSystemProviderFactory = new LegalSystemProviderFactory($dependencies);

    // Карта фабрик сценариев. Сборка каждого сценария живёт в его
    // папке (relevance/scenarios/<сценарий>/); диспетчер только
    // находит фабрику по имени сценария.
    $scenarioFactories = [
        'FRP_online_update' => new FrpOnlineUpdateFactory(
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'FRP_offline_update_GISP' => new FrpOfflineUpdateGispFactory(
            $filesProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'legal_act_online_update' => new LegalActOnlineUpdateFactory(
            $legalSystemProviderFactory
        ),
        'legal_act_offline_update_GISP' => new LegalActOfflineUpdateGispFactory(
            $legalSystemProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'legal_act_offline_update_Link' => new LegalActOfflineUpdateLinkFactory(
            $filesProviderFactory,
            $legalSystemProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'legal_act_offline_update_Link_DOC' => new LegalActOfflineUpdateLinkDocFactory(
            $filesProviderFactory,
            $legalSystemProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'other_act_offline_update_GISP' => new OtherActOfflineUpdateGispFactory(
            $filesProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
        'other_act_offline_update_Link_DOC' => new OtherActOfflineUpdateLinkDocFactory(
            $filesProviderFactory,
            $dependencies->fileTextReader,
            $dependencies->dateExtractor
        ),
    ];

    // Зависимости для региональных парсеров. Ключи — контракт
    // config/regional_parsers.php; состав повторяет прежний
    // ParserFactory::buildRegionalDependencies().
    $regionalDependencies = [
        'httpClient' => $dependencies->httpClient,
        'fileDownloader' => $dependencies->fileDownloader,
        'fileTextReader' => $dependencies->fileTextReader,
        'dateExtractor' => $dependencies->dateExtractor,
        'documentValidator' => $dependencies->documentValidator,
        'fileNameSanitizer' => $dependencies->fileNameSanitizer,
        'tempPath' => $dependencies->tempPath,
        'folderPermissions' => $dependencies->folderPermissions,
        'driverHolder' => $dependencies->driverHolder,
        'pageLoader' => $dependencies->pageLoader,
        'driverHolderGarant' => $dependencies->driverHolderGarant,
        'pageLoaderGarant' => $dependencies->pageLoaderGarant,
    ];

    // Реестр региональных парсеров. Пока конфиг пустой — реестр
    // загружается, но парсеров не содержит. Заполняется по мере
    // реализации сценариев other_act_* на внешних сайтах (этап 2).
    $regionalParserRegistry = new RegionalParserRegistry(
        __DIR__ . '/../config/regional_parsers.php'
    );

    // Диспетчер сценариев: по имени сценария отдаёт парсер.
    $parserFactory = new ParserFactory(
        $scenarioFactories,
        $regionalParserRegistry,
        $regionalDependencies
    );

    // ============================================
    // ПРОВЕРКА АКТУАЛЬНОСТИ
    // ============================================

    $scenarioMatcher = new ScenarioMatcher($config['relevance']['scenarios_path']);

    $relevanceRepository = new DocumentRelevanceRepository($db);
    $textRepository = new MeasureTextRepository($db);

    // Нормализатор URL. Используется и в RelevanceChecker, и при
    // обогащении cardDocuments из таблицы documents (file_path,
    // extracted_date): gisp_url в documents и GISP_url в
    // measure_scenarios.json могут отличаться регистром схемы/хоста,
    // слешем на конце, percent-кодировкой.
    $urlNormalizer = new UrlNormalizer();

    $relevanceChecker = new RelevanceChecker(
        $scenarioMatcher,
        $parserFactory,
        $relevanceRepository,
        $textRepository,
        $urlNormalizer
    );

    $measureSaver = new MeasureSaver($db);

    return [
        'config' => $config,
        'db' => $db,
        'httpClient' => $httpClient,
        'driverFactory' => $driverFactory,
        'driverHolder' => $driverHolder,
        'pageLoader' => $pageLoader,
        'dependencies' => $dependencies,
        'filesProviderFactory' => $filesProviderFactory,
        'legalSystemProviderFactory' => $legalSystemProviderFactory,
        'parserFactory' => $parserFactory,
        'scenarioMatcher' => $scenarioMatcher,
        'relevanceChecker' => $relevanceChecker,
        'measureSaver' => $measureSaver,
        'urlNormalizer' => $urlNormalizer,
        'documentRepository' => $documentRepository,
    ];
});
