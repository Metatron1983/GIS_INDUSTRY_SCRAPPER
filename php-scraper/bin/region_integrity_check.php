#!/usr/bin/env php
<?php
// docker compose exec php-scraper php bin/region_integrity_check.php
/**
 * @file
 * Проверка целостности выбранного региона: ГИСП ↔ measure_scenarios.json.
 *
 * Сравнивает меры региона и документы их карточек с JSON. Ничего, кроме
 * таблицы integrity_errors, не изменяет. Требует REGION_ID в .env.
 */

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use GispScraper\helpers\Logger;
use GispScraper\relevance\repositories\IntegrityErrorRepository;
use GispScraper\scrapers\gisp\helpers\HtmlFetcher;
use GispScraper\scrapers\gisp\parsers\NpaParser;
use GispScraper\scrapers\gisp\services\MeasureFetcher;

mb_internal_encoding('UTF-8');

$app = (require __DIR__ . '/assemble.php')(false);

$config = $app['config'];
$db = $app['db'];
$urlNormalizer = $app['urlNormalizer'];
$driverHolder = $app['driverHolder'];

$regionId = $config->regionId();
if ($regionId === '') {
    Logger::log('REGION_ID не задан. Проверка целостности требует выбранный регион.');
    exit(1);
}

$errors = new IntegrityErrorRepository($db);
$errors->ensureTable();
$errors->clearRegion($regionId);

$scenariosPath = $config['relevance']['scenarios_path'];
if (!is_file($scenariosPath)) {
    $errors->save($regionId, '', 'invalid_json', null, null, "Файл сценариев не найден: {$scenariosPath}");
    Logger::log("Файл сценариев не найден: {$scenariosPath}");
    exit(1);
}

$json = file_get_contents($scenariosPath);
$data = $json === false ? null : json_decode($json, true);
if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
    $error = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'не удалось прочитать JSON';
    $errors->save($regionId, '', 'invalid_json', null, null, "Ошибка JSON: {$error}");
    Logger::log("Ошибка JSON: {$error}");
    exit(1);
}

if (!isset($data['regions']) || !is_array($data['regions'])) {
    $errors->save($regionId, '', 'invalid_json', null, null, 'Нет массива regions');
    Logger::log('Нет массива regions');
    exit(1);
}

$region = null;
$regionIdsSeen = [];
foreach ($data['regions'] as $candidate) {
    $candidateRegionId = (string) ($candidate['region_id'] ?? '');
    if ($candidateRegionId === '') {
        $errors->save($regionId, '', 'invalid_json', null, null, 'У региона отсутствует region_id');
    } elseif (isset($regionIdsSeen[$candidateRegionId])) {
        $errors->save($regionId, '', 'invalid_json', null, null, "Повторяется region_id: {$candidateRegionId}");
    } else {
        $regionIdsSeen[$candidateRegionId] = true;
    }

    if ($candidateRegionId === $regionId) {
        $region = $candidate;
    }
}

if ($region === null) {
    $errors->save($regionId, '', 'invalid_json', null, null, "Регион не найден в JSON: {$regionId}");
    Logger::log("Регион не найден в JSON: {$regionId}");
    exit(1);
}

$jsonIds = [];
$jsonDocsByMeasure = [];
$measureIdsSeen = [];
$knownScenarios = [
    'FRP_online_update',
    'FRP_offline_update_GISP',
    'FRP_offline_update_Link',
    'FRP_offline_update_Link_DOC',
    'legal_act_online_update',
    'legal_act_offline_update_GISP',
    'legal_act_offline_update_Link',
    'legal_act_offline_update_Link_DOC',
    'other_act_offline_update_GISP',
    'other_act_offline_update_Link',
    'other_act_offline_update_Link_DOC',
    'untraceable_DOC',
    'backlog_scenario_DOC',
];

foreach (($region['measures'] ?? []) as $measure) {
    $measureId = (string) ($measure['measure_id'] ?? '');
    if ($measureId === '') {
        $errors->save($regionId, '', 'invalid_json', null, null, 'У меры отсутствует measure_id');
        continue;
    }
    if (isset($measureIdsSeen[$measureId])) {
        $errors->save($regionId, $measureId, 'duplicate_measure', null, null, 'Мера повторяется в регионе');
    }
    $measureIdsSeen[$measureId] = true;
    $jsonIds[$measureId] = true;
    $jsonDocsByMeasure[$measureId] = [];

    $seenDocumentUrls = [];
    foreach (($measure['documents'] ?? []) as $doc) {
        $scenario = trim((string) ($doc['scenario'] ?? ''));
        if ($scenario === '') {
            $errors->save($regionId, $measureId, 'measure_without_scenario', null, null, 'У документа не указан сценарий');
        } elseif (!in_array($scenario, $knownScenarios, true)) {
            $errors->save($regionId, $measureId, 'unknown_scenario', null, null, "Неизвестный сценарий: {$scenario}");
        }

        $url = trim((string) ($doc['GISP_url'] ?? ''));
        $isJsonOnly = ($doc['json_only'] ?? false) === true;
        if ($isJsonOnly) {
            if ($url !== '') {
                $errors->save($regionId, $measureId, 'invalid_json', $url, null, 'JSON-only документ не должен содержать GISP_url');
            }
            if ($scenario !== 'other_act_offline_update_Link') {
                $errors->save($regionId, $measureId, 'invalid_json', null, null, "JSON-only документ поддерживает только other_act_offline_update_Link, получен {$scenario}");
            }
            continue;
        }
        if (array_key_exists('json_only', $doc) && !is_bool($doc['json_only'])) {
            $errors->save($regionId, $measureId, 'invalid_json', $url, null, 'Поле json_only должно быть булевым');
            continue;
        }
        if ($url === '') {
            $errors->save($regionId, $measureId, 'invalid_json', null, null, 'Пустой GISP_url');
            continue;
        }

        $normalized = $urlNormalizer->normalize($url);
        if ($normalized === '') {
            $errors->save($regionId, $measureId, 'invalid_json', $url, null, 'Не удалось нормализовать GISP_url');
            continue;
        }
        if (isset($seenDocumentUrls[$normalized])) {
            $errors->save($regionId, $measureId, 'duplicate_document', $url, null, 'Документ повторяется в JSON');
            continue;
        }
        $seenDocumentUrls[$normalized] = true;

        $jsonDocsByMeasure[$measureId][$normalized] = $doc;
    }
}

$htmlFetcher = new HtmlFetcher(
    $config['http'],
    $app['driverFactory'],
    $app['pageLoader']
);
$measureFetcher = new MeasureFetcher($htmlFetcher, $config);

$gispIds = [];
$page = 1;
while (true) {
    $list = $measureFetcher->getMeasureList($page);
    if (empty($list['items'])) {
        break;
    }
    foreach ($list['items'] as $item) {
        $gispIds[(string) $item['id']] = true;
    }
    $page++;
}

foreach (array_keys($gispIds) as $measureId) {
    if (!isset($jsonIds[$measureId])) {
        $errors->save($regionId, (string) $measureId, 'measure_missing_in_json', null, null, 'Мера есть в ГИСП, но отсутствует в JSON');
    }
}
foreach (array_keys($jsonIds) as $measureId) {
    if (!isset($gispIds[$measureId])) {
        $errors->save($regionId, (string) $measureId, 'measure_missing_in_gisp', null, null, 'Мера есть в JSON, но отсутствует в ГИСП');
    }
}

$npaParser = new NpaParser(
    $driverHolder,
    (string) $config['base_url'],
    (int) $config['selenium']['wait_timeout']
);
$driver = $driverHolder->getDriver();
$jsonOnlyScenarios = [
    'other_act_offline_update_Link',
];

foreach (array_keys($jsonIds) as $measureId) {
    $measureId = (string) $measureId;
    if (!isset($gispIds[$measureId])) {
        continue;
    }

    $driver->get($config['base_url'] . "/nmp/measure/{$measureId}");
    $driver->wait(10)->until(
        WebDriverExpectedCondition::presenceOfElementLocated(
            WebDriverBy::cssSelector('main.main')
        )
    );

    $npaData = $npaParser->parse();
    $cardDocs = [];
    foreach ($npaData['npa_links'] as $link) {
        $url = (string) ($link['url'] ?? '');
        $normalized = $urlNormalizer->normalize($url);
        if ($normalized === '') {
            continue;
        }
        $cardDocs[$normalized] = $link;
    }

    $jsonDocs = $jsonDocsByMeasure[$measureId] ?? [];

    foreach ($cardDocs as $normalized => $link) {
        if (!isset($jsonDocs[$normalized])) {
            $url = (string) ($link['url'] ?? '');
            $name = (string) (($link['full_title'] ?? '') ?: ($link['text'] ?? ''));
            $errors->save($regionId, $measureId, 'document_missing_in_json', $url, $name, 'Документ есть в карточке ГИСП, но отсутствует в JSON');
        }
    }

    foreach ($jsonDocs as $normalized => $doc) {
        if (isset($cardDocs[$normalized])) {
            continue;
        }
        if (!empty($doc['json_only']) && in_array((string) ($doc['scenario'] ?? ''), $jsonOnlyScenarios, true)) {
            continue;
        }

        $url = (string) ($doc['GISP_url'] ?? '');
        $errors->save($regionId, $measureId, 'document_missing_in_gisp', $url, null, 'Документ есть в JSON, но отсутствует в карточке ГИСП');
    }
}

$driverHolder->quit();

$stmt = $db->prepare('SELECT COUNT(*) FROM integrity_errors WHERE region_id = ?');
$stmt->execute([$regionId]);
$count = (int) $stmt->fetchColumn();
Logger::log("Проверка региона {$regionId} завершена. Ошибок: {$count}");
