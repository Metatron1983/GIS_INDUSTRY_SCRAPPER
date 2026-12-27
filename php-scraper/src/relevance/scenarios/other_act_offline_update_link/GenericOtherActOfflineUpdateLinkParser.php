<?php

namespace GispScraper\relevance\scenarios\other_act_offline_update_link;

use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\ScenarioParams;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\PageTextExtractor;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\WebPageFetcher;
use RuntimeException;

/**
 * @file
 * Универсальный парсер сценария other_act_offline_update_Link.
 *
 * Поддерживает оба режима:
 *   is_doc=false — страница сама является контентом;
 *   is_doc=true  — на странице ищутся файлы.
 *
 * target_url может быть строкой или массивом страниц; target_words —
 * false, строкой или массивом фраз. Для JSON-only документа нет
 * GISP_url, поэтому fallback на него не выполняется.
 */
final class GenericOtherActOfflineUpdateLinkParser implements ParserInterface
{
    private WebPageFetcher $webPageFetcher;
    private PageTextExtractor $pageTextExtractor;
    private RelevanceResultBuilder $resultBuilder;
    private FileLinkCollector $fileLinkCollector;
    private FileDownloader $fileDownloader;
    private DocumentValidatorInterface $documentValidator;
    private FileDateResolver $fileDateResolver;
    private FileTextReaderInterface $fileTextReader;
    private string $tempPath;

    public function __construct(
        WebPageFetcher $webPageFetcher,
        PageTextExtractor $pageTextExtractor,
        RelevanceResultBuilder $resultBuilder,
        FileLinkCollector $fileLinkCollector,
        FileDownloader $fileDownloader,
        DocumentValidatorInterface $documentValidator,
        FileDateResolver $fileDateResolver,
        FileTextReaderInterface $fileTextReader,
        string $tempPath
    ) {
        $this->webPageFetcher = $webPageFetcher;
        $this->pageTextExtractor = $pageTextExtractor;
        $this->resultBuilder = $resultBuilder;
        $this->fileLinkCollector = $fileLinkCollector;
        $this->fileDownloader = $fileDownloader;
        $this->documentValidator = $documentValidator;
        $this->fileDateResolver = $fileDateResolver;
        $this->fileTextReader = $fileTextReader;
        $this->tempPath = rtrim($tempPath, '/');
    }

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
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не задан params.is_doc');
        }

        $pageUrls = $this->resolvePageUrls($documentConfig, $gispUrl);
        if ($pageUrls === []) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не задан адрес страницы');
        }

        if ($params->getIsDoc() === false) {
            return $this->parseContentMode($measureId, $documentConfig, $cardDocument, $pageUrls, $gispUrl, $scenario);
        }

        return $this->parseFileMode($measureId, $documentConfig, $cardDocument, $pageUrls, $gispUrl, $scenario);
    }

    /**
     * @param string[] $pageUrls
     */
    private function parseContentMode(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        array $pageUrls,
        string $gispUrl,
        string $scenario
    ): DocumentRelevanceResult {
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        if (!$this->isTargetWordsFalse($documentConfig)) {
            return $this->error(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Для is_doc=false параметр target_words должен быть false'
            );
        }

        $texts = [];
        foreach ($pageUrls as $pageUrl) {
            $html = $this->webPageFetcher->fetch($pageUrl);
            if ($html === null || trim($html) === '') {
                return $this->error($measureId, $documentName, $gispUrl, $scenario, "Не удалось загрузить страницу {$pageUrl}");
            }
            $text = $this->pageTextExtractor->extract($html);
            if ($text === '') {
                return $this->error($measureId, $documentName, $gispUrl, $scenario, "На странице {$pageUrl} не найден текст");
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
     * @param string[] $pageUrls
     */
    private function parseFileMode(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        array $pageUrls,
        string $gispUrl,
        string $scenario
    ): DocumentRelevanceResult {
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $targetWords = $this->targetWords($documentConfig);
        $fileUrls = [];

        foreach ($pageUrls as $pageUrl) {
            $html = $this->webPageFetcher->fetch($pageUrl);
            if ($html === null || trim($html) === '') {
                return $this->error($measureId, $documentName, $gispUrl, $scenario, "Не удалось загрузить страницу {$pageUrl}");
            }

            $variants = $targetWords === [] ? [false] : $targetWords;
            $pageFound = false;
            foreach ($variants as $variant) {
                try {
                    $urls = $this->fileLinkCollector->collect(
                        $html,
                        $pageUrl,
                        $variant === false ? false : $variant,
                        (string) ($cardDocument['full_title'] ?? ''),
                        $documentName
                    );
                    foreach ($urls as $url) {
                        $fileUrls[$url] = true;
                        $pageFound = true;
                    }
                } catch (RuntimeException $e) {
                    continue;
                }
            }

            if (!$pageFound) {
                return $this->error($measureId, $documentName, $gispUrl, $scenario, "На странице {$pageUrl} не найдены файлы");
            }
        }

        if ($fileUrls === []) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не найдены файлы для проверки');
        }

        $dir = $this->tempPath . '/' . preg_replace('/[^0-9A-Za-z_-]/', '_', $measureId);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, "Не удалось создать временную папку {$dir}");
        }

        $paths = [];
        $pathToUrl = [];
        foreach (array_keys($fileUrls) as $url) {
            $tmpPath = $dir . '/_download_' . md5($url) . '.tmp';
            $download = $this->fileDownloader->download($url, $tmpPath);
            if (!$download->success || $download->tempFilePath === null) {
                continue;
            }

            $extension = $this->documentValidator->detectExtension(
                $download->tempFilePath,
                $download->contentType
            );
            if ($extension === 'unknown') {
                $extension = 'bin';
            }

            $finalPath = $tmpPath . '.' . $extension;
            if (!@rename($tmpPath, $finalPath)) {
                continue;
            }

            $paths[] = $finalPath;
            $pathToUrl[$finalPath] = $url;
        }

        if ($paths === []) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не удалось скачать ни одного файла');
        }

        if (($documentConfig['json_only'] ?? false) === true) {
            $texts = [];
            $sourceUrl = null;
            foreach ($paths as $path) {
                $text = $this->fileTextReader->extract($path);
                if (trim($text) === '') {
                    continue;
                }
                if ($sourceUrl === null) {
                    $sourceUrl = $pathToUrl[$path] ?? null;
                }
                $texts[] = $text;
            }
            foreach ($paths as $path) {
                @unlink($path);
            }
            @rmdir($dir);

            if ($texts === [] || $sourceUrl === null) {
                return $this->error(
                    $measureId,
                    $documentName,
                    $gispUrl,
                    $scenario,
                    'Не удалось прочитать текст из найденных файлов'
                );
            }

            return $this->resultBuilder->buildActualWithoutComparison(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $sourceUrl,
                implode("\n\n", $texts),
                'Файл со страницы; сравнение с ГИСП не выполняется'
            );
        }

        $resolved = $this->fileDateResolver->resolve(
            $paths,
            [(string) ($cardDocument['full_title'] ?? ''), $documentName]
        );
        foreach ($paths as $path) {
            @unlink($path);
        }
        @rmdir($dir);

        if ($resolved === null) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не удалось извлечь значение из найденных файлов');
        }

        $url = $pathToUrl[$resolved['file_path']] ?? null;
        if ($url === null) {
            return $this->error($measureId, $documentName, $gispUrl, $scenario, 'Не удалось сопоставить выбранный файл с URL');
        }

        return $this->resultBuilder->buildWithStatus(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            null,
            (string) $resolved['date'],
            DocumentRelevanceResult::STATUS_ACTUAL,
            'Файл со страницы; сравнение с ГИСП не выполняется',
            $url,
            (string) ($resolved['text'] ?? '')
        );
    }

    private function resolvePageUrls(array $documentConfig, string $gispUrl): array
    {
        $params = ScenarioParams::fromConfig($documentConfig);
        $urls = $params->getTargetUrls();
        if ($urls === [] && trim($gispUrl) !== '') {
            $urls = [trim($gispUrl)];
        }

        return array_values(array_filter(array_map('trim', $urls), static fn (string $url): bool => $url !== ''));
    }

    private function isTargetWordsFalse(array $documentConfig): bool
    {
        $params = $documentConfig['params'] ?? [];
        $value = is_array($params) ? ($params['target_words'] ?? null) : null;

        return $value === null || $value === false || $value === '' || (is_string($value) && strtoupper(trim($value)) === 'FALSE');
    }

    /**
     * @return array<int, string|false>
     */
    private function targetWords(array $documentConfig): array
    {
        $params = $documentConfig['params'] ?? [];
        $value = is_array($params) ? ($params['target_words'] ?? null) : null;
        if ($value === false || $value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $result[] = $item;
                }
            }
            return $result;
        }
        $value = trim((string) $value);
        if ($value === '' || strtoupper($value) === 'FALSE') {
            return [];
        }

        return [$value];
    }

    private function error(
        string $measureId,
        string $documentName,
        string $gispUrl,
        string $scenario,
        string $message
    ): DocumentRelevanceResult {
        return $this->resultBuilder->buildError($measureId, $documentName, $gispUrl, $scenario, $message);
    }
}
