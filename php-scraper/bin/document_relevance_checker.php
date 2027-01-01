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
 * Работает в режимах test и prod. При заданном REGION_ID берутся меры
 * региона из JSON; при пустом REGION_ID в test список идёт из
 * config['test_measure_ids'], в prod — все меры из таблицы measures.
 * Режим repair не поддерживается (отложен).
 *
 * Общая сборка приложения (конфиг, PDO, Guzzle-клиент, оба драйвера
 * Selenium, Dependencies, фабрики, диспетчер, ScenarioMatcher,
 * RelevanceChecker, MeasureSaver) выполняется в bin/assemble.php —
 * тем же скриптом пользуется bin/app.php.
 *
 * Драйверы Selenium создаются в assemble.php и оборачиваются в
 * DriverHolder. Все потребители (PageLoader, HumanEmulator,
 * ParserFactory, RelevanceChecker) получают DriverHolder. При смерти
 * сессии recreate() выполняет Scraper в полном цикле (bin/app.php).
 * В этом скрипте Scraper не участвует — recreate() не выполняется,
 * но потребители уже готовы к нему: они берут актуальный драйвер
 * через getDriver() при каждой операции.
 */

use GispScraper\helpers\Logger;
use GispScraper\relevance\repositories\LlmReadinessRepository;

// Устанавливаем кодировку UTF-8 для вывода
mb_internal_encoding('UTF-8');

// ============================================
// ОБЩАЯ СБОРКА ПРИЛОЖЕНИЯ
// ============================================

// false — Guzzle-клиент без cookie, как было до рефакторинга.
$app = (require __DIR__ . '/assemble.php')(false);

$config = $app['config'];
$db = $app['db'];
$scenarioMatcher = $app['scenarioMatcher'];
$relevanceChecker = $app['relevanceChecker'];
$measureSaver = $app['measureSaver'];
$urlNormalizer = $app['urlNormalizer'];
$llmReadinessRepository = new LlmReadinessRepository($db);

// ============================================
// ОПРЕДЕЛЕНИЕ СПИСКА МЕР
// ============================================

$mode = $config['mode'];
$regionId = $config->regionId();
$measureIds = [];

if (in_array($mode, ['test', 'prod'], true) && $regionId !== '') {
    $measureIds = $scenarioMatcher->getMeasureIdsForRegion($regionId);
    Logger::log("Регион {$regionId}: список мер из JSON: " . implode(', ', $measureIds));
} elseif ($mode === 'test') {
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

        // Сохраняем признак готовности к LLM отдельно от document_relevance:
        // LLM-процесс потом читает его и не запускает relevance повторно.
        try {
            $llmReadinessRepository->save($result);
        } catch (\Throwable $e) {
            Logger::log(
                "Не удалось сохранить llmReady для меры {$measureId}: " . $e->getMessage()
            );
        }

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
