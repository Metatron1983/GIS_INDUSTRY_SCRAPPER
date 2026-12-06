<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\core\DateExtractor;
use GispScraper\relevance\services\DirectFileDateProvider;

/**
 * @file
 * Источник значения для сценариев *_Link_DOC: файл по прямой ссылке GISP_url.
 *
 * Оборачивает подмодель B′ (DirectFileDateProvider::resolveGispFile):
 * скачивает файл, определяет значение, пишет сведения в documents.
 * Если значения нет, берётся params.current_doc_date.
 */
final class FileValueProvider implements ValueProviderInterface
{
    /**
     * Поставщик файла и значения по прямой ссылке.
     * @var DirectFileDateProvider
     */
    private DirectFileDateProvider $directFileDateProvider;

    /**
     * Извлекатель дат для разбора current_doc_date.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param DirectFileDateProvider $directFileDateProvider Поставщик B′.
     * @param DateExtractor          $dateExtractor          Извлекатель дат.
     */
    public function __construct(
        DirectFileDateProvider $directFileDateProvider,
        DateExtractor $dateExtractor
    ) {
        $this->directFileDateProvider = $directFileDateProvider;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Скачивает файл по GISP_url и возвращает его значение.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');

        $result = $this->directFileDateProvider->resolveGispFile(
            $measureId,
            $documentConfig,
            $cardDocument,
            $gispUrl
        );

        if ($result->errorComment !== null) {
            return $this->error($result->errorComment, $result->filePath);
        }

        $value = $result->date;
        if ($value === null) {
            $raw = ScenarioParams::fromConfig($documentConfig)->getCurrentDocDate();
            if ($raw !== null) {
                $value = $this->dateExtractor->extractFromText($raw);
            }
        }

        if ($value === null) {
            return $this->error('Дата из файла по GISP_url не извлечена — сравнивать не с чем', $result->filePath);
        }

        return [
            'value' => $value,
            'error' => null,
            'file_path' => $result->filePath,
            'text' => null,
            'source_url' => null,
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
    private function error(string $message, ?string $filePath): array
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
