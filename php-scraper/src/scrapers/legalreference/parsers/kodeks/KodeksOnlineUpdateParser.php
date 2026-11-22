<?php

namespace GispScraper\scrapers\legalreference\parsers\kodeks;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\scrapers\legalreference\parsers\kodeks\loaders\KodeksPage;

/**
 * @file
 * Оркестратор сценария legal_act_online_update для правовой системы
 * Кодекс (docs.cntd.ru).
 *
 * Тонкий класс: получает готовые зависимости через конструктор,
 * вызывает их по шагам, собирает DocumentRelevanceResult. Никакой
 * работы с Selenium, DOM, контейнерами — всё это делегируется
 * четырём вспомогательным классам:
 *
 *   - KodeksPage           — загрузка страницы, статус, контейнеры;
 *   - KodeksTitleParser    — дата документа;
 *   - KodeksStatusDetector — статус документа;
 *   - KodeksZoneReader     — сбор текста из контейнеров.
 *
 * Общий класс для сценариев Кодекса, работающих со страницей
 * онлайн-версии.
 */
final class KodeksOnlineUpdateParser implements ParserInterface
{
    /**
     * Selenium-обёртка над страницей Кодекса.
     * @var KodeksPage
     */
    private KodeksPage $page;

    /**
     * Парсер даты документа.
     * @var KodeksTitleParser
     */
    private KodeksTitleParser $titleParser;

    /**
     * Определитель статуса документа.
     * @var KodeksStatusDetector
     */
    private KodeksStatusDetector $statusDetector;

    /**
     * Сборщик текста документа.
     * @var KodeksZoneReader
     */
    private KodeksZoneReader $zoneReader;

    /**
     * Конструктор.
     *
     * @param KodeksPage           $page           Selenium-обёртка страницы.
     * @param KodeksTitleParser    $titleParser    Парсер даты документа.
     * @param KodeksStatusDetector $statusDetector Определитель статуса.
     * @param KodeksZoneReader     $zoneReader     Сборщик текста.
     */
    public function __construct(
        KodeksPage $page,
        KodeksTitleParser $titleParser,
        KodeksStatusDetector $statusDetector,
        KodeksZoneReader $zoneReader
    ) {
        $this->page = $page;
        $this->titleParser = $titleParser;
        $this->statusDetector = $statusDetector;
        $this->zoneReader = $zoneReader;
    }

    /**
     * Обрабатывает один документ сценария legal_act_online_update.
     *
     * URL для загрузки: если в конфигурации документа задано поле
     * document_url — используется оно, иначе GISP_url.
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
        $gispUrl = (string)($documentConfig['GISP_url'] ?? '');
        $scenario = (string)($documentConfig['scenario'] ?? 'legal_act_online_update');
        $documentName = (string)($cardDocument['document_name'] ?? '');

        $url = (string)($documentConfig['params']['document_url'] ?? '');
        if ($url === '') {
            $url = $gispUrl;
        }

        $html = $this->page->open($url);
        if ($html === null) {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не удалось открыть страницу правовой системы'
            );
        }

        $date = $this->titleParser->extract($html);

        $statusText = $this->page->getStatusText();
        [$status, $comment] = $this->statusDetector->detect($statusText);

        $text = $this->zoneReader->collect();

        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: null,
            dateFromTarget: $date,
            status: $status,
            sourceUrl: $url,
            comment: $comment,
            textContent: $text === '' ? null : $text,
        );
    }

    /**
     * Формирует результат со статусом «ошибка».
     *
     * @param string $measureId    ID меры.
     * @param string $documentName Название документа.
     * @param string $gispUrl      Ссылка на документ в ГИСП.
     * @param string $scenario     Имя сценария.
     * @param string $comment      Причина ошибки.
     * @return DocumentRelevanceResult Результат со статусом «ошибка».
     */
    private function errorResult(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        string $comment
    ): DocumentRelevanceResult {
        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: null,
            dateFromTarget: null,
            status: DocumentRelevanceResult::STATUS_ERROR,
            sourceUrl: null,
            comment: $comment,
            textContent: null,
        );
    }
}
