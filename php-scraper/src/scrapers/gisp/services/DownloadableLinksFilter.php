<?php

namespace GispScraper\scrapers\gisp\services;

/**
 * @file
 * Фильтр документов, которые нужно скачивать.
 *
 * Принимает результат сверки CardScenarioMatcher и оставляет только
 * сценарии, для которых файл существует в ГИСП и должен скачиваться.
 */
final class DownloadableLinksFilter
{
    /**
     * Сценарии, для которых выполняется скачивание файла.
     * @var string[]
     */
    private const DOWNLOADABLE_SCENARIOS = [
        'FRP_online_update',
        'FRP_offline_update_GISP',
        'legal_act_offline_update_GISP',
        'other_act_offline_update_GISP',
    ];

    /**
     * Сценарии, которые пропускаются без скачивания.
     * @var string[]
     */
    private const SKIPPED_SCENARIOS = [
        'untraceable_DOC',
        'backlog_scenario_DOC',
    ];

    /**
     * Оставляет только скачиваемые документы.
     *
     * @param array<int, array{link: array, scenario: string}> $matches
     *        Результат CardScenarioMatcher.
     * @return array<int, array> Список ссылок для скачивания.
     */
    public function filter(array $matches): array
    {
        $result = [];

        foreach ($matches as $match) {
            $scenario = (string) ($match['scenario'] ?? '');

            if (in_array($scenario, self::SKIPPED_SCENARIOS, true)) {
                continue;
            }

            if (!in_array($scenario, self::DOWNLOADABLE_SCENARIOS, true)) {
                continue;
            }

            $result[] = $match['link'];
        }

        return $result;
    }
}
