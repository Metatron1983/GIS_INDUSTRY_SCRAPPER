#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/llm_compare.php --list
/**
 * @file
 * Отдельный CLI LLM-этапа. Запускается без Selenium и OCR.
 *
 * Что умеет на этапе 1 (каркас):
 *   --list      показать меры с llmReady=true (по сохранённым результатам
 *               проверки актуальности);
 *   --prepare   создать/обновить pending-задания (llm_jobs) для выбранных
 *               LLM-ready мер: хеш входов — карточка + measure_texts +
 *               профиль задачи; реальная сверка пока не выполняется;
 *   --probe     один минимальный запрос к DeepSeek для проверки ключа и
 *               JSON-режима; требует DEEPSEEK API key в .env.
 *
 * Фильтры:
 *   --measure=ID[,ID...]  только указанные меры;
 *   --region=ID           только меры региона (по measure_scenarios.json);
 *   --limit=N             максимум мер за запуск.
 *
 * Режим без флагов равен --list. Процесс не поднимает Selenium-драйверы,
 * не скачивает документы и не меняет document_relevance. Реальная
 * LLM-сверка (RAG, утверждения, промпты, сравнение) подключается
 * на следующих этапах через LlmJobRunner и LlmJobHandlerInterface.
 */

use GispScraper\compare\llm\LlmClientFactory;
use GispScraper\compare\llm\LlmException;
use GispScraper\compare\llm\LlmInputHasher;
use GispScraper\compare\llm\LlmJobRepository;
use GispScraper\helpers\Logger;
use GispScraper\infrastructure\Config;
use GispScraper\relevance\repositories\LlmReadinessRepository;
use GispScraper\relevance\ScenarioMatcher;
use GuzzleHttp\Client;

mb_internal_encoding('UTF-8');
require __DIR__ . '/../vendor/autoload.php';

/**
 * Выводит справку по CLI.
 */
function printLlmCompareHelp(): void
{
    $lines = [
        'Использование: php bin/llm_compare.php [режим] [фильтры]',
        '',
        'Режимы:',
        '  --list      список мер с llmReady=true (по умолчанию)',
        '  --prepare   подготовить pending-задания llm_jobs для LLM-ready мер',
        '  --probe     проверить ключ DeepSeek одним минимальным запросом',
        '',
        'Фильтры:',
        '  --measure=ID[,ID...]  конкретные меры',
        '  --region=ID           меры региона из measure_scenarios.json',
        '  --limit=N             не более N мер',
        '',
        'Примеры:',
        '  php bin/llm_compare.php --list',
        '  php bin/llm_compare.php --list --measure=9114476',
        '  php bin/llm_compare.php --prepare --measure=9114476',
        '  php bin/llm_compare.php --probe',
    ];

    foreach ($lines as $line) {
        fwrite(STDOUT, $line . PHP_EOL);
    }
}

/**
 * Разбирает аргументы командной строки.
 *
 * @param string[] $argv
 * @return array{mode: string, measures: string[], region: ?string, limit: ?int}
 */
function parseLlmCompareArgs(array $argv): array
{
    $modesSeen = [];
    $mode = null;
    $measures = [];
    $region = null;
    $limit = null;

    $args = array_slice($argv, 1);
    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];

        if ($arg === '--help' || $arg === '-h') {
            printLlmCompareHelp();
            exit(0);
        }

        if (in_array($arg, ['--probe', '--list', '--prepare'], true)) {
            $mode = substr($arg, 2);
            $modesSeen[] = $mode;
            continue;
        }

        if (str_starts_with($arg, '--measure=')) {
            $value = substr($arg, strlen('--measure='));
            foreach (explode(',', $value) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $measures[] = $part;
                }
            }
            continue;
        }

        if (str_starts_with($arg, '--region=')) {
            $region = trim(substr($arg, strlen('--region=')));
            if ($region === '') {
                fwrite(STDERR, 'Пустое значение --region.' . PHP_EOL);
                exit(2);
            }
            continue;
        }

        if (str_starts_with($arg, '--limit=')) {
            $value = trim(substr($arg, strlen('--limit=')));
            if ($value === '' || !ctype_digit($value) || (int) $value < 1) {
                fwrite(STDERR, '--limit должен быть положительным целым числом.' . PHP_EOL);
                exit(2);
            }
            $limit = (int) $value;
            continue;
        }

        fwrite(STDERR, "Неизвестный аргумент: {$arg}" . PHP_EOL);
        fwrite(STDERR, 'Справка: php bin/llm_compare.php --help' . PHP_EOL);
        exit(2);
    }

    $uniqueModes = array_unique($modesSeen);
    if (count($uniqueModes) > 1) {
        fwrite(STDERR, 'Можно указать только один режим: --list, --prepare или --probe.' . PHP_EOL);
        exit(2);
    }

    return [
        'mode' => $mode ?? 'list',
        'measures' => array_values(array_unique($measures)),
        'region' => $region,
        'limit' => $limit,
    ];
}

$options = parseLlmCompareArgs($argv);

try {
    $config = new Config(require __DIR__ . '/../config/config.php');

    $db = new PDO(
        "mysql:host={$config['db']['host']};dbname={$config['db']['name']};charset=utf8mb4",
        $config['db']['user'],
        $config['db']['pass']
    );
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $httpClient = new Client();
    $clientFactory = new LlmClientFactory($config['llm'], $httpClient);

    if ($options['mode'] === 'probe') {
        $client = $clientFactory->create('compare');

        $messages = [
            ['role' => 'system', 'content' => 'Отвечай строго JSON без пояснений.'],
            ['role' => 'user', 'content' => 'Верни JSON {"ok": true}.'],
        ];

        $response = $client->chat($messages, [
            'max_tokens' => 32,
            'temperature' => 0,
            'thinking' => 'disabled',
            'json' => true,
        ]);

        Logger::log('DeepSeek probe: модель=' . $response->model
            . ', finish_reason=' . $response->finishReason);
        Logger::log('DeepSeek probe: ответ=' . $response->content);
        Logger::log(sprintf(
            'DeepSeek probe: токены prompt=%d, completion=%d, total=%d, cache_hit=%d',
            $response->usage->promptTokens,
            $response->usage->completionTokens,
            $response->usage->totalTokens,
            $response->usage->cachedTokens
        ));

        $decoded = json_decode(trim($response->content), true);
        if (!is_array($decoded)) {
            fwrite(STDERR, 'Ответ модели не является валидным JSON: проверьте ключ/модель и повторите.' . PHP_EOL);
            exit(1);
        }

        Logger::log('Проверка DeepSeek API пройдена.');
        exit(0);
    }

    $readinessRepository = new LlmReadinessRepository($db);
    $scenarioMatcher = new ScenarioMatcher($config['relevance']['scenarios_path']);

    $readyIds = $readinessRepository->getReadyMeasureIds();

    $regionIds = null;
    if ($options['region'] !== null) {
        $regionIds = $scenarioMatcher->getMeasureIdsForRegion((string) $options['region']);
    }

    $selected = $readyIds;
    if ($regionIds !== null) {
        $selected = array_values(array_intersect($selected, $regionIds));
    }
    if ($options['measures'] !== []) {
        $selected = array_values(array_intersect($selected, $options['measures']));
    }
    if ($options['limit'] !== null) {
        $selected = array_values(array_slice($selected, 0, $options['limit']));
    }

    if ($options['measures'] !== []) {
        $notReady = array_values(array_diff($options['measures'], $readyIds));
        if ($notReady !== []) {
            Logger::log('Пропущены (llmReady не true или проверка не выполнялась): ' . implode(', ', $notReady));
        }
        if ($regionIds !== null) {
            $notInRegion = array_values(array_diff($options['measures'], $regionIds));
            if ($notInRegion !== []) {
                Logger::log('Пропущены (не входят в регион ' . $options['region'] . '): ' . implode(', ', $notInRegion));
            }
        }
    }

    Logger::log('LLM-ready мер выбрано: ' . count($selected)
        . ($options['limit'] !== null ? ' (лимит ' . $options['limit'] . ')' : ''));

    if ($options['mode'] === 'list') {
        foreach ($selected as $measureId) {
            Logger::log('  LLM-ready: ' . $measureId);
        }
        if ($selected === []) {
            Logger::log('Нет мер с llmReady=true. Сначала выполните сбор и проверку актуальности.');
        }
        exit(0);
    }

    // Режим --prepare: создаём pending-задания по LLM-ready мерам.
    $profile = $clientFactory->profile('compare');
    $jobRepository = new LlmJobRepository($db);
    $promptVersion = 'stage1';

    $counts = [];
    foreach ($selected as $measureId) {
        $stmt = $db->prepare(
            'SELECT measure_id, title, purpose, requirements, required_docs, procedure_steps
             FROM measures WHERE measure_id = ?'
        );
        $stmt->execute([$measureId]);
        $measure = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($measure)) {
            Logger::log("Мера {$measureId}: нет строки в measures — пропуск.");
            continue;
        }

        $stmt = $db->prepare(
            'SELECT document_url, text_content FROM measure_texts
             WHERE measure_id = ? ORDER BY document_url'
        );
        $stmt->execute([$measureId]);
        $texts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($texts === []) {
            Logger::log("Мера {$measureId}: нет текстов в measure_texts — пропуск.");
            continue;
        }

        $inputHash = LlmInputHasher::forMeasure($measure, $texts, $profile, $promptVersion);
        $status = $jobRepository->prepare($measureId, 'compare', $inputHash);
        $counts[$status] = ($counts[$status] ?? 0) + 1;

        Logger::log(sprintf(
            'Мера %s: задание %s, текстов %d, hash %s',
            $measureId,
            $status,
            count($texts),
            substr($inputHash, 0, 12)
        ));
    }

    Logger::log('Задания compare: ' . json_encode($counts, JSON_UNESCAPED_UNICODE));
    Logger::log('Каркас: задания только подготовлены (pending/in_progress/done/error в llm_jobs). '
        . 'Реальная LLM-сверка будет подключена на следующих этапах.');
} catch (LlmException $e) {
    fwrite(STDERR, 'LLM-ошибка [' . $e->errorType . ']: ' . $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
