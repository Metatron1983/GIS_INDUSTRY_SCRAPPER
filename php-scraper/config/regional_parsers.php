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

use GispScraper\helpers\FileDownloader;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\other_act_offline_update_link\GenericOtherActOfflineUpdateLinkParser;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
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
    'Алтайский край' => [
        'other_act_offline_update_Link' => static function (array $deps): ParserInterface {
            return new GenericOtherActOfflineUpdateLinkParser(
                new WebPageFetcher($deps['httpClient'], $deps['pageLoader']),
                new PageTextExtractor(),
                new RelevanceResultBuilder(),
                new FileLinkCollector($deps['dateExtractor']),
                $deps['fileDownloader'],
                $deps['documentValidator'],
                new FileDateResolver(
                    $deps['fileTextReader'],
                    $deps['dateExtractor'],
                    new DocumentValueResolver($deps['dateExtractor'])
                ),
                $deps['fileTextReader'],
                (string) $deps['tempPath']
            );
        },
    ],
];
