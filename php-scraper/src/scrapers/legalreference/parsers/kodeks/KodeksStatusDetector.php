<?php

namespace GispScraper\scrapers\legalreference\parsers\kodeks;

use GispScraper\relevance\dto\DocumentRelevanceResult;

/**
 * @file
 * Определитель статуса документа Кодекса (docs.cntd.ru).
 *
 * Статус берётся из div.document-top-status_tx — текст «Действующий»
 * или иной. Если элемент не найден, статус считается «актуален»
 * по умолчанию (документ открылся, ошибки нет).
 *
 * Общий класс для всех сценариев Кодекса.
 */
final class KodeksStatusDetector
{
    /**
     * Подстрока, обозначающая действующий документ.
     */
    private const ACTIVE_MARKER = 'действующий';

    /**
     * Подстрока, обозначающая утрату силы.
     */
    private const LOST_FORCE_MARKER = 'утратил силу';

    /**
     * Подстрока, обозначающая недействующий документ.
     */
    private const NON_ACTIVE_MARKER = 'недействующий';

    /**
     * Определяет статус документа по тексту статуса.
     *
     * @param string $statusText Текст из div.document-top-status_tx.
     * @return array Массив из двух элементов:
     *               [0] — статус (см. константы DocumentRelevanceResult),
     *               [1] — комментарий (string|null).
     */
    public function detect(string $statusText): array
    {
        $normalized = mb_strtolower(trim($statusText));

        if ($normalized === '') {
            return [DocumentRelevanceResult::STATUS_ACTUAL, null];
        }

        if (mb_stripos($normalized, self::LOST_FORCE_MARKER) !== false) {
            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                'Документ утратил силу',
            ];
        }

        if (mb_stripos($normalized, self::NON_ACTIVE_MARKER) !== false) {
            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                'Недействующий документ',
            ];
        }

        if (mb_stripos($normalized, self::ACTIVE_MARKER) !== false) {
            return [DocumentRelevanceResult::STATUS_ACTUAL, null];
        }

        return [DocumentRelevanceResult::STATUS_ACTUAL, null];
    }
}
