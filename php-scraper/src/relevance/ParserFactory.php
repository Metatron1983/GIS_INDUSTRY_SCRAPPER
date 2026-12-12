<?php

namespace GispScraper\relevance;

use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use InvalidArgumentException;

/**
 * @file
 * Диспетчер сценариев проверки актуальности.
 *
 * По имени сценария находит его фабрику в готовой карте и возвращает
 * собранный парсер. Сборка каждого сценария живёт в отдельном классе
 * рядом с оркестратором: relevance/scenarios/<сценарий>/.
 *
 * Диспетчер не знает, из чего состоит сценарий, и не создаёт
 * провайдеров. Карту фабрик и массив зависимостей для региональных
 * парсеров собирает bin/assemble.php — композиционный корень.
 *
 * Сценарии без глобальной реализации ищутся в RegionalParserRegistry
 * по паре (регион, сценарий). Регион приходит в documentConfig
 * служебным ключом _region. Если парсер не найден — исключение
 * с понятным сообщением: сценарий заявлен в JSON, а кода нет.
 */
final class ParserFactory implements ParserFactoryInterface
{
    /**
     * Карта: имя сценария => фабрика сценария.
     * @var array<string, ScenarioFactoryInterface>
     */
    private array $scenarioFactories;

    /**
     * Реестр региональных парсеров.
     * @var RegionalParserRegistry
     */
    private RegionalParserRegistry $regionalParserRegistry;

    /**
     * Готовые зависимости для региональных парсеров.
     * @var array<string, mixed>
     */
    private array $regionalDependencies;

    /**
     * Конструктор.
     *
     * @param array<string, ScenarioFactoryInterface> $scenarioFactories        Карта фабрик.
     * @param RegionalParserRegistry                  $regionalParserRegistry   Реестр региональных парсеров.
     * @param array<string, mixed>                    $regionalDependencies     Зависимости региональных парсеров.
     */
    public function __construct(
        array $scenarioFactories,
        RegionalParserRegistry $regionalParserRegistry,
        array $regionalDependencies
    ) {
        $this->scenarioFactories = $scenarioFactories;
        $this->regionalParserRegistry = $regionalParserRegistry;
        $this->regionalDependencies = $regionalDependencies;
    }

    /**
     * Создаёт парсер по имени сценария проверки актуальности.
     *
     * @param string $scenario       Имя сценария.
     * @param array  $documentConfig Конфиг документа из measure_scenarios.json.
     * @return ParserInterface
     * @throws InvalidArgumentException Если сценарий не поддерживается.
     */
    public function create(string $scenario, array $documentConfig = []): ParserInterface
    {
        $factory = $this->scenarioFactories[$scenario] ?? null;
        if ($factory !== null) {
            return $factory->create($documentConfig);
        }

        return $this->createRegionalOrThrow($scenario, $documentConfig);
    }

    /**
     * Пытается создать региональный парсер.
     *
     * @param string $scenario       Имя сценария.
     * @param array  $documentConfig Конфиг документа.
     * @return ParserInterface
     * @throws InvalidArgumentException Если парсер не найден.
     */
    private function createRegionalOrThrow(string $scenario, array $documentConfig): ParserInterface
    {
        $region = (string) ($documentConfig['_region'] ?? '');

        if ($region !== '') {
            $regionalParser = $this->regionalParserRegistry->getParser(
                $region,
                $scenario,
                $this->regionalDependencies
            );
            if ($regionalParser !== null) {
                return $regionalParser;
            }
        }

        throw new InvalidArgumentException(
            "Сценарий '{$scenario}' не поддерживается. "
                . 'Парсер для него ещё не реализован.'
        );
    }
}
