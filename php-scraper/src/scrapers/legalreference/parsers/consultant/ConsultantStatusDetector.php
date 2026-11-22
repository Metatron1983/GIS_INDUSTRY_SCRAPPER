<?php

namespace GispScraper\scrapers\legalreference\parsers\consultant;

use GispScraper\relevance\dto\DocumentRelevanceResult;

/**
 * @file
 * Определитель статуса редакции документа КонсультантПлюс.
 *
 * Различает три состояния страницы правовой системы:
 *   1. Действующая редакция — статус «актуален».
 *   2. Недействующая редакция — статус «не актуален», открыта
 *      устаревшая редакция, но документ в целом действует.
 *   3. Утратил силу — статус «не актуален», документ отменён.
 *
 * Признаки лежат в атрибутах блока div.fullText внешнего HTML:
 *   - title       — «Недействующая редакция», если открыта устаревшая
 *                   редакция.
 *   - data-title  — «утратил силу», если документ отменён.
 *
 * Общий класс для всех сценариев Консультанта: признаки одинаковы.
 */
final class ConsultantStatusDetector
{
    /**
     * Подстрока для определения открытия недействующей редакции
     * в атрибуте title блока div.fullText.
     */
    private const NON_ACTIVE_MARKER = 'Недействующая редакция';

    /**
     * Подстрока для определения утраты силы документа
     * в атрибуте data-title блока div.fullText.
     */
    private const LOST_FORCE_MARKER = 'утратил силу';

    /**
     * Определяет статус редакции по значениям атрибутов.
     *
     * Порядок проверки: сначала утрата силы (более сильный признак),
     * затем недействующая редакция. Если ни один признак не сработал —
     * действующая редакция.
     *
     * @param string|null $fullTextTitle     Значение атрибута title
     *                                       блока div.fullText.
     * @param string|null $fullTextDataTitle Значение атрибута data-title
     *                                       блока div.fullText.
     * @return array Массив из двух элементов:
     *               [0] — статус (см. константы DocumentRelevanceResult),
     *               [1] — комментарий (string|null).
     */
    public function detect(
        ?string $fullTextTitle,
        ?string $fullTextDataTitle
    ): array {
        $combined = trim((string)$fullTextTitle . ' ' . (string)$fullTextDataTitle);

        if (mb_stripos($combined, self::LOST_FORCE_MARKER) !== false) {
            $reason = trim((string)$fullTextTitle);
            if ($reason === '' || mb_stripos($reason, self::LOST_FORCE_MARKER) === false) {
                $reason = trim((string)$fullTextDataTitle);
            }
            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                $reason !== '' ? $reason : 'Документ утратил силу',
            ];
        }

        if (mb_stripos($combined, self::NON_ACTIVE_MARKER) !== false) {
            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                'Недействующая редакция документа',
            ];
        }

        return [DocumentRelevanceResult::STATUS_ACTUAL, null];
    }
}
