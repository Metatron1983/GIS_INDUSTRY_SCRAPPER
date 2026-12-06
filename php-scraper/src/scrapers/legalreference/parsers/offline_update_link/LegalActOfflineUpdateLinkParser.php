<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_link;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioFlow;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_Link.
 *
 * Значение источника — файл со страницы внешнего сайта (PageSourceValueProvider),
 * эталон — правовая система по params.document_url (LegalSystemValueProvider),
 * порядок и сравнение — ScenarioFlow.
 *
 * @see ScenarioFlow
 */
final class LegalActOfflineUpdateLinkParser implements ParserInterface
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
     * Обрабатывает документ: файл со страницы против правовой системы.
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
