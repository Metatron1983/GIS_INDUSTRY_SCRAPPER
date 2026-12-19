<?php

namespace GispScraper\scrapers\gisp\services;

use GispScraper\helpers\UrlNormalizer;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\scrapers\gisp\interfaces\MeasureSaverInterface;

/**
 * @file
 * Сверка документов карточки ГИСП с measure_scenarios.json.
 *
 * Находит расхождения в обе стороны и возвращает документы, для
 * которых в JSON есть сценарий. Решение, какие из них скачивать,
 * принимает DownloadableLinksFilter.
 */
final class CardScenarioMatcher
{
    /**
     * Читатель measure_scenarios.json.
     * @var ScenarioMatcher
     */
    private ScenarioMatcher $scenarioMatcher;

    /**
     * Нормализатор URL.
     * @var UrlNormalizer
     */
    private UrlNormalizer $urlNormalizer;

    /**
     * Сохранение ошибок.
     * @var MeasureSaverInterface
     */
    private MeasureSaverInterface $saver;

    /**
     * Конструктор.
     *
     * @param ScenarioMatcher        $scenarioMatcher Читатель measure_scenarios.json.
     * @param UrlNormalizer          $urlNormalizer   Нормализатор URL.
     * @param MeasureSaverInterface  $saver           Сохранение ошибок.
     */
    public function __construct(
        ScenarioMatcher $scenarioMatcher,
        UrlNormalizer $urlNormalizer,
        MeasureSaverInterface $saver
    ) {
        $this->scenarioMatcher = $scenarioMatcher;
        $this->urlNormalizer = $urlNormalizer;
        $this->saver = $saver;
    }

    /**
     * Сопоставляет документы карточки с JSON.
     *
     * @param string $measureId ID меры.
     * @param array  $npaLinks  Ссылки из NpaParser.
     * @return array<int, array{link: array, scenario: string}>
     *         Документы, найденные в JSON.
     */
    public function match(string $measureId, array $npaLinks): array
    {
        $jsonDocuments = $this->scenarioMatcher->getDocuments($measureId);

        if (empty($jsonDocuments)) {
            $this->saver->saveError(
                $measureId,
                'measure_not_in_scenarios',
                'Мера отсутствует в measure_scenarios.json — сверка документов невозможна'
            );
            return [];
        }

        $jsonByUrl = [];
        foreach ($jsonDocuments as $doc) {
            $url = (string) ($doc['GISP_url'] ?? '');
            $key = $this->urlNormalizer->normalize($url);
            if ($key !== '') {
                $jsonByUrl[$key] = $doc;
            }
        }

        $cardUrls = [];
        foreach ($npaLinks as $link) {
            $url = (string) ($link['url'] ?? '');
            $key = $this->urlNormalizer->normalize($url);
            if ($key !== '') {
                $cardUrls[$key] = true;
            }
        }

        foreach ($jsonByUrl as $url => $doc) {
            if (!isset($cardUrls[$url])) {
                $scenario = (string) ($doc['scenario'] ?? '');
                $rawUrl = (string) ($doc['GISP_url'] ?? $url);
                $this->saver->saveError(
                    $measureId,
                    'json_only_document',
                    "Документ есть в measure_scenarios.json, но отсутствует в карточке ГИСП: {$rawUrl} (scenario={$scenario})"
                );
            }
        }

        $matches = [];
        foreach ($npaLinks as $link) {
            $url = (string) ($link['url'] ?? '');
            if ($url === '') {
                continue;
            }

            $normalizedUrl = $this->urlNormalizer->normalize($url);
            if ($normalizedUrl === '' || !isset($jsonByUrl[$normalizedUrl])) {
                $this->saver->saveError(
                    $measureId,
                    'card_only_document',
                    "Документ есть в карточке ГИСП, но отсутствует в measure_scenarios.json: {$url}"
                );
                continue;
            }

            $matches[] = [
                'link' => $link,
                'scenario' => (string) ($jsonByUrl[$normalizedUrl]['scenario'] ?? ''),
            ];
        }

        return $matches;
    }
}
