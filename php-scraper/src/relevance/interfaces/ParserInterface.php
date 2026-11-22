<?php

namespace GispScraper\relevance\interfaces;

use GispScraper\relevance\dto\DocumentRelevanceResult;

/**
 * @file
 * Контракт парсера проверки актуальности одного документа.
 *
 * Каждый сценарий проверки актуальности реализуется отдельным
 * классом-парсером (например, FRPOnlineUpdateParser для сценария
 * FRP_online_update). Парсер получает данные документа из JSON
 * (measure_scenarios.json), данные этого же документа из карточки
 * меры в ГИСП и возвращает результат проверки в виде DTO
 * DocumentRelevanceResult.
 *
 * Парсер не пишет в БД — он только выполняет проверку и возвращает
 * результат. Сохранение выполняет RelevanceChecker через репозитории.
 */

/**
 * Интерфейс ParserInterface — контракт для всех парсеров проверки
 * актуальности.
 *
 * Реализации этого интерфейса обязаны корректно обрабатывать ошибки
 * (сетевые, парсинга, извлечения данных) и возвращать DTO с
 * соответствующим статусом (STATUS_ERROR), не выбрасывая исключения
 * наружу. Исключения допустимы только в случаях, когда обработка
 * документа в принципе невозможна (например, при получении
 * некорректных входных данных).
 */
interface ParserInterface
{
    /**
     * Обрабатывает один документ и возвращает результат проверки.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из measure_scenarios.json
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные этого же документа из карточки
     *                               меры в ГИСП (ключи: document_name,
     *                               full_title и другие). Может быть пустым
     *                               массивом, если документ не найден в
     *                               карточке (для сценариев, где это
     *                               допустимо, например untraceable_DOC).
     * @return DocumentRelevanceResult Результат проверки документа.
     */
    public function parse(string $measureId, array $documentConfig, array $cardDocument): DocumentRelevanceResult;
}