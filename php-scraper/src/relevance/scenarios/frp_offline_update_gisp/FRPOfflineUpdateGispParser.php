<?php

namespace GispScraper\relevance\scenarios\frp_offline_update_gisp;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioFlow;

/**
 * @file
 * Оркестратор сценария FRP_offline_update_GISP.
 *
 * Документ ФРП размещён в хранилище ГИСП, эталон — файл по прямой
 * ссылке params.official_url. Класс — тонкая обёртка над общим
 * потоком: значение источника из карточки ГИСП (CardValueProvider),
 * эталон по прямой ссылке (DirectSiteValueProvider), порядок и
 * сравнение — ScenarioFlow.
 *
 * @see ScenarioFlow
 */
final class FRPOfflineUpdateGispParser implements ParserInterface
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
     * Обрабатывает документ: значение из карточки ГИСП против файла ФРП.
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
