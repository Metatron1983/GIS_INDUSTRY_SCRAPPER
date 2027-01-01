<?php
// docker compose exec php-scraper php bin/app.php
namespace GispScraper\scrapers\gisp\orchestrators;

/**
 * @file
 * Оркестратор процесса сбора данных с сайта ГИС Промышленность.
 * Управляет режимами работы: prod, test, repair.
 * Обеспечивает очистку данных, перемешивание списка мер,
 * случайные задержки между запросами, обработку ошибок
 * и дозагрузку мер, которые ранее завершились с ошибкой.
 *
 * Восстановление после смерти Selenium-сессии: при ошибке сессии
 * (invalid session, session timed out, unable to find session,
 * InvalidSessionIdException) Scraper пересоздаёт драйвер через
 * DriverHolder::recreate() и повторяет текущую меру один раз.
 * Если recreate() вернул false — прогон прерывается с записью
 * ошибки. Если повторная попытка тоже упала — записывается ошибка
 * и прогон переходит к следующей мере.
 *
 * Завершение Selenium-сессии выполняется через DriverHolder::quit():
 * если сессия уже мертва, quit() не бросает исключение наружу,
 * ошибка логируется.
 *
 * Единственный владелец DriverHolder — Scraper. PageLoader,
 * HumanEmulator и парсеры не пересоздают драйвер самостоятельно.
 */

use GispScraper\infrastructure\Config;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\repositories\LlmReadinessRepository;
use GispScraper\relevance\repositories\IntegrityErrorRepository;
use GispScraper\compare\llm\LlmJobRepository;
use GispScraper\compare\llm\LlmResponseCache;
use GispScraper\helpers\FileHelper;
use GispScraper\helpers\Logger;
use PDO;
use GuzzleHttp\Client;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\scrapers\gisp\interfaces\MeasureFetcherInterface;
use GispScraper\scrapers\gisp\interfaces\MeasureProcessorInterface;
use GispScraper\scrapers\gisp\parsers\MeasureListParser;
use GispScraper\scrapers\gisp\parsers\MeasureDetailParser;
use GispScraper\scrapers\gisp\parsers\TabParser;
use GispScraper\scrapers\gisp\parsers\NpaParser;

/**
 * Класс Scraper – главный оркестратор процесса сбора данных.
 *
 * Поддерживаемые режимы:
 * - prod  : полный сбор всех мер (с очисткой, если clean_start=true);
 * - test  : при пустом REGION_ID — ID из TEST_MEASURE_IDS или TEST_LIMIT; при заданном REGION_ID — все меры региона;
 * - repair: дозагрузка мер с ошибкой 'processing_error'; при REGION_ID — только ошибки региона.
 *   В этом режиме CLEAN_START игнорируется, данные не удаляются.
 *
 * При ошибке сессии Selenium — пересоздание драйвера через
 * DriverHolder::recreate() и повтор текущей меры один раз.
 */
class Scraper
{
    /**
     * Подстроки в сообщении исключения, по которым распознаётся
     * мёртвая сессия. Список совпадает с PageLoader::DEAD_SESSION_MARKERS.
     * Дублирование сознательное: PageLoader решает свою задачу
     * (прервать ретраи), Scraper — свою (пересоздать драйвер).
     * Вынос в общий класс — отдельная задача.
     */
    private const DEAD_SESSION_MARKERS = [
        'invalid session',
        'session timed out',
        'unable to find session',
    ];

    /**
     * Конфигурация проекта.
     * @var array
     */
    private Config $config;

    /**
     * Подключение к базе данных.
     * @var PDO
     */
    private PDO $db;

    /**
     * HTTP-клиент Guzzle.
     * @var Client
     */
    private Client $client;

    /**
     * Держатель Selenium WebDriver. Единственный владелец —
     * Scraper. При ошибке сессии вызывает recreate().
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Счётчик обработанных мер.
     * @var int
     */
    private int $total = 0;

    /**
     * Признак фатальной ошибки (не удалось пересоздать сессию).
     * При true прогон прерывается после текущей меры.
     * @var bool
     */
    private bool $fatalError = false;

    /**
     * Сервис получения списка мер.
     * @var MeasureFetcherInterface
     */
    private MeasureFetcherInterface $measureFetcher;

    /**
     * Сервис обработки одной меры.
     * @var MeasureProcessorInterface
     */
    private MeasureProcessorInterface $measureProcessor;

    /**
     * Парсер списка мер.
     * @var MeasureListParser
     */
    private MeasureListParser $listParser;

    /**
     * Парсер детальной информации.
     * @var MeasureDetailParser
     */
    private MeasureDetailParser $detailParser;

    /**
     * Парсер вкладок.
     * @var TabParser
     */
    private TabParser $tabParser;

    /**
     * Парсер НПА.
     * @var NpaParser
     */
    private NpaParser $npaParser;

    /**
     * Матчер сценариев: карта мер по региону для repair.
     * @var ScenarioMatcher
     */
    private ScenarioMatcher $scenarioMatcher;

    /**
     * Конструктор.
     *
     * @param array $config                     Конфигурация (из config.php)
     * @param PDO $db                           Подключение к БД
     * @param Client $client                    HTTP-клиент
     * @param DriverHolder $driverHolder        Держатель Selenium WebDriver
     * @param MeasureFetcherInterface $measureFetcher
     * @param MeasureProcessorInterface $measureProcessor
     * @param MeasureListParser $listParser
     * @param MeasureDetailParser $detailParser
     * @param TabParser $tabParser
     * @param NpaParser $npaParser
     */
    public function __construct(
        Config $config,
        PDO $db,
        Client $client,
        DriverHolder $driverHolder,
        MeasureFetcherInterface $measureFetcher,
        MeasureProcessorInterface $measureProcessor,
        MeasureListParser $listParser,
        MeasureDetailParser $detailParser,
        TabParser $tabParser,
        NpaParser $npaParser,
        ScenarioMatcher $scenarioMatcher
    ) {
        $this->config = $config;
        $this->db = $db;
        $this->client = $client;
        $this->driverHolder = $driverHolder;
        $this->measureFetcher = $measureFetcher;
        $this->measureProcessor = $measureProcessor;
        $this->listParser = $listParser;
        $this->detailParser = $detailParser;
        $this->tabParser = $tabParser;
        $this->npaParser = $npaParser;
        $this->scenarioMatcher = $scenarioMatcher;
    }

    /**
     * Запускает скраппер в зависимости от режима.
     *
     * @return void
     */
    public function run(): void
    {
        $mode = $this->config['mode'];
        $regionId = $this->config->regionId();

        if ($regionId !== '' && $this->scenarioMatcher->getMeasureIdsForRegion($regionId) === []) {
            Logger::log("Регион {$regionId} не найден в measure_scenarios.json. Завершение.");
            $this->driverHolder->quit();
            return;
        }

        // Режим repair – дозагрузка упавших мер, очистка игнорируется
        if ($mode === 'repair') {
            $this->runRepairMode();
            $this->driverHolder->quit();
            Logger::log("Режим восстановления завершён, обработано мер: {$this->total}");
            return;
        }

        if ($this->config->onlyErrors()) {
            $this->runOnlyErrorsMode();
            $this->driverHolder->quit();
            Logger::log("Режим «только ошибки» завершён, обработано мер: {$this->total}");
            return;
        }

        // Для prod и test – выполняем очистку, если включена
        $this->cleanStartIfNeeded();

        $testLimit = $this->config['test_limit'];
        $testMeasureIds = $this->config['test_measure_ids'];

        if ($regionId !== '' && ($mode === 'test' || $mode === 'prod')) {
            $this->runNormalMode($mode, 0);
        } elseif ($mode === 'test' && !empty($testMeasureIds)) {
            $this->runTestMode($testMeasureIds);
        } else {
            $this->runNormalMode($mode, $testLimit);
        }

        // Завершаем сессию Selenium
        $this->driverHolder->quit();
        Logger::log("Собрано мер: {$this->total}");
    }

    /**
     * Обрабатывает одну меру с защитой от смерти Selenium-сессии.
     *
     * Логика:
     *   1. Первая попытка: measureProcessor->process($measureId).
     *   2. При ошибке проверяется, является ли она сессионной.
     *   3. Не сессионная — запись в measure_errors с типом $errorType,
     *      переход к следующей мере.
     *   4. Сессионная — DriverHolder::recreate().
     *   5. recreate() вернул false — запись в measure_errors,
     *      установка fatalError=true, прогон будет прерван.
     *   6. recreate() вернул true — повтор одной меры один раз.
     *      Повторная ошибка — запись в measure_errors с типом
     *      $errorType, переход к следующей мере.
     *
     * Повтор одной меры ограничен одним разом. Счётчик попыток
     * реализован структурно: одна первая попытка и одна повторная.
     *
     * @param string $measureId ID меры.
     * @param string $errorType Тип ошибки для записи в measure_errors
     *                          (processing_error для test/prod,
     *                          repair_error для repair).
     * @return bool true — мера обработана успешно (с первой или
     *              повторной попытки), false — записана ошибка.
     */
    private function processWithRetry(string $measureId, string $errorType = 'processing_error'): bool
    {
        try {
            $this->measureProcessor->process($measureId);
            $this->total++;
            return true;
        } catch (\Throwable $e) {
            if (!$this->isSessionError($e)) {
                $errorMsg = "Ошибка при обработке меры {$measureId}: " . $e->getMessage();
                Logger::log($errorMsg);
                $this->measureProcessor->saveError($measureId, $errorType, $errorMsg);
                return false;
            }

            Logger::log(
                "Scraper: сессия Selenium мертва при обработке меры {$measureId}: "
                    . $e->getMessage()
            );

            if (!$this->driverHolder->recreate()) {
                $errorMsg = "Не удалось пересоздать Selenium-сессию после ошибки "
                    . "на мере {$measureId}: " . $e->getMessage();
                Logger::log($errorMsg);
                $this->measureProcessor->saveError($measureId, $errorType, $errorMsg);
                $this->fatalError = true;
                return false;
            }

            // Драйвер пересоздан, повторяем меру один раз
            try {
                $this->measureProcessor->process($measureId);
                $this->total++;
                return true;
            } catch (\Throwable $e2) {
                $errorMsg = "Повторная ошибка при обработке меры {$measureId} "
                    . "после recreate(): " . $e2->getMessage();
                Logger::log($errorMsg);
                $this->measureProcessor->saveError($measureId, $errorType, $errorMsg);
                return false;
            }
        }
    }

    /**
     * Проверяет, является ли исключение ошибкой мёртвой сессии.
     *
     * Признак — тип InvalidSessionIdException или совпадение
     * подстроки из DEAD_SESSION_MARKERS в тексте сообщения
     * (без учёта регистра). Если да — Scraper выполняет recreate().
     *
     * @param \Throwable $e Исключение.
     * @return bool true — сессия мертва.
     */
    private function isSessionError(\Throwable $e): bool
    {
        if ($e instanceof \Facebook\WebDriver\Exception\InvalidSessionIdException) {
            return true;
        }

        $message = mb_strtolower($e->getMessage());
        foreach (self::DEAD_SESSION_MARKERS as $marker) {
            if (str_contains($message, $marker)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Очищает данные только выбранного региона.
     *
     * @param string $regionId ID региона.
     * @return void
     */
    private function cleanRegion(string $regionId): void
    {
        $measureIds = $this->scenarioMatcher->getMeasureIdsForRegion($regionId);
        Logger::log(
            "=== ОЧИСТКА РЕГИОНА {$regionId} (CLEAN_START=true), мер: "
                . count($measureIds) . " ==="
        );

        $docPath = $this->config['documents_path'];
        foreach ($measureIds as $measureId) {
            FileHelper::removeDirectory($docPath . '/' . $measureId);
        }

        if ($measureIds !== []) {
            $placeholders = implode(',', array_fill(0, count($measureIds), '?'));
            $stmt = $this->db->prepare(
                "DELETE FROM measures WHERE measure_id IN ({$placeholders})"
            );
            $stmt->execute($measureIds);
        }

        $integrityErrors = new IntegrityErrorRepository($this->db);
        $integrityErrors->ensureTable();
        $integrityErrors->clearRegion($regionId);

        Logger::log("Данные региона {$regionId} очищены.");
    }

    /**
     * Очищает папку документов и таблицы базы данных:
     * при REGION_ID — только меры региона, иначе всё.
     * Работает, если в конфигурации установлен clean_start = true.
     *
     * @return void
     */
    private function cleanStartIfNeeded(): void
    {
        if (!$this->config->cleanStart()) {
            return;
        }

        $regionId = $this->config->regionId();
        if ($regionId !== '') {
            $this->cleanRegion($regionId);
            return;
        }

        Logger::log("=== ЗАПУСК С ОЧИСТКОЙ (CLEAN_START=true) ===");

        (new IntegrityErrorRepository($this->db))->ensureTable();
        // LLM-таблицы создаются при необходимости, чтобы очистка не падала
        // на базе, где LLM-процесс ещё ни разу не запускался.
        (new LlmReadinessRepository($this->db))->ensureTable();
        (new LlmJobRepository($this->db))->ensureTable();
        (new LlmResponseCache($this->db))->ensureTable();

        // Удаляем и пересоздаём папку documents
        $docPath = $this->config['documents_path'];
        FileHelper::removeDirectory($docPath);
        FileHelper::ensureDirectory($docPath, $this->config['folder_permissions']);
        Logger::log("Папка documents очищена: {$docPath}");

        // Очищаем таблицы БД (отключаем внешние ключи для TRUNCATE)
        $this->db->exec("SET FOREIGN_KEY_CHECKS = 0");
        $tables = [
            'document_contents',
            'other_sites_documents',
            'documents',
            'comparison_results',
            'measure_errors',
            'document_relevance',
            'measure_texts',
            'measure_llm_readiness',
            'llm_jobs',
            'llm_cache',
            'measures',
            'integrity_errors',
            'reports',
        ];
        foreach ($tables as $table) {
            $this->db->exec("TRUNCATE TABLE {$table}");
            Logger::log("Таблица {$table} очищена");
        }

        $this->db->exec("SET FOREIGN_KEY_CHECKS = 1");
        foreach ($tables as $table) {
            $this->db->exec("ALTER TABLE {$table} AUTO_INCREMENT = 1");
        }
        Logger::log("База данных очищена.");
    }

    /**
     * Тестовый режим: обрабатывает только указанные ID мер.
     *
     * При фатальной ошибке сессии (не удалось пересоздать драйвер)
     * прогон прерывается — оставшиеся меры не обрабатываются.
     *
     * @param array $testMeasureIds Массив ID мер для обработки
     * @return void
     */
    private function runTestMode(array $testMeasureIds): void
    {
        Logger::log("Тестовый режим: обработка конкретных ID: " . implode(', ', $testMeasureIds));
        foreach ($testMeasureIds as $id) {
            if ($this->fatalError) {
                break;
            }
            $this->processWithRetry((string)$id);
            // Базовая задержка между запросами
            sleep($this->config['delays']['request_delay']);
        }
        Logger::log("Тестовый режим завершён, обработано мер: {$this->total}");
    }

    /**
     * Обычный режим (prod): обходит все страницы с пагинацией,
     * обрабатывает все меры до тех пор, пока они не закончатся
     * или не будет достигнут лимит (в тестовом режиме).
     *
     * При фатальной ошибке сессии прогон прерывается.
     *
     * @param string $mode      Режим работы ('test' или 'normal')
     * @param int    $testLimit Максимальное количество мер для обработки (при mode='test')
     * @return void
     */
    private function runNormalMode(string $mode, int $testLimit): void
    {
        $page = 1;
        $shuffle = $this->config['scraper']['shuffle_measures'];
        $delayMin = $this->config['delays']['min'];
        $delayMax = $this->config['delays']['max'];

        while (true) {
            // Получаем список мер для текущей страницы
            $list = $this->measureFetcher->getMeasureList($page);
            if (empty($list['items'])) {
                break;
            }

            $items = $list['items'];
            // Перемешиваем список мер, если включено в конфиге
            if ($shuffle) {
                shuffle($items);
                Logger::log("Список мер перемешан (страница {$page})");
            }

            foreach ($items as $item) {
                if ($this->fatalError) {
                    break 2;
                }
                Logger::log("Обработка меры {$item['id']}: {$item['title']}");
                $this->processWithRetry((string)$item['id']);

                // Проверяем лимит (только в тестовом режиме)
                if ($mode === 'test' && $testLimit > 0 && $this->total >= $testLimit) {
                    Logger::log("Достигнут лимит {$testLimit} мер, остановка.");
                    break 2;
                }

                // Случайная задержка между запросами (антипарсер)
                $delay = rand($delayMin, $delayMax);
                sleep($delay);
            }
            $page++;
        }
    }

    /**
     * Режим восстановления (repair): догружает только те меры,
     * которые ранее упали с ошибкой 'processing_error'.
     * Игнорирует CLEAN_START, не удаляет данные.
     *
     * При фатальной ошибке сессии прогон прерывается.
     *
     * @return void
     */
    private function runRepairMode(): void
    {
        Logger::log("=== РЕЖИМ ВОССТАНОВЛЕНИЯ (REPAIR) ===");

        // Получаем список уникальных ID мер с ошибкой 'processing_error'
        $stmt = $this->db->prepare("
            SELECT DISTINCT measure_id 
            FROM measure_errors 
            WHERE error_type = 'processing_error'
            ORDER BY measure_id
        ");
        $stmt->execute();
        $repairIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $regionId = $this->config->regionId();
        if ($regionId !== '') {
            $regionMeasureIds = $this->scenarioMatcher->getMeasureIdsForRegion($regionId);
            $repairIds = array_values(array_intersect($repairIds, $regionMeasureIds));
            Logger::log(
                "Регион {$regionId}: фильтр repair, осталось мер: " . count($repairIds)
            );
        }

        if (empty($repairIds)) {
            Logger::log("Нет мер для восстановления (ошибки типа 'processing_error' не найдены).");
            return;
        }

        Logger::log("Найдено мер для восстановления: " . count($repairIds));

        $delayMin = $this->config['delays']['min'];
        $delayMax = $this->config['delays']['max'];

        foreach ($repairIds as $id) {
            if ($this->fatalError) {
                break;
            }
            Logger::log("Восстановление меры {$id}");
            $this->processWithRetry((string)$id, 'repair_error');
            sleep(rand($delayMin, $delayMax));
        }
    }

    /**
     * Режим «только ошибки»: обрабатывает меры с measure_errors или
     * документом со статусом «не актуален»/«ошибка».
     *
     * Успешные меры и данные других мер не очищаются; старые ошибки
     * выбранных мер удаляются перед повторной проверкой.
     *
     * @return void
     */
    private function runOnlyErrorsMode(): void
    {
        Logger::log('=== РЕЖИМ «ТОЛЬКО ОШИБКИ» ===');

        $stmt = $this->db->prepare("
            SELECT DISTINCT measure_id FROM measure_errors
            UNION
            SELECT DISTINCT measure_id FROM document_relevance
            WHERE status IN (?, ?)
            ORDER BY measure_id
        ");
        $stmt->execute([
            DocumentRelevanceResult::STATUS_OUTDATED,
            DocumentRelevanceResult::STATUS_ERROR,
        ]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $regionId = $this->config->regionId();
        if ($regionId !== '') {
            $ids = array_values(array_intersect($ids, $this->scenarioMatcher->getMeasureIdsForRegion($regionId)));
            Logger::log("Регион {$regionId}: фильтр «только ошибки», осталось мер: " . count($ids));
        }

        $testMeasureIds = $this->config->testMeasureIds();
        if ($regionId === '' && $this->config['mode'] === 'test' && $testMeasureIds !== []) {
            $ids = array_values(array_intersect($ids, $testMeasureIds));
        }

        if ($ids === []) {
            Logger::log('Меры с ошибками не найдены.');
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $clear = $this->db->prepare("DELETE FROM measure_errors WHERE measure_id IN ({$placeholders})");
        $clear->execute($ids);

        Logger::log('Найдено мер с ошибками: ' . count($ids));
        $delayMin = $this->config['delays']['min'];
        $delayMax = $this->config['delays']['max'];

        foreach ($ids as $id) {
            if ($this->fatalError) {
                break;
            }
            Logger::log("Повторная обработка меры {$id}");
            $this->processWithRetry((string) $id);
            sleep(rand($delayMin, $delayMax));
        }
    }
}
