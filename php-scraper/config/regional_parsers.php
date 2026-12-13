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
 * Ключ второго уровня — scenario.
 * Значение — callable, принимающий массив зависимостей и возвращающий
 * ParserInterface.
 *
 * Реестр — класс GispScraper\relevance\RegionalParserRegistry.
 */

use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\PageTextExtractor;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\WebPageFetcher;
use GispScraper\scrapers\regional_sites\Voronezh\RegionalCompetenceCenterOtherActLinkParser;

return [
    'Воронежская область' => [
        'other_act_offline_update_Link' => static function (array $deps): ParserInterface {
            return new RegionalCompetenceCenterOtherActLinkParser(
                new WebPageFetcher($deps['httpClient'], $deps['pageLoader']),
                new PageTextExtractor(),
                new RelevanceResultBuilder()
            );
        },
    ],
];
