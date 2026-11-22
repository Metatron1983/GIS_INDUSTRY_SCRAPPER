<?php

namespace GispScraper\scrapers\legalreference\parsers\garant;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\scrapers\legalreference\parsers\garant\loaders\GarantPage;

/**
 * @file
 * Оркестратор сценария legal_act_online_update для правовой системы
 * Гарант.
 *
 * Тонкий класс: получает готовые зависимости через конструктор,
 * вызывает их по шагам, собирает DocumentRelevanceResult. Никакой
 * работы с Selenium, DOM, навигацией — всё это делегируется
 * четырём вспомогательным классам:
 *
 *   - GarantPage           — загрузка страниц и переходы;
 *   - GarantTitleParser    — дата редакции из шапки;
 *   - GarantStatusDetector — статус редакции;
 *   - GarantZoneReader     — сбор текста по страницам.
 *
 * Общий класс для сценариев Гаранта, работающих со страницей
 * онлайн-версии. Имя содержит систему и сценарий, чтобы в папке
 * parsers/garant/ было видно, какой файл за какой сценарий
 * отвечает.
 */
final class GarantOnlineUpdateParser implements ParserInterface
{
    /**
     * Selenium-обёртка над страницей Гаранта.
     * @var GarantPage
     */
    private GarantPage $page;

    /**
     * Парсер даты редакции.
     * @var GarantTitleParser
     */
    private GarantTitleParser $titleParser;

    /**
     * Определитель статуса редакции.
     * @var GarantStatusDetector
     */
    private GarantStatusDetector $statusDetector;

    /**
     * Сборщик текста документа.
     * @var GarantZoneReader
     */
    private GarantZoneReader $zoneReader;

    /**
     * Конструктор.
     *
     * @param GarantPage           $page           Selenium-обёртка страницы.
     * @param GarantTitleParser    $titleParser    Парсер даты редакции.
     * @param GarantStatusDetector $statusDetector Определитель статуса.
     * @param GarantZoneReader     $zoneReader     Сборщик текста.
     */
    public function __construct(
        GarantPage $page,
        GarantTitleParser $titleParser,
        GarantStatusDetector $statusDetector,
        GarantZoneReader $zoneReader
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
     * document_url — используется оно, иначе GISP_url. Поле
     * document_url нужно, когда ссылка из ГИСП ведёт не на саму
     * редакцию, а на карточку документа в правовой системе.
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

        $firstHtml = $this->page->open($url);
        if ($firstHtml === null) {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не удалось открыть страницу правовой системы'
            );
        }

        if (!$this->page->isFullAccess()) {
            $this->page->close();
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Документ не в полном доступе — требуется замена ссылки'
            );
        }

        $date = $this->titleParser->extract($firstHtml);

        [$status, $comment] = $this->statusDetector->detect($firstHtml);

        $text = $this->zoneReader->collect($this->page);

        $this->page->close();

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
