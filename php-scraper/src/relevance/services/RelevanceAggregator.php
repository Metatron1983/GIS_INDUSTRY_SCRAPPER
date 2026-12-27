<?php

namespace GispScraper\relevance\services;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\dto\RelevanceCheckResult;

/**
 * @file
 * Агрегация результатов проверки актуальности по документам меры.
 *
 * Обходит документы через RelevanceDocumentProcessor, считает
 * счётчики, собирает тексты для LLM и формирует итоговый DTO.
 */
final class RelevanceAggregator
{
    /**
     * Обработчик одного документа.
     * @var RelevanceDocumentProcessor
     */
    private RelevanceDocumentProcessor $documentProcessor;

    /**
     * Конструктор.
     *
     * @param RelevanceDocumentProcessor $documentProcessor Обработчик документа.
     */
    public function __construct(RelevanceDocumentProcessor $documentProcessor)
    {
        $this->documentProcessor = $documentProcessor;
    }

    /**
     * Обрабатывает все документы из JSON и агрегирует результаты.
     *
     * @param string   $measureId               ID меры.
     * @param array    $jsonDocuments           Документы из JSON.
     * @param array    $normalizedCardDocuments Документы карточки ГИСП.
     * @param string[] $exceptions              Массив исключений (по ссылке).
     * @return array{
     *     aggregates: array{checked: int, actual: int, outdated: int, errors: int, skipped: int, backlog: int},
     *     texts: array<string, string>
     * }
     */
    public function aggregate(
        string $measureId,
        array $jsonDocuments,
        array $normalizedCardDocuments,
        array &$exceptions,
    ): array {
        $aggregates = [
            'checked' => 0,
            'actual' => 0,
            'outdated' => 0,
            'errors' => 0,
            'skipped' => 0,
            'backlog' => 0,
        ];
        $texts = [];

        foreach ($jsonDocuments as $documentConfig) {
            $result = $this->documentProcessor->process($measureId, $documentConfig, $normalizedCardDocuments);
            $exceptions = array_merge($exceptions, $result['exceptions']);

            if ($result['backlog'] ?? false) {
                $aggregates['backlog']++;
                continue;
            }

            if ($result['skipped']) {
                $aggregates['skipped']++;
                continue;
            }

            if ($result['status'] === null) {
                $aggregates['errors']++;
                continue;
            }

            $aggregates['checked']++;

            switch ($result['status']) {
                case DocumentRelevanceResult::STATUS_ACTUAL:
                    $aggregates['actual']++;
                    if ($result['text'] !== null) {
                        $textKey = (string) ($result['text_key'] ?? $documentConfig['GISP_url'] ?? '');
                        if ($textKey !== '') {
                            $texts[$textKey] = $result['text'];
                        }
                    }
                    break;

                case DocumentRelevanceResult::STATUS_OUTDATED:
                    $aggregates['outdated']++;
                    break;

                default:
                    $aggregates['errors']++;
                    break;
            }
        }

        return [
            'aggregates' => $aggregates,
            'texts' => $texts,
        ];
    }

    /**
     * Собирает итоговый DTO и вычисляет llmReady.
     *
     * @param string   $measureId      ID меры.
     * @param int      $documentsTotal Всего документов в JSON.
     * @param array    $aggregates     Счётчики.
     * @param string[] $exceptions     Исключения.
     * @param array    $texts          Тексты для LLM.
     * @return RelevanceCheckResult
     */
    public function buildResult(
        string $measureId,
        int $documentsTotal,
        array $aggregates,
        array $exceptions,
        array $texts,
    ): RelevanceCheckResult {
        $llmReady = $aggregates['checked'] > 0
            && $aggregates['errors'] === 0
            && $aggregates['outdated'] === 0
            && $aggregates['backlog'] === 0
            && !empty($texts)
            && empty($exceptions);

        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: $documentsTotal,
            documentsChecked: $aggregates['checked'],
            documentsActual: $aggregates['actual'],
            documentsOutdated: $aggregates['outdated'],
            documentsErrors: $aggregates['errors'],
            documentsSkipped: $aggregates['skipped'],
            documentsBacklog: $aggregates['backlog'],
            exceptions: $exceptions,
            llmReady: $llmReady,
            texts: $llmReady ? $texts : [],
        );
    }
}
