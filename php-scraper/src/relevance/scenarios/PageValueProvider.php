<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\relevance\services\RemoteFilesDateProvider;

/**
 * @file
 * Эталон значения для сценариев *_Link_DOC: страница сайта с файлами.
 *
 * Оборачивает подмодель B (RemoteFilesDateProvider::resolveFromOtherSite):
 * собирает файлы со страницы, скачивает, выбирает самый свежий,
 * кладёт в папку меры с приставкой current_ и пишет в other_sites_documents.
 *
 * Страница берётся из params.target_url; если параметр пуст или равен
 * 'GISP_url', используется сам GISP_url.
 */
final class PageValueProvider implements ValueProviderInterface
{
    /**
     * Поставщик файлов и значения со страницы сайта.
     * @var RemoteFilesDateProvider
     */
    private RemoteFilesDateProvider $remoteFilesDateProvider;

    /**
     * Конструктор.
     *
     * @param RemoteFilesDateProvider $remoteFilesDateProvider Поставщик B.
     */
    public function __construct(RemoteFilesDateProvider $remoteFilesDateProvider)
    {
        $this->remoteFilesDateProvider = $remoteFilesDateProvider;
    }

    /**
     * Собирает файлы с целевой страницы и возвращает лучшее значение.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $params = ScenarioParams::fromConfig($documentConfig);
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');

        $targetUrl = $params->getTargetUrl();
        if ($targetUrl === '' || $targetUrl === 'GISP_url') {
            $targetUrl = $gispUrl;
        }

        if ($targetUrl === '') {
            return $this->error('Не задан params.target_url — страница с актуальной версией');
        }

        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $fileNameBase = 'current_' . ($documentName !== '' ? $documentName : 'document');

        $result = $this->remoteFilesDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $targetUrl,
            $fileNameBase
        );

        if ($result->errorComment !== null) {
            return $this->error($result->errorComment, $result->filePath);
        }

        if ($result->date === null) {
            return $this->error('Дата с целевой страницы не получена — сравнивать не с чем', $result->filePath);
        }

        return [
            'value' => $result->date,
            'error' => null,
            'file_path' => $result->filePath,
            'text' => null,
            'source_url' => $result->filePath,
            'status' => null,
            'comment' => null,
        ];
    }

    /**
     * Ошибка поставщика.
     *
     * @param string      $message  Причина.
     * @param string|null $filePath Путь к файлу, если он есть.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    private function error(string $message, ?string $filePath = null): array
    {
        return [
            'value' => null,
            'error' => $message,
            'file_path' => $filePath,
            'text' => null,
            'source_url' => null,
            'status' => null,
            'comment' => null,
        ];
    }
}
