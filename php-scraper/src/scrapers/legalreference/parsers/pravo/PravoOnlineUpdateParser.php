<?php

namespace GispScraper\scrapers\legalreference\parsers\pravo;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\scrapers\legalreference\parsers\pravo\loaders\PravoPage;
use GispScraper\scrapers\legalreference\parsers\pravo\PravoTitleParser;
use GispScraper\scrapers\legalreference\parsers\pravo\PravoStatusDetector;

/**
 * @file
 * Оркестратор сценария legal_act_online_update для правовой системы
 * Фонда правовых актов pravo.gov.ru.
 *
 * Тонкий класс: получает готовые зависимости через конструктор,
 * вызывает их по шагам, собирает DocumentRelevanceResult. Никакой
 * работы с Selenium, DOM, iframe — всё делегируется трём
 * вспомогательным классам:
 *
 *   - PravoPage            — загрузка страницы, чтение строки
 *                            редакции, переключение в iframe,
 *                            чтение текста документа;
 *   - PravoTitleParser     — дата редакции из строки редакции;
 *   - PravoStatusDetector  — статус редакции по слову «актуальная».
 *
 * Логика:
 *   1. URL для загрузки: params.document_url, если задан, иначе
 *      GISP_url.
 *   2. page->open($url): читает строку редакции, переключается
 *      в iframe. Возвращает revisionText или null при ошибке.
 *   3. titleParser->extract($revisionText) → дата редакции (Y-m-d
 *      или null).
 *   4. statusDetector->detect($revisionText) → [статус, comment].
 *   5. page->getDocumentText() → текст документа из div.WordSection1
 *      внутри iframe.
 *   6. page->close() → возврат из iframe.
 *   7. Если текст null или пустой — errorResult (по правилу: пустой
 *      текст не должен маскироваться под «актуален»). Иначе DTO.
 *
 * Общий класс для сценариев pravo.gov.ru, работающих со страницей
 * онлайн-версии документа.
 */
final class PravoOnlineUpdateParser implements ParserInterface
{
    /**
     * Selenium-обёртка над страницей pravo.gov.ru.
     * @var PravoPage
     */
    private PravoPage $page;

    /**
     * Парсер даты редакции.
     * @var PravoTitleParser
     */
    private PravoTitleParser $titleParser;

    /**
     * Определитель статуса редакции.
     * @var PravoStatusDetector
     */
    private PravoStatusDetector $statusDetector;

    /**
     * Конструктор.
     *
     * @param PravoPage           $page           Selenium-обёртка страницы.
     * @param PravoTitleParser    $titleParser    Парсер даты редакции.
     * @param PravoStatusDetector $statusDetector Определитель статуса.
     */
    public function __construct(
        PravoPage $page,
        PravoTitleParser $titleParser,
        PravoStatusDetector $statusDetector
    ) {
        $this->page = $page;
        $this->titleParser = $titleParser;
        $this->statusDetector = $statusDetector;
    }

    /**
     * Обрабатывает один документ сценария legal_act_online_update
     * для правовой системы pravo.gov.ru.
     *
     * URL для загрузки: если в конфигурации документа задано поле
     * params.document_url — используется оно, иначе GISP_url.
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

        $revisionText = $this->page->open($url);
        if ($revisionText === null) {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не удалось открыть страницу правовой системы'
            );
        }

        $date = $this->titleParser->extract($revisionText);
        
        // Вызов детектора статуса
        [$status, $comment] = $this->statusDetector->detect($revisionText);

        $text = $this->page->getDocumentText();
        $this->page->close();

        if ($text === null || trim($text) === '') {
            return $this->errorResult(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Текст документа не извлечён из iframe'
            );
        }

        return new DocumentRelevanceResult(
            measureId: $measureId,
            documentName: $documentName,
            gispUrl: $gispUrl,
            scenario: $scenario,
            dateFromGisp: null,
            dateFromTarget: $date,
            status: $status, // Передача статуса в DTO
            sourceUrl: $url,
            comment: $comment, // Передача комментария (например, "Недействующая редакция") в DTO
            textContent: $text,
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