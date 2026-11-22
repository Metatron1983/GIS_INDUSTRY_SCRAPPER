<?php

namespace GispScraper\scrapers\legalreference\parsers\consultant;

use GispScraper\core\DateExtractor;
use GispScraper\helpers\Logger;

/**
 * @file
 * Парсер даты редакции документа КонсультантПлюс.
 *
 * Извлекает дату актуальной редакции из строки <title> страницы
 * Консультанта. Формат заголовка содержит фрагмент вида
 * "(ред. от 08.08.2024)". Дата нормализуется через DateExtractor
 * к формату Y-m-d.
 *
 * Общий класс для всех сценариев Консультанта: в любом сценарии дата
 * редакции лежит в <title> и извлекается одинаково.
 */
final class ConsultantTitleParser
{
    /**
     * Регулярное выражение для поиска даты редакции в <title>.
     * Пример: "ред. от 08.08.2024".
     */
    private const EDITION_DATE_PATTERN = '/ред\.\s*от\s*(\d{2}\.\d{2}\.\d{4})/u';

    /**
     * Извлекатель дат.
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
     * Извлекает дату редакции из строки заголовка страницы.
     *
     * Если в заголовке нет фрагмента "ред. от дд.мм.гггг" — возвращает
     * null. Если фрагмент есть — нормализует дату через DateExtractor.
     *
     * @param string $title Значение <title> страницы Консультанта.
     * @return string|null Дата в формате Y-m-d или null, если дата
     *                     не найдена.
     */
    public function extract(string $title): ?string
    {
        if (!preg_match(self::EDITION_DATE_PATTERN, $title, $matches)) {
            Logger::log(
                "ConsultantTitleParser: дата редакции не найдена в title: {$title}"
            );
            return null;
        }

        return $this->dateExtractor->extractFromText($matches[1]);
    }
}
