<?php

namespace GispScraper\relevance\interfaces;

/**
 * @file
 * Контракт фабрики одного сценария проверки актуальности.
 *
 * Фабрика собирает парсер сценария из готовых зависимостей и
 * возвращает его диспетчеру. Диспетчер не знает, из чего состоит
 * сценарий; фабрика не знает, какие ещё сценарии существуют.
 */

/**
 * Интерфейс ScenarioFactoryInterface — сборка парсера сценария.
 */
interface ScenarioFactoryInterface
{
    /**
     * Создаёт парсер сценария.
     *
     * @param array $documentConfig Конфиг документа из measure_scenarios.json.
     * @return ParserInterface Парсер сценария.
     */
    public function create(array $documentConfig = []): ParserInterface;
}
