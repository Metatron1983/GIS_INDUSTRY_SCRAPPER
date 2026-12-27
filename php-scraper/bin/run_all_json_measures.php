#!/usr/bin/env php
<?php

/**
 * @file
 * Прогон всех реальных мер, внесённых в measure_scenarios.json.
 *
 * Берёт меры из всех регионов JSON (обычные документы и JSON-only),
 * исключает примеры/заглушки и запускает полный цикл app.php.
 * Область региона отключается, чтобы обработать все регионы сразу.
 * CLEAN_START принудительно false: скрипт не удаляет существующие данные.
 */

$scenariosPath = __DIR__ . '/../config/measure_scenarios.json';
$raw = file_get_contents($scenariosPath);
if ($raw === false) {
    fwrite(STDERR, "Не удалось прочитать {$scenariosPath}\n");
    exit(1);
}

$data = json_decode($raw, true);
if (!is_array($data) || !isset($data['regions']) || !is_array($data['regions'])) {
    fwrite(STDERR, "Некорректный measure_scenarios.json\n");
    exit(1);
}

/** @var array<string, true> $ids */
$ids = [];
foreach ($data['regions'] as $region) {
    foreach (($region['measures'] ?? []) as $measure) {
        $id = trim((string) ($measure['measure_id'] ?? ''));
        if ($id !== '' && preg_match('/^\d+$/', $id) === 1) {
            $ids[$id] = true;
        }
    }
}

$measureIds = array_keys($ids);
if ($measureIds === []) {
    fwrite(STDERR, "В measure_scenarios.json нет реальных числовых мер\n");
    exit(1);
}

putenv('MODE=test');
putenv('REGION_ID=');
putenv('TEST_MEASURE_IDS=' . implode(',', $measureIds));
putenv('ONLY_ERRORS=false');
putenv('CLEAN_START=false');

fwrite(STDERR, 'Мер для прогона: ' . count($measureIds) . ' — ' . implode(',', $measureIds) . "\n");
fwrite(STDERR, "CLEAN_START=false (данные не удаляются)\n");

require __DIR__ . '/app.php';
