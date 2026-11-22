<?php

namespace GispScraper\relevance\interfaces;

/**
 * @file
 * Контракт фабрики парсеров проверки актуальности.
 *
 * Фабрика по имени сценария (например, FRP_online_update или
 * legal_act_online_update) возвращает соответствующий парсер,
 * реализующий ParserInterface. Это позволяет RelevanceChecker
 * не знать о конкретных классах парсеров — он работает только
 * с абстракцией.
 *
 * Если сценарий не поддерживается (парсер для него ещё не
 * реализован), фабрика обязана выбросить исключение с понятным
 * сообщением. Это сигнал, что сценарий заявлен в JSON, но код
 * для его обработки отсутствует.
 */

use InvalidArgumentException;

/**
 * Интерфейс ParserFactoryInterface — контракт для фабрик парсеров.
 */
interface ParserFactoryInterface
{
       /**
     * Создаёт парсер по имени сценария проверки актуальности.
     *
     * Второй аргумент — конфиг документа из measure_scenarios.json.
     * Он нужен сценариям, которые обслуживают несколько правовых
     * систем одновременно (например, legal_act_online_update для
     * Консультанта и Гаранта). По URL из конфига фабрика определяет
     * конкретную систему и собирает соответствующий парсер.
     *
     * Для сценариев, привязанных к одной системе, второй аргумент
     * можно не передавать — поведение остаётся прежним.
     *
     * @param string $scenario       Имя сценария (например, 'FRP_online_update').
     * @param array  $documentConfig Конфиг документа из measure_scenarios.json
     *                               (ключи: GISP_url, scenario, params).
     *                               Может быть пустым.
     * @return ParserInterface Парсер, умеющий обрабатывать этот сценарий.
     * @throws InvalidArgumentException Если сценарий не поддерживается
     *                                  (парсер для него не реализован).
     */
    public function create(string $scenario, array $documentConfig = []): ParserInterface;
}