<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\relevance\services\RemoteFilesDateProvider;

/**
 * @file
 * Источник значения для сценария legal_act_offline_update_Link.
 *
 * Оборачивает подмодель B (RemoteFilesDateProvider::resolve()):
 * загружает страницу, собирает ссылки на файлы, скачивает их и
 * выбирает самый свежий. В отличие от PageValueProvider пишет
 * сведения в documents и не добавляет приставку к имени файла —
 * именно так работал этот сценарий до перехода на общий поток.
 *
 * Страница: params.target_url, если задан и не равен 'GISP_url',
 * иначе сам GISP_url.
 */
final class PageSourceValueProvider implements ValueProviderInterface
{
    /**
     * Поставщик файлов и значения со страницы.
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
     * Собирает файлы со страницы и возвращает лучшее значение.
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

        $pageUrl = $params->getTargetUrl();
        if ($pageUrl === '' || $pageUrl === 'GISP_url') {
            $pageUrl = $gispUrl;
        }

        if ($pageUrl === '') {
            return $this->error('Не задан адрес страницы для поиска файлов');
        }

        $result = $this->remoteFilesDateProvider->resolve(
            $measureId,
            $documentConfig,
            $cardDocument,
            $pageUrl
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
     * @param string|null $filePath Путь к файлу.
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
