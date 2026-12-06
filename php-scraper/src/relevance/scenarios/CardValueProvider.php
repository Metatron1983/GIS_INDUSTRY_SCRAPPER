<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\core\DateExtractor;

/**
 * @file
 * Источник значения: документ карточки ГИСП.
 *
 * Значение берётся из cardDocument['extracted_date'] — его уже
 * определил модуль ГИСП (дата, номер редакции или номер документа).
 * Если значения нет, используется params.current_doc_date; его
 * формат приводится к дате тем же DateExtractor.
 *
 * Скачивание и разбор файла здесь не выполняются: файл ГИСП уже
 * скачан модулем gisp до проверки актуальности.
 */
final class CardValueProvider implements ValueProviderInterface
{
    /**
     * Извлекатель дат для разбора current_doc_date.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param DateExtractor $dateExtractor Извлекатель дат.
     */
    public function __construct(DateExtractor $dateExtractor)
    {
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Отдаёт значение из карточки документа.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $value = $cardDocument['extracted_date'] ?? null;
        $value = $value !== null ? trim((string) $value) : '';

        if ($value === '') {
            $params = ScenarioParams::fromConfig($documentConfig);
            $raw = $params->getCurrentDocDate();

            if ($raw !== null) {
                $date = $this->dateExtractor->extractFromText($raw);
                if ($date !== null) {
                    $value = $date;
                }
            }
        }

        if ($value === '') {
            return [
                'value' => null,
                'error' => 'Дата из файла ГИСП не извлечена — сравнивать не с чем',
                'file_path' => $cardDocument['file_path'] ?? null,
                'text' => null,
                'source_url' => null,
                'status' => null,
                'comment' => null,
            ];
        }

        return [
            'value' => $value,
            'error' => null,
            'file_path' => $cardDocument['file_path'] ?? null,
            'text' => null,
            'source_url' => null,
            'status' => null,
            'comment' => null,
        ];
    }
}
