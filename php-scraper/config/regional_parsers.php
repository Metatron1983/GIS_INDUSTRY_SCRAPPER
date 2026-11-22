<?php

/**
 * @file
 * Конфиг региональных парсеров проверки актуальности.
 *
 * Формат:
 *
 *   [
 *       'Название региона' => [
 *           'имя_сценария' => function (array $deps): ParserInterface {
 *               return new SomeRegionalParser(...);
 *           },
 *       ],
 *   ]
 *
 * Ключ первого уровня — region_name (как в measure_scenarios.json).
 * Ключ второго уровня — scenario (например, 'other_act_offline_update_Link').
 * Значение — callable, принимающий массив зависимостей и возвращающий
 * ParserInterface.
 *
 * Пока пусто. Региональные парсеры будут добавляться по мере
 * реализации сценариев other_act_* и legal_act_offline_update_Link*
 * на внешних сайтах (см. 07_ТУДУ, раздел 7.4, реестр региональных
 * парсеров).
 *
 * Реестр — класс GispScraper\relevance\RegionalParserRegistry.
 */

return [];
