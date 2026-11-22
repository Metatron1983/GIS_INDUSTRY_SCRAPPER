<?php

namespace GispScraper\scrapers\legalreference\parsers\consultant;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\scrapers\legalreference\parsers\consultant\loaders\ConsultantPage;

/**
 * @file
 * Оркестратор сценария legal_act_online_update для правовой системы
 * КонсультантПлюс.
 *
 * Тонкий класс: получает готовые зависимости через конструктор,
 * вызывает их по шагам, собирает DocumentRelevanceResult. Никакой
 * работы с Selenium, DOM, зонами, атрибутами — всё это делегируется
 * четырём вспомогательным классам:
 *
 *   - ConsultantPage          — загрузка страницы и переключение в iframe;
 *   - ConsultantTitleParser   — дата редакции из <title>;
 *   - ConsultantStatusDetector — статус редакции;
 *   - ConsultantZoneReader    — сбор текста из зон.
 *
 * Общий класс для сценариев Консультанта, работающих со страницей
 * онлайн-версии. Имя содержит систему и сценарий, чтобы в папке
 * parsers/consultant/ было видно, какой файл за какой сценарий
 * отвечает.
 */
final class ConsultantOnlineUpdateParser implements ParserInterface
{
    /**
     * Selenium-обёртка над страницей Консультанта.
     * @var ConsultantPage
     */
    private ConsultantPage $page;

    /**
     * Парсер даты редакции из <title>.
     * @var ConsultantTitleParser
     */
    private ConsultantTitleParser $titleParser;

    /**
     * Определитель статуса редакции.
     * @var ConsultantStatusDetector
     */
    private ConsultantStatusDetector $statusDetector;

    /**
     * Сборщик текста документа из зон.
     * @var ConsultantZoneReader
     */
    private ConsultantZoneReader $zoneReader;

    /**
     * Конструктор.
     *
     * @param ConsultantPage           $page           Selenium-обёртка страницы.
     * @param ConsultantTitleParser    $titleParser    Парсер даты из <title>.
     * @param ConsultantStatusDetector $statusDetector Определитель статуса.
     * @param ConsultantZoneReader     $zoneReader     Сборщик текста.
     */
    public function __construct(
        ConsultantPage $page,
        ConsultantTitleParser $titleParser,
        ConsultantStatusDetector $statusDetector,
        ConsultantZoneReader $zoneReader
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

        $metadata = $this->page->open($url);
        if ($metadata === null) {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не удалось открыть страницу правовой системы'
            );
        }

        $date = $this->titleParser->extract((string)$metadata['title']);

        [$status, $comment] = $this->statusDetector->detect(
            $metadata['fullTextTitle'],
            $metadata['fullTextDataTitle']
        );

        $text = $this->zoneReader->collect();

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
