#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/document_relevance_checker.php
/**
 * @file
 * CLI-скрипт для проверки актуальности документов по уже собранным мерам.
 * Не вызывает MeasureProcessor, не парсит карточку ГИСП, не затирает
 * таблицы measures, documents, document_contents и папку storage/documents/.
 *
 * Источник списка документов — measure_scenarios.json (через
 * ScenarioMatcher). Таблица documents используется как обогащение:
 * по нормализованному URL подставляются file_path, extracted_date,
 * document_name, full_title, если в JSON этих данных нет. Благодаря
 * этому скрипт проверяет все меры из JSON, а не только те, у которых
 * есть скачанные файлы. Сценарии без файлов (legal_act_online_update,
 * untraceable_DOC) тоже проверяются: RelevanceChecker сам решает,
 * какой парсер вызвать.
 *
 * Работает в режимах test и prod. В режиме test список мер берётся из
 * config['test_measure_ids']. В режиме prod — все меры из таблицы measures.
 * Режим repair не поддерживается (отложен).
 *
 * Драйверы Selenium создаются здесь один раз и оборачиваются в
 * DriverHolder. Все потребители (PageLoader, HumanEmulator,
 * ParserFactory, RelevanceChecker) получают DriverHolder. При смерти
 * сессии recreate() выполняет Scraper в полном цикле (bin/app.php).
 * В этом скрипте Scraper не участвует — recreate() не выполняется,
 * но потребители уже готовы к нему: они берут актуальный драйвер
 * через getDriver() при каждой операции.
 */

use GispScraper\helpers\Logger;
use GispScraper\helpers\FileNameSanitizer;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GuzzleHttp\Client;
use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\relevance\ParserFactory;
use GispScraper\relevance\RelevanceChecker;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\gisp\repositories\MeasureSaver;
use GispScraper\helpers\selenium\DriverFactory;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\helpers\selenium\HumanEmulator;
use GispScraper\scrapers\legalreference\services\LegalSystemDetector;
use GispScraper\relevance\RegionalParserRegistry;
use GispScraper\helpers\UrlNormalizer;

require_once __DIR__ . '/../vendor/autoload.php';

// Устанавливаем кодировку UTF-8 для вывода
mb_internal_encoding('UTF-8');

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

// HTTP-клиент (Guzzle)
$client = new Client([
    'timeout' => 30,
    'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'],
]);

// Права доступа к папкам (как в app.php)
$folderPermissions = (str_starts_with((string) $config['folder_permissions'], '0'))
    ? octdec((string) $config['folder_permissions'])
    : (int) $config['folder_permissions'];

// Общие зависимости парсеров relevance.
// DocumentValidator — утилита без состояния и зависимостей:
// определение расширения по Content-Type и magic bytes. Guzzle-клиент
// в него больше не передаётся: HEAD-проверка удалена.
$fileTextReader = new FileTextReader();
$dateExtractor = new DateExtractor();
$fileNameSanitizer = new FileNameSanitizer();
$validator = new DocumentValidator();
$fileDownloader = new FileDownloader($client, (int)$config['http']['timeout']);
$documentRepository = new DocumentRepository($db);

// Selenium: драйвер, держатель, загрузчик страниц, эмулятор поведения
$driverFactory = new DriverFactory(
    $config['selenium'],
    $config['human_behavior']
);
$driver = $driverFactory->create();
if (!$driver) {
    Logger::log("Не удалось создать Selenium драйвер. Завершение.");
    exit(1);
}

// Оборачиваем основной драйвер в DriverHolder. В этом скрипте
// recreate() не выполняется, но потребители готовы к нему: они
// получают актуальный драйвер через getDriver() при каждой операции.
$driverHolder = new DriverHolder($driver, $driverFactory);

$humanEmulator = null;
if (!empty($config['human_behavior']['emulate'])) {
    $humanEmulator = new HumanEmulator(
        $driverHolder,
        (bool)($config['human_behavior']['emulate_mouse'] ?? false)
    );
}

$pageLoader = new PageLoader(
    $driverHolder,
    (int)$config['selenium']['wait_timeout'],
    (int)$config['selenium']['retries'],
    $humanEmulator
);

// Второй драйвер — только для Гаранта. Стратегия загрузки «eager»,
// ротация отключена. Причина: на base.garant.ru висит реклама,
// при normal браузер ждёт её загрузки и падает по таймауту.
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
$driverHolderGarant = new DriverHolder($driverGarant, $driverFactoryGarant);

$pageLoaderGarant = new PageLoader(
    $driverHolderGarant,
    (int)$config['selenium']['wait_timeout'],
    (int)$config['selenium']['retries'],
    null
);

// Матчер сценариев
$scenarioMatcher = new ScenarioMatcher($config['relevance']['scenarios_path']);

// Определитель правовой системы по домену URL
$legalSystemDetector = new LegalSystemDetector();

// Реестр региональных парсеров. Пока конфиг пустой — реестр
// загружается, но парсеров не содержит. Заполняется по мере
// реализации сценариев other_act_* на внешних сайтах (этап 2).
$regionalParserRegistry = new RegionalParserRegistry(
    __DIR__ . '/../config/regional_parsers.php'
);

// Фабрика парсеров.
// Для Гаранта передаётся отдельный DriverHolder с eager-стратегией,
// чтобы не ждать висящую рекламу на base.garant.ru.
// Также передаётся реестр региональных парсеров (пока пустой, конфиг
// regional_parsers.php). Заполняется по мере реализации сценариев
// other_act_* на внешних сайтах.
//
// FileDownloader, DocumentRepository, documentsPath нужны для
// RemoteFilesDateProvider (сценарий legal_act_offline_update_Link).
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
    $documentRepository,
    $config['documents_path'],
    new OtherSitesDocumentsRepository($db)
);

// Репозитории
$relevanceRepository = new DocumentRelevanceRepository($db);
$textRepository = new MeasureTextRepository($db);

// Нормализатор URL. Используется и в RelevanceChecker, и при
// обогащении cardDocuments из таблицы documents (file_path,
// extracted_date): gisp_url в documents и GISP_url в
// measure_scenarios.json могут отличаться регистром схемы/хоста,
// слешем на конце, percent-кодировкой.
$urlNormalizer = new UrlNormalizer();

// Оркестратор проверки актуальности
$relevanceChecker = new RelevanceChecker(
    $scenarioMatcher,
    $parserFactory,
    $relevanceRepository,
    $textRepository,
    $urlNormalizer
);

// Сохранение ошибок в measure_errors
$measureSaver = new MeasureSaver($db);

// ============================================
// ОПРЕДЕЛЕНИЕ СПИСКА МЕР
// ============================================

$mode = $config['mode'];
$measureIds = [];

if ($mode === 'test') {
    $measureIds = $config['test_measure_ids'];
    Logger::log("Режим test: список мер из TEST_MEASURE_IDS: " . implode(', ', $measureIds));
} elseif ($mode === 'prod') {
    $stmt = $db->query("SELECT measure_id FROM measures ORDER BY measure_id");
    $measureIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
    Logger::log("Режим prod: найдено мер в БД: " . count($measureIds));
} else {
    Logger::log("Режим '{$mode}' не поддерживается для проверки актуальности. Завершение.");
    exit(1);
}

if (empty($measureIds)) {
    Logger::log("Список мер пуст. Завершение.");
    exit(0);
}

// ============================================
// ОСНОВНОЙ ЦИКЛ ПРОВЕРКИ
// ============================================

$totalChecked = 0;
$totalSkipped = 0;
$totalErrors = 0;

foreach ($measureIds as $measureId) {
    $measureId = (string) $measureId;

    // Проверяем наличие меры в measure_scenarios.json
    if (!$scenarioMatcher->hasMeasure($measureId)) {
        Logger::log("Мера {$measureId} отсутствует в measure_scenarios.json — пропуск.");
        $totalSkipped++;
        continue;
    }

    // Источник документов — measure_scenarios.json.
    $jsonDocuments = $scenarioMatcher->getDocuments($measureId);
    if (empty($jsonDocuments)) {
        Logger::log("Мера {$measureId}: в measure_scenarios.json нет документов — пропуск.");
        $totalSkipped++;
        continue;
    }

    // Обогащение из documents: по нормализованному URL подставляем
    // file_path, extracted_date, document_name, full_title.
    $stmt = $db->prepare("
        SELECT gisp_url, document_name, full_title, file_path, extracted_date
        FROM documents
        WHERE measure_id = ? AND gisp_url IS NOT NULL
    ");
    $stmt->execute([$measureId]);
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    $storedByUrl = [];
    foreach ($rows as $row) {
        $key = $urlNormalizer->normalize((string)$row['gisp_url']);
        if ($key === '') {
            continue;
        }
        $storedByUrl[$key] = $row;
    }

    // Собираем cardDocuments из документов JSON, обогащая данными
    // из documents. Ключ — GISP_url из JSON (как у MeasureProcessor).
    $cardDocuments = [];
    foreach ($jsonDocuments as $doc) {
        $gispUrl = (string)($doc['GISP_url'] ?? '');
        if ($gispUrl === '') {
            continue;
        }

        $key = $urlNormalizer->normalize($gispUrl);
        $stored = $key !== '' ? ($storedByUrl[$key] ?? null) : null;

        $cardDocuments[$gispUrl] = [
            'document_name'  => $stored['document_name'] ?? '',
            'full_title'     => $stored['full_title'] ?? '',
            'file_path'      => $stored['file_path'] ?? null,
            'extracted_date' => $stored['extracted_date'] ?? null,
        ];
    }

    Logger::log("Мера {$measureId}: документов для проверки — " . count($cardDocuments));

    // Запускаем проверку актуальности
    try {
        $result = $relevanceChecker->check($measureId, $cardDocuments);
        $totalChecked++;

        // Логируем сводку
        Logger::log(sprintf(
            "Relevance [%s]: total=%d, checked=%d, actual=%d, outdated=%d, errors=%d, skipped=%d, backlog=%d, llmReady=%s, exceptions=%d",
            $measureId,
            $result->documentsTotal,
            $result->documentsChecked,
            $result->documentsActual,
            $result->documentsOutdated,
            $result->documentsErrors,
            $result->documentsSkipped,
            $result->documentsBacklog,
            $result->llmReady ? 'true' : 'false',
            count($result->exceptions)
        ));

        // Выводим даты по каждому документу из таблицы document_relevance
        $stmtDates = $db->prepare("
            SELECT document_name, date_from_gisp, date_from_target, status
            FROM document_relevance
            WHERE measure_id = ?
            ORDER BY id
        ");
        $stmtDates->execute([$measureId]);
        $dates = $stmtDates->fetchAll(\PDO::FETCH_ASSOC);

        if (!empty($dates)) {
            foreach ($dates as $doc) {
                Logger::log(sprintf(
                    "  %s | ГИСП: %s | Целевой: %s | Статус: %s",
                    $doc['document_name'],
                    $doc['date_from_gisp'] ?? '—',
                    $doc['date_from_target'] ?? '—',
                    $doc['status']
                ));
            }
        }

        // Сохраняем исключения в measure_errors
        if (!empty($result->exceptions)) {
            foreach ($result->exceptions as $exceptionText) {
                $measureSaver->saveError($measureId, 'relevance_exception', $exceptionText);
            }
        }
    } catch (\Throwable $e) {
        $totalErrors++;
        $errorMsg = "Ошибка при проверке актуальности меры {$measureId}: " . $e->getMessage();
        Logger::log($errorMsg);
        $measureSaver->saveError($measureId, 'relevance_exception', $errorMsg);
    }
}

Logger::log("Проверка актуальности завершена. Обработано мер: {$totalChecked}, пропущено: {$totalSkipped}, ошибок: {$totalErrors}");