<?php

namespace GispScraper\relevance;

/**
 * @file
 * Содержит класс ScenarioMatcher для сопоставления меры с её сценариями проверки актуальности.
 */

use GispScraper\helpers\Logger;

/**
 * Класс ScenarioMatcher отвечает за чтение конфигурационного файла measure_scenarios.json
 * и предоставление информации о сценариях для конкретной меры.
 * Загружает JSON, строит карту мер и позволяет получить список документов по ID меры.
 *
 * Состояние хранится в экземпляре, а не в статических свойствах: разные
 * экземпляры с разными файлами не влияют друг на друга, а тесты и
 * региональные прогоны не зависят от порядка вызовов.
 */
class ScenarioMatcher
{
    /**
     * @var array Карта мер: measure_id => массив документов
     */
    private array $measuresMap = [];

    /**
     * @var array Карта регионов: measure_id => region_name
     */
    private array $regionsMap = [];

    /**
     * @var string Путь к файлу сценариев
     */
    private string $scenariosPath;

    /**
     * Конструктор.
     *
     * @param string $scenariosPath Путь к JSON-файлу сценариев
     */
    public function __construct(string $scenariosPath)
    {
        $this->scenariosPath = $scenariosPath;
        $this->loadScenarios();
    }

    /**
     * Загружает JSON-файл и строит карту мер.
     * В случае ошибок логирует их через Logger и не прерывает выполнение.
     *
     * @return void
     */
    private function loadScenarios(): void
    {
        if (!file_exists($this->scenariosPath)) {
            Logger::log("Файл сценариев не найден: {$this->scenariosPath}");
            return;
        }

        $json = file_get_contents($this->scenariosPath);
        if ($json === false) {
            Logger::log("Не удалось прочитать файл сценариев: {$this->scenariosPath}");
            return;
        }

        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::log("Ошибка парсинга JSON: " . json_last_error_msg());
            return;
        }

        if (!isset($data['regions']) || !is_array($data['regions'])) {
            Logger::log("В файле сценариев отсутствует ключ 'regions' или он не является массивом.");
            return;
        }

        foreach ($data['regions'] as $region) {
            if (!isset($region['measures']) || !is_array($region['measures'])) {
                continue;
            }

            $regionName = (string) ($region['region_name'] ?? '');

            foreach ($region['measures'] as $measure) {
                if (!isset($measure['measure_id'])) {
                    continue;
                }

                $measureId = (string) $measure['measure_id'];
                $documents = $measure['documents'] ?? [];

                if (!is_array($documents)) {
                    $documents = [];
                }

                $this->measuresMap[$measureId] = $documents;

                if ($regionName !== '') {
                    $this->regionsMap[$measureId] = $regionName;
                }
            }
        }
    }

    /**
     * Возвращает массив документов для указанной меры.
     * Если мера не найдена – логирует ошибку и возвращает пустой массив.
     *
     * @param string $measureId ID меры
     *
     * @return array Массив документов (каждый с ключами GISP_url, scenario, params)
     */
    public function getDocuments(string $measureId): array
    {
        if (!isset($this->measuresMap[$measureId])) {
            Logger::log("Мера с ID {$measureId} не найдена в файле measure_scenarios.json");
            return [];
        }

        return $this->measuresMap[$measureId];
    }

    /**
     * Проверяет, существует ли мера в файле сценариев.
     *
     * @param string $measureId ID меры
     *
     * @return bool
     */
    public function hasMeasure(string $measureId): bool
    {
        return isset($this->measuresMap[$measureId]);
    }

    /**
     * Возвращает название региона для указанной меры.
     * Если мера не найдена или регион не задан — возвращает null.
     *
     * @param string $measureId ID меры
     *
     * @return string|null Название региона или null
     */
    public function getRegion(string $measureId): ?string
    {
        return $this->regionsMap[$measureId] ?? null;
    }

    /**
     * Возвращает все ID мер, загруженных из файла (для отладки).
     *
     * @return array
     */
    public function getAllMeasureIds(): array
    {
        return array_keys($this->measuresMap);
    }
}
