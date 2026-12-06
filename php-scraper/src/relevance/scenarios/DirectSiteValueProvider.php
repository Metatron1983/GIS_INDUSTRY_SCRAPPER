<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\relevance\services\DirectFileDateProvider;

/**
 * @file
 * Эталон значения по прямой ссылке на второй странице (подмодель B′).
 *
 * Оборачивает DirectFileDateProvider::resolveFromOtherSite(): файл
 * скачивается по прямой ссылке, сведения пишутся в other_sites_documents,
 * имя файла получает приставку, чтобы не затереть файл ГИСП.
 *
 * Параметры отличаются от сценария Link_DOC: адрес берётся из
 * указанного ключа params (например, official_url), приставка — своя
 * (например, frp_).
 */
final class DirectSiteValueProvider implements ValueProviderInterface
{
    /**
     * Поставщик файла и значения по прямой ссылке.
     * @var DirectFileDateProvider
     */
    private DirectFileDateProvider $directFileDateProvider;

    /**
     * Ключ params с адресом файла (official_url, target_url и т. п.).
     * @var string
     */
    private string $urlParam;

    /**
     * Приставка к имени файла в папке меры.
     * @var string
     */
    private string $filePrefix;

    /**
     * Конструктор.
     *
     * @param DirectFileDateProvider $directFileDateProvider Поставщик B′.
     * @param string                 $urlParam              Ключ params с адресом.
     * @param string                 $filePrefix            Приставка имени файла.
     */
    public function __construct(
        DirectFileDateProvider $directFileDateProvider,
        string $urlParam,
        string $filePrefix
    ) {
        $this->directFileDateProvider = $directFileDateProvider;
        $this->urlParam = $urlParam;
        $this->filePrefix = $filePrefix;
    }

    /**
     * Скачивает файл по адресу из params и возвращает его значение.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $params = $documentConfig['params'] ?? [];
        $url = is_array($params) ? trim((string) ($params[$this->urlParam] ?? '')) : '';

        if ($url === '') {
            return $this->error("Не задан params.{$this->urlParam} — ссылка на файл");
        }

        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $fileNameBase = $this->filePrefix . ($documentName !== '' ? $documentName : 'document');

        $result = $this->directFileDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $url,
            $fileNameBase
        );

        if ($result->errorComment !== null) {
            return $this->error($result->errorComment, $result->filePath);
        }

        if ($result->date === null) {
            return $this->error('Дата с сайта первоисточника не получена — сравнивать не с чем', $result->filePath);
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
