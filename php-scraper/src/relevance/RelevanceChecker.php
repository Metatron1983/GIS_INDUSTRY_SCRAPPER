<?php

namespace GispScraper\relevance;

use GispScraper\helpers\UrlNormalizer;
use GispScraper\relevance\dto\RelevanceCheckResult;
use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use GispScraper\relevance\services\RelevanceAggregator;
use GispScraper\relevance\services\RelevanceDocumentProcessor;
use GispScraper\relevance\services\RelevanceEdgeCaseHandler;

/**
 * @file
 * Оркестратор проверки актуальности документов одной меры.
 *
 * Получает ID меры и документы из карточки, загружает документы из
 * measure_scenarios.json, обрабатывает краевые случаи, сверяет
 * карточку с JSON, обрабатывает документы и собирает итог.
 *
 * Публичный check() не меняется. Детали вынесены в:
 *   - RelevanceEdgeCaseHandler — пустой JSON и все untraceable_DOC;
 *   - RelevanceDocumentProcessor — обработка одного документа;
 *   - RelevanceAggregator — счётчики, тексты и итоговый DTO.
 */
final class RelevanceChecker
{
    /**
     * Матчер сценариев.
     * @var ScenarioMatcher
     */
    private ScenarioMatcher $scenarioMatcher;

    /**
     * Нормализатор URL.
     * @var UrlNormalizer
     */
    private UrlNormalizer $urlNormalizer;

    /**
     * Обработчик краевых случаев.
     * @var RelevanceEdgeCaseHandler
     */
    private RelevanceEdgeCaseHandler $edgeCaseHandler;

    /**
     * Агрегатор результатов.
     * @var RelevanceAggregator
     */
    private RelevanceAggregator $aggregator;

    /**
     * Конструктор.
     *
     * @param ScenarioMatcher             $scenarioMatcher     Матчер сценариев.
     * @param ParserFactoryInterface      $parserFactory       Фабрика парсеров.
     * @param DocumentRelevanceRepository $relevanceRepository Репозиторий document_relevance.
     * @param MeasureTextRepository       $textRepository      Репозиторий measure_texts.
     * @param UrlNormalizer               $urlNormalizer       Нормализатор URL.
     */
    public function __construct(
        ScenarioMatcher $scenarioMatcher,
        ParserFactoryInterface $parserFactory,
        DocumentRelevanceRepository $relevanceRepository,
        MeasureTextRepository $textRepository,
        UrlNormalizer $urlNormalizer,
    ) {
        $this->scenarioMatcher = $scenarioMatcher;
        $this->urlNormalizer = $urlNormalizer;
        $this->edgeCaseHandler = new RelevanceEdgeCaseHandler();
        $this->aggregator = new RelevanceAggregator(
            new RelevanceDocumentProcessor(
                $scenarioMatcher,
                $parserFactory,
                $relevanceRepository,
                $textRepository,
                $urlNormalizer
            )
        );
    }

    /**
     * Выполняет проверку актуальности всех документов одной меры.
     *
     * @param string $measureId     ID меры в ГИСП.
     * @param array  $cardDocuments Документы из карточки ГИСП.
     *                              Формат: [gisp_url => ['document_name' => ..., 'full_title' => ...], ...].
     * @return RelevanceCheckResult Итог проверки актуальности.
     */
    public function check(string $measureId, array $cardDocuments): RelevanceCheckResult
    {
        $jsonDocuments = $this->loadJsonDocuments($measureId);

        $edgeCase = $this->edgeCaseHandler->handle($measureId, $jsonDocuments);
        if ($edgeCase !== null) {
            return $edgeCase;
        }

        $normalizedCardDocuments = $this->urlNormalizer->buildMap($cardDocuments);
        $exceptions = $this->findCardOnlyDocuments($normalizedCardDocuments, $jsonDocuments);

        $processResult = $this->aggregator->aggregate(
            $measureId,
            $jsonDocuments,
            $normalizedCardDocuments,
            $exceptions,
        );

        return $this->aggregator->buildResult(
            $measureId,
            count($jsonDocuments),
            $processResult['aggregates'],
            $exceptions,
            $processResult['texts'],
        );
    }

    /**
     * Загружает документы из measure_scenarios.json через ScenarioMatcher.
     *
     * @param string $measureId ID меры в ГИСП.
     * @return array Список документов или пустой массив.
     */
    private function loadJsonDocuments(string $measureId): array
    {
        return $this->scenarioMatcher->getDocuments($measureId);
    }

    /**
     * Находит документы, которые есть в карточке ГИСП, но отсутствуют
     * в measure_scenarios.json.
     *
     * @param array $normalizedCardDocuments Документы карточки ГИСП.
     * @param array $jsonDocuments           Документы из JSON.
     * @return string[] Список исключений.
     */
    private function findCardOnlyDocuments(array $normalizedCardDocuments, array $jsonDocuments): array
    {
        $exceptions = [];

        $jsonUrls = [];
        foreach ($jsonDocuments as $doc) {
            $key = $this->urlNormalizer->normalize($doc['GISP_url'] ?? '');
            if ($key !== '') {
                $jsonUrls[$key] = true;
            }
        }

        foreach ($normalizedCardDocuments as $normalizedUrl => $cardDoc) {
            if (!isset($jsonUrls[$normalizedUrl])) {
                $exceptions[] = "Документ {$normalizedUrl} есть в карточке ГИСП, но отсутствует в measure_scenarios.json";
            }
        }

        return $exceptions;
    }
}
