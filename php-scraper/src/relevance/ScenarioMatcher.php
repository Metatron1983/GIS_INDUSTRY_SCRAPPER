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
 */
class ScenarioMatcher
{
    /**
     * @var array Карта мер: measure_id => массив документов
     */
    private static $measuresMap = [];

    /**
     * @var array Карта регионов: measure_id => region_name
     */
    private static $regionsMap = [];

    /**
     * @var bool Флаг, что JSON уже загружен
     */
    private static $loaded = false;

    /**
     * @var string Путь к файлу сценариев
     */
    private $scenariosPath;

    /**
     * Конструктор.
     *
     * @param string $scenariosPath Путь к JSON-файлу сценариев
     */
    public function __construct($scenariosPath)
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
    private function loadScenarios()
    {
        if (self::$loaded) {
            return;
        }

        if (!file_exists($this->scenariosPath)) {
            Logger::log("Файл сценариев не найден: {$this->scenariosPath}");
            self::$loaded = true;
            return;
        }

        $json = file_get_contents($this->scenariosPath);
        if ($json === false) {
            Logger::log("Не удалось прочитать файл сценариев: {$this->scenariosPath}");
            self::$loaded = true;
            return;
        }

        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::log("Ошибка парсинга JSON: " . json_last_error_msg());
            self::$loaded = true;
            return;
        }

        if (!isset($data['regions']) || !is_array($data['regions'])) {
            Logger::log("В файле сценариев отсутствует ключ 'regions' или он не является массивом.");
            self::$loaded = true;
            return;
        }

        foreach ($data['regions'] as $region) {
            if (!isset($region['measures']) || !is_array($region['measures'])) {
                continue;
            }

            $regionName = (string)($region['region_name'] ?? '');

            foreach ($region['measures'] as $measure) {
                if (!isset($measure['measure_id'])) {
                    continue;
                }

                $measureId = (string) $measure['measure_id'];
                $documents = $measure['documents'] ?? [];

                if (!is_array($documents)) {
                    $documents = [];
                }

                self::$measuresMap[$measureId] = $documents;

                if ($regionName !== '') {
                    self::$regionsMap[$measureId] = $regionName;
                }
            }
        }

        self::$loaded = true;
    }

    /**
     * Возвращает массив документов для указанной меры.
     * Если мера не найдена – логирует ошибку и возвращает пустой массив.
     *
     * @param string $measureId ID меры
     *
     * @return array Массив документов (каждый с ключами GISP_url, scenario, params)
     */
    public function getDocuments($measureId)
    {
        $measureId = (string) $measureId;

        if (!isset(self::$measuresMap[$measureId])) {
            Logger::log("Мера с ID {$measureId} не найдена в файле measure_scenarios.json");
            return [];
        }

        return self::$measuresMap[$measureId];
    }

    /**
     * Проверяет, существует ли мера в файле сценариев.
     *
     * @param string $measureId ID меры
     *
     * @return bool
     */
    public function hasMeasure($measureId)
    {
        return isset(self::$measuresMap[(string) $measureId]);
    }

    /**
     * Возвращает название региона для указанной меры.
     * Если мера не найдена или регион не задан — возвращает null.
     *
     * @param string $measureId ID меры
     *
     * @return string|null Название региона или null
     */
    public function getRegion($measureId): ?string
    {
        $measureId = (string) $measureId;

        return self::$regionsMap[$measureId] ?? null;
    }

    /**
     * Возвращает все ID мер, загруженных из файла (для отладки).
     *
     * @return array
     */
    public function getAllMeasureIds()
    {
        return array_keys(self::$measuresMap);
    }
}
