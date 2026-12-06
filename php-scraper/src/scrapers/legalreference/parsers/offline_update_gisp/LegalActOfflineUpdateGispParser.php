<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_gisp;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioFlow;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_GISP.
 *
 * НПА размещён в хранилище ГИСП, эталон — правовая система по
 * params.document_url. Класс — тонкая обёртка над общим потоком:
 * значение источника готовит CardValueProvider (из карточки ГИСП),
 * эталон — LegalSystemValueProvider, порядок и сравнение — ScenarioFlow.
 *
 * @see ScenarioFlow
 */
final class LegalActOfflineUpdateGispParser implements ParserInterface
{
    /**
     * Общий поток сценария.
     * @var ScenarioFlow
     */
    private ScenarioFlow $flow;

    /**
     * Конструктор.
     *
     * @param ScenarioFlow $flow Поток сценария.
     */
    public function __construct(ScenarioFlow $flow)
    {
        $this->flow = $flow;
    }

    /**
     * Обрабатывает документ: значение из карточки ГИСП против правовой системы.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function parse(
        string $measureId,
        array $documentConfig,
        array $cardDocument
    ): DocumentRelevanceResult {
        return $this->flow->run($measureId, $documentConfig, $cardDocument);
    }
}
