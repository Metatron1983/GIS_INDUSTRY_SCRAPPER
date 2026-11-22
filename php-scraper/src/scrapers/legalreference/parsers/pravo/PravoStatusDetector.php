<?php

namespace GispScraper\scrapers\legalreference\parsers\pravo;

/**
 * @file
 * Определение статуса редакции документа pravo.gov.ru.
 *
 * Строка редакции (span.dropdown-drop span.text) содержит одно из:
 *   «1. на 22.05.2019, исходная, актуальная»
 *   «2. на 15.03.2021, изменённая, актуальная»
 *   «1. на 22.05.2019, исходная, неактуальная»
 *
 * Проверка идёт по подстроке «актуальная» с учётом того, что
 * «неактуальная» содержит «актуальная» как подстроку. Поэтому
 * сначала проверяется «неактуальная» — если найдена, статус
 * «не актуален». Иначе, если найдена «актуальная», статус
 * «актуален». Если ни одного из двух слов нет — статус
 * «не актуален» (по согласованному правилу: если слова
 * «актуальная» нет, редакция не актуальна).
 *
 * Общий класс для всех сценариев pravo.gov.ru.
 */

use GispScraper\relevance\dto\DocumentRelevanceResult;

/**
 * Класс PravoStatusDetector — определение статуса редакции
 * документа pravo.gov.ru.
 */
final class PravoStatusDetector
{
    /**
     * Подстрока для распознавания недействующей редакции.
     * Проверяется первой, чтобы не спутать с «актуальная».
     */
    private const MARKER_OUTDATED = 'неактуальная';

    /**
     * Подстрока для распознавания действующей редакции.
     */
    private const MARKER_ACTUAL = 'актуальная';

    /**
     * Определяет статус редакции по строке редакции.
     *
     * @param string $revisionText Строка редакции со страницы
     *                             (например, «1. на 22.05.2019,
     *                             исходная, актуальная»).
     * @return array{0: string, 1: ?string} Пара [статус, комментарий].
     *         Статус — одна из констант DocumentRelevanceResult.
     *         Комментарий — null для актуальной редакции, строка
     *         для неактуальной.
     */
    public function detect(string $revisionText): array
    {
        $lower = mb_strtolower($revisionText);

        if (str_contains($lower, self::MARKER_OUTDATED)) {
            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                'Недействующая редакция документа',
            ];
        }

        if (str_contains($lower, self::MARKER_ACTUAL)) {
            return [
                DocumentRelevanceResult::STATUS_ACTUAL,
                null,
            ];
        }

        return [
            DocumentRelevanceResult::STATUS_OUTDATED,
            'Статус редакции не определён',
        ];
    }
}