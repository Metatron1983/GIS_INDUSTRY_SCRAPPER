<?php

namespace GispScraper\relevance\services;

use GispScraper\relevance\dto\RelevanceCheckResult;

/**
 * @file
 * Краевые случаи проверки актуальности меры.
 *
 * Обрабатывает два случая, когда документы из JSON не требуют
 * обычной обработки:
 *   - JSON пуст (мера не найдена в measure_scenarios.json);
 *   - все документы имеют сценарий untraceable_DOC.
 *
 * Возвращает готовый RelevanceCheckResult или null, если краевого
 * случая нет.
 */
final class RelevanceEdgeCaseHandler
{
    /**
     * Имя сценария «неотслеживаемый документ».
     */
    private const SCENARIO_UNTRACEABLE = 'untraceable_DOC';

    /**
     * Проверяет краевые случаи и при срабатывании возвращает результат.
     *
     * @param string $measureId     ID меры.
     * @param array  $jsonDocuments Документы из JSON.
     * @return RelevanceCheckResult|null
     */
    public function handle(string $measureId, array $jsonDocuments): ?RelevanceCheckResult
    {
        if ($this->isJsonEmpty($jsonDocuments)) {
            return $this->buildEmptyJsonResult($measureId);
        }

        if ($this->isAllUntraceable($jsonDocuments)) {
            return $this->buildAllUntraceableResult($measureId, $jsonDocuments);
        }

        return null;
    }

    /**
     * Проверяет, пуст ли список документов из JSON.
     *
     * @param array $jsonDocuments Документы из JSON.
     * @return bool
     */
    private function isJsonEmpty(array $jsonDocuments): bool
    {
        return empty($jsonDocuments);
    }

    /**
     * Проверяет, все ли документы в JSON имеют сценарий untraceable_DOC.
     *
     * @param array $jsonDocuments Документы из JSON.
     * @return bool
     */
    private function isAllUntraceable(array $jsonDocuments): bool
    {
        foreach ($jsonDocuments as $doc) {
            if (($doc['scenario'] ?? '') !== self::SCENARIO_UNTRACEABLE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Строит результат для случая «JSON пуст».
     *
     * @param string $measureId ID меры.
     * @return RelevanceCheckResult
     */
    private function buildEmptyJsonResult(string $measureId): RelevanceCheckResult
    {
        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: 0,
            documentsChecked: 0,
            documentsActual: 0,
            documentsOutdated: 0,
            documentsErrors: 0,
            documentsSkipped: 0,
            documentsBacklog: 0,
            exceptions: [],
            llmReady: false,
            texts: [],
        );
    }

    /**
     * Строит результат для случая «все документы untraceable_DOC».
     *
     * @param string $measureId     ID меры.
     * @param array  $jsonDocuments Документы из JSON.
     * @return RelevanceCheckResult
     */
    private function buildAllUntraceableResult(string $measureId, array $jsonDocuments): RelevanceCheckResult
    {
        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: count($jsonDocuments),
            documentsChecked: 0,
            documentsActual: 0,
            documentsOutdated: 0,
            documentsErrors: 0,
            documentsSkipped: count($jsonDocuments),
            documentsBacklog: 0,
            exceptions: ['У меры отсутствуют документы для проверки (все untraceable_DOC)'],
            llmReady: false,
            texts: [],
        );
    }
}
