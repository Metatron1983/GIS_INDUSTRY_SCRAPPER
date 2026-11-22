<?php

namespace GispScraper\reports;

/**
 * @file
 * Генерирует рекомендации для пользователя на основе ошибок и расхождений.
 * 
 * Анализирует:
 * - ошибки мер (например, отсутствие раздела НПА, невалидные ссылки)
 * - расхождения из сравнения с LLM
 * 
 * Формирует читаемые текстовые рекомендации, которые включаются в отчёты.
 */

/**
 * Класс RecommendationEngine анализирует ошибки и генерирует рекомендации.
 */
class RecommendationEngine
{
    /**
     * Генерирует список рекомендаций на основе данных об ошибках и расхождениях.
     *
     * @param array $measureErrors Ошибки мер из таблицы measure_errors.
     * @param array $discrepancies Расхождения из таблицы comparison_results.
     * @return array Массив текстовых рекомендаций (строки).
     */
    public static function generate(array $measureErrors, array $discrepancies): array
    {
        $recommendations = [];

        // ----- Анализ ошибок мер -----
        foreach ($measureErrors as $e) {
            // Если отсутствует раздел НПА
            if ($e['error_type'] === 'no_npa_section') {
                $recommendations[] = "Для меры {$e['measure_id']} отсутствует раздел НПА. Проверьте страницу.";
            }
            // Если все ссылки в разделе НПА невалидны
            if ($e['error_type'] === 'no_valid_documents') {
                $recommendations[] = "Для меры {$e['measure_id']} все ссылки из раздела НПА не ведут к документам. Проверьте ссылки.";
            }
        }

        // ----- Анализ расхождений из сравнения -----
        foreach ($discrepancies as $d) {
            $disc = json_decode($d['discrepancies_json'], true);
            if (is_array($disc)) {
                foreach ($disc as $item) {
                    $description = $item['description'] ?? 'Неизвестное расхождение';
                    $fragment = $item['fragment'];
                    $recommendations[] = "Мера {$d['measure_id']}: {$description} (фрагмент: {$fragment})";
                }
            }
        }

        return $recommendations;
    }
}