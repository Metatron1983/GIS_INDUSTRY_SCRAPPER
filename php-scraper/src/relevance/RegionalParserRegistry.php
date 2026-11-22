<?php

namespace GispScraper\relevance;

use GispScraper\helpers\Logger;
use GispScraper\relevance\interfaces\ParserInterface;

/**
 * @file
 * Реестр региональных парсеров проверки актуальности.
 *
 * Назначение: ParserFactory работает на уровне сценариев (12 штук).
 * Региональные парсеры (сотни мини-скраперов внешних сайтов) не
 * должны разрастаться в match-ветках ParserFactory. Для них —
 * отдельный реестр по конфигу.
 *
 * Конфиг — php-файл, возвращающий массив вида:
 *
 *   [
 *       'Челябинская область' => [
 *           'other_act_offline_update_Link' => function (array $deps): ParserInterface {
 *               return new ChelyabinskOtherActLinkParser(...);
 *           },
 *       ],
 *   ]
 *
 * Ключ первого уровня — region_name (как в measure_scenarios.json).
 * Ключ второго уровня — scenario.
 * Значение — callable, принимающий массив зависимостей и возвращающий
 * ParserInterface.
 *
 * Если региональный парсер для пары (region, scenario) не найден —
 * метод getParser() возвращает null. ParserFactory в этом случае
 * либо падает с InvalidArgumentException, либо использует fallback
 * (решение — на стороне ParserFactory).
 *
 * Реестр не знает о конкретных парсерах. Он только хранит карту
 * фабрик и вызывает нужную.
 */
final class RegionalParserRegistry
{
    /**
     * Карта: [region][scenario] => callable.
     * @var array<string, array<string, callable>>
     */
    private array $map = [];

    /**
     * Конструктор.
     *
     * @param string $configPath Путь к php-файлу конфига региональных
     *                           парсеров. Файл должен возвращать массив
     *                           описанной выше структуры.
     */
    public function __construct(string $configPath)
    {
        $this->load($configPath);
    }

    /**
     * Загружает конфиг региональных парсеров.
     *
     * Если файл не найден или возвращает не массив — логирует и
     * оставляет карту пустой. Работа продолжается: ParserFactory
     * для региональных сценариев просто не найдёт парсер и упадёт
     * с InvalidArgumentException, как и раньше.
     *
     * @param string $configPath Путь к конфигу.
     * @return void
     */
    private function load(string $configPath): void
    {
        if (!file_exists($configPath)) {
            Logger::log(
                "RegionalParserRegistry: файл конфига не найден: {$configPath}"
            );
            return;
        }

        $config = require $configPath;

        if (!is_array($config)) {
            Logger::log(
                "RegionalParserRegistry: конфиг должен возвращать массив: {$configPath}"
            );
            return;
        }

        foreach ($config as $region => $scenarios) {
            if (!is_array($scenarios)) {
                continue;
            }
            foreach ($scenarios as $scenario => $factory) {
                if (!is_callable($factory)) {
                    Logger::log(
                        "RegionalParserRegistry: для региона '{$region}' и сценария '{$scenario}' значение не callable, пропуск"
                    );
                    continue;
                }
                $this->map[(string)$region][(string)$scenario] = $factory;
            }
        }
    }

    /**
     * Возвращает парсер для пары (регион, сценарий).
     *
     * @param string $region   Название региона (как в measure_scenarios.json).
     * @param string $scenario Имя сценария.
     * @param array  $deps     Массив зависимостей, который передаётся в
     *                         фабрику парсера. Состав зависимостей
     *                         определяет сам парсер.
     * @return ParserInterface|null Парсер или null, если для пары
     *                              (region, scenario) парсер не зарегистрирован.
     */
    public function getParser(string $region, string $scenario, array $deps = []): ?ParserInterface
    {
        $factory = $this->map[$region][$scenario] ?? null;

        if ($factory === null) {
            return null;
        }

        return $factory($deps);
    }

    /**
     * Проверяет, зарегистрирован ли парсер для пары (регион, сценарий).
     *
     * @param string $region   Название региона.
     * @param string $scenario Имя сценария.
     * @return bool
     */
    public function has(string $region, string $scenario): bool
    {
        return isset($this->map[$region][$scenario]);
    }
}
