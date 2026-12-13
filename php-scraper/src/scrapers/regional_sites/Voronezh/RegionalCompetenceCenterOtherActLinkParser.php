<?php

namespace GispScraper\scrapers\regional_sites\Voronezh;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioParams;
use GispScraper\relevance\services\PageTextExtractor;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\WebPageFetcher;

/**
 * @file
 * Региональный парсер сценария other_act_offline_update_Link
 * для сайта rck36.ru (Воронежская область).
 *
 * Организация: АНО «Региональный центр компетенций в сфере
 * производительности труда Воронежской области».
 *
 * Сейчас реализован режим «страница с контентом» (is_doc=false):
 * загружает одну или несколько страниц, извлекает текст, результат
 * получает статус «актуален» без сравнения с ГИСП.
 *
 * Файловый режим (is_doc=true) вынесен в фоновую задачу Ф11: нужен
 * пример страницы с файлами.
 */
final class RegionalCompetenceCenterOtherActLinkParser implements ParserInterface
{
    /**
     * Загрузчик HTML с fallback Guzzle → Selenium.
     * @var WebPageFetcher
     */
    private WebPageFetcher $webPageFetcher;

    /**
     * Извлекатель текста из HTML.
     * @var PageTextExtractor
     */
    private PageTextExtractor $pageTextExtractor;

    /**
     * Сборщик результата.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Конструктор.
     *
     * @param WebPageFetcher         $webPageFetcher    Загрузчик страниц.
     * @param PageTextExtractor      $pageTextExtractor Извлекатель текста.
     * @param RelevanceResultBuilder $resultBuilder     Сборщик результата.
     */
    public function __construct(
        WebPageFetcher $webPageFetcher,
        PageTextExtractor $pageTextExtractor,
        RelevanceResultBuilder $resultBuilder
    ) {
        $this->webPageFetcher = $webPageFetcher;
        $this->pageTextExtractor = $pageTextExtractor;
        $this->resultBuilder = $resultBuilder;
    }

    /**
     * Обрабатывает один документ сценария.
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
        $scenario = (string) ($documentConfig['scenario'] ?? '');
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $params = ScenarioParams::fromConfig($documentConfig);

        if ($params->getIsDoc() === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан params.is_doc: неясно, искать документ или брать контент страницы'
            );
        }

        if ($params->getIsDoc() === true) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Файловый режим сценария 10 вынесен в фоновую задачу Ф11'
            );
        }

        if (!$this->isTargetWordsFalse($documentConfig)) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Для is_doc=false параметр target_words должен быть FALSE'
            );
        }

        $pageUrls = $this->resolvePageUrls($documentConfig, $gispUrl);
        if ($pageUrls === []) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан адрес страницы с контентом'
            );
        }

        $texts = [];
        foreach ($pageUrls as $pageUrl) {
            $html = $this->webPageFetcher->fetch($pageUrl);
            if ($html === null || trim($html) === '') {
                return $this->resultBuilder->buildError(
                    $measureId,
                    $documentName,
                    $gispUrl,
                    $scenario,
                    "Не удалось загрузить страницу {$pageUrl}"
                );
            }

            $text = $this->pageTextExtractor->extract($html);
            if ($text === '') {
                return $this->resultBuilder->buildError(
                    $measureId,
                    $documentName,
                    $gispUrl,
                    $scenario,
                    "На странице {$pageUrl} не найден текст"
                );
            }

            $texts[] = $text;
        }

        $comment = 'Страница с контентом; сравнение с ГИСП не выполняется';
        if (count($pageUrls) > 1) {
            $comment .= '. Страницы: ' . implode(', ', $pageUrls);
        }

        return $this->resultBuilder->buildActualWithoutComparison(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $pageUrls[0],
            implode("\n\n", $texts),
            $comment
        );
    }

    /**
     * Проверяет, что target_words отсутствует или равен FALSE.
     *
     * @param array $documentConfig Конфиг документа.
     * @return bool
     */
    private function isTargetWordsFalse(array $documentConfig): bool
    {
        $params = $documentConfig['params'] ?? [];
        $value = is_array($params) ? ($params['target_words'] ?? null) : null;

        if ($value === null || $value === false) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        $value = trim($value);

        return $value === '' || strtoupper($value) === 'FALSE';
    }

    /**
     * Возвращает список страниц: target_url строкой или массивом,
     * иначе GISP_url.
     *
     * @param array  $documentConfig Конфиг документа.
     * @param string $gispUrl        Ссылка из карточки.
     * @return string[] Список URL.
     */
    private function resolvePageUrls(array $documentConfig, string $gispUrl): array
    {
        $params = $documentConfig['params'] ?? [];
        $target = is_array($params) ? ($params['target_url'] ?? '') : '';

        if (is_array($target)) {
            $urls = array_map(static fn ($url): string => trim((string) $url), $target);
            $urls = array_values(array_filter($urls, static fn (string $url): bool => $url !== ''));
        } else {
            $url = trim((string) $target);
            $urls = $url === '' || $url === 'GISP_url' ? [] : [$url];
        }

        if ($urls === []) {
            $gispUrl = trim($gispUrl);
            if ($gispUrl !== '') {
                $urls = [$gispUrl];
            }
        }

        return $urls;
    }
}
