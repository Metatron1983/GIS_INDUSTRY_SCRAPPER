<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_link_doc;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioFlow;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_Link_DOC.
 *
 * Значение источника — файл по прямой ссылке GISP_url (FileValueProvider),
 * эталон — правовая система или страница сайта (EtalonChoiceProvider),
 * порядок и сравнение — ScenarioFlow.
 *
 * @see ScenarioFlow
 */
final class LegalActOfflineUpdateLinkDocParser implements ParserInterface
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
     * Обрабатывает документ сценария.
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
