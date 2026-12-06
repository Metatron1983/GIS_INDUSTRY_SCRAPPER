<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;

/**
 * @file
 * Эталон значения из правовой системы (подмодель C).
 *
 * Оборачивает LegalSystemDateProvider: определяет систему по
 * params.document_url, открывает документ, получает дату редакции,
 * статус и текст. Файлы не скачиваются.
 */
final class LegalSystemValueProvider implements ValueProviderInterface
{
    /**
     * Поставщик даты и статуса из правовой системы.
     * @var LegalSystemDateProvider
     */
    private LegalSystemDateProvider $legalSystemDateProvider;

    /**
     * Конструктор.
     *
     * @param LegalSystemDateProvider $legalSystemDateProvider Поставщик C.
     */
    public function __construct(LegalSystemDateProvider $legalSystemDateProvider)
    {
        $this->legalSystemDateProvider = $legalSystemDateProvider;
    }

    /**
     * Возвращает значение, статус и текст эталона.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $result = $this->legalSystemDateProvider->resolve($measureId, $documentConfig, $cardDocument);

        if ($result->errorComment !== null) {
            return [
                'value' => null,
                'error' => $result->errorComment,
                'file_path' => null,
                'text' => null,
                'source_url' => null,
                'status' => null,
                'comment' => null,
            ];
        }

        return [
            'value' => $result->date,
            'error' => null,
            'file_path' => null,
            'text' => $result->textContent,
            'source_url' => $result->sourceUrl,
            'status' => $result->status,
            'comment' => $result->comment,
        ];
    }
}
