<?php

namespace GispScraper\scrapers\generic\parsers\other_act_offline_update_link_doc;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioFlow;

/**
 * @file
 * Оркестратор сценария other_act_offline_update_Link_DOC.
 *
 * Сценарий: в карточке ГИСП документ оформлен прямой ссылкой на файл
 * на внешнем сайте, документ относится к категории «other_act».
 *
 * Класс — тонкая обёртка над общим потоком сценариев: значения
 * источника (файл по GISP_url) и эталона (страница сайта с файлами)
 * готовят поставщики, порядок шагов и сравнение — ScenarioFlow.
 * Правовая система в сценарии не используется, сравнение содержимого
 * не выполняется.
 *
 * @see ScenarioFlow
 */
final class OtherActOfflineUpdateLinkDocParser implements ParserInterface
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
     * Обрабатывает один документ сценария.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON.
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
