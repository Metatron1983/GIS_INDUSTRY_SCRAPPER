<?php

namespace GispScraper\scrapers\legalreference\parsers\garant;

use GispScraper\helpers\HtmlNormalizer;
use GispScraper\helpers\Logger;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Парсер даты редакции документа Гаранта.
 *
 * Гарант всегда отдаёт актуальную редакцию. Дата редакции — это
 * максимальная дата из перечня изменений, наступившая на момент
 * проверки. Перечень лежит в шапке документа в блоке
 * «С изменениями и дополнениями от:».
 *
 * Общий класс для всех сценариев Гаранта: в любом сценарии дата
 * редакции извлекается из этого блока одинаково.
 */
final class GarantTitleParser
{
    /**
     * CSS-селектор абзаца с перечнем дат изменений.
     */
    private const DATES_PARAGRAPH_SELECTOR = 'div.block.s_52 p.s_52';

    /**
     * XPath-fallback: абзац, идущий сразу за заголовком
     * «С изменениями и дополнениями от:».
     */
    private const DATES_PARAGRAPH_XPATH =
    "//h4[contains(text(), 'С изменениями и дополнениями от')]"
        . "/following-sibling::p[1]";

    /**
     * Соответствие названий месяцев номерам.
     */
    private const MONTHS = [
        'января'   => '01',
        'февраля'  => '02',
        'марта'    => '03',
        'апреля'   => '04',
        'мая'      => '05',
        'июня'     => '06',
        'июля'     => '07',
        'августа'  => '08',
        'сентября' => '09',
        'октября'  => '10',
        'ноября'   => '11',
        'декабря'  => '12',
    ];

    /**
     * Шаблон для поиска одной или нескольких дат в формате
     * «[дд, дд, ...] <месяц> <гггг> г.».
     */
    private const DATES_PATTERN =
    '/((?:\d{1,2}\s*,\s*)*\d{1,2})\s+([а-яё]+)\s+(\d{4})\s*г\./ui';

    /**
     * Извлекает максимальную наступившую дату редакции из HTML
     * страницы Гаранта.
     *
     * Ищет блок «С изменениями и дополнениями от:» и разбирает
     * перечень дат. Поддерживает как одиночные даты, так и
     * групповые («5, 29, 31 декабря 2017 г.»). Возвращает
     * максимальную дату из уже наступивших на текущий день.
     * Даты в будущем игнорируются.
     *
     * HTML предварительно нормализуется через HtmlNormalizer:
     * DOMDocument внутри Crawler учитывает meta charset и без
     * нормализации ломает кириллицу.
     *
     * @param string $html HTML страницы Гаранта.
     * @return string|null Дата в формате Y-m-d или null, если дата
     *                     не найдена.
     */
    public function extract(string $html): ?string
    {
        $preparedHtml = HtmlNormalizer::prepareForDomParser($html);
        $crawler = new Crawler($preparedHtml);
        $paragraph = $crawler->filter(self::DATES_PARAGRAPH_SELECTOR);

        if ($paragraph->count() === 0) {
            $paragraph = $crawler->filterXPath(self::DATES_PARAGRAPH_XPATH);
        }

        if ($paragraph->count() === 0) {
            Logger::log(
                'GarantTitleParser: блок «С изменениями и дополнениями от:» не найден'
            );
            return null;
        }

        $text = (string)$paragraph->first()->text('', false);
        $dates = $this->parseAllDates($text);

        if (empty($dates)) {
            Logger::log(
                'GarantTitleParser: в блоке изменений не найдено ни одной даты'
            );
            return null;
        }

        $today = date('Y-m-d');
        $past = array_values(array_filter(
            $dates,
            static fn(string $d): bool => $d <= $today
        ));

        if (empty($past)) {
            return null;
        }

        return max($past);
    }

    /**
     * Извлекает все даты из текста перечня изменений.
     *
     * Поддерживает как отдельные даты («13 июля 2015 г.»), так и
     * групповые («5, 29, 31 декабря 2017 г.»).
     *
     * @param string $text Текст перечня изменений.
     * @return string[] Массив дат в формате Y-m-d.
     */
    private function parseAllDates(string $text): array
    {
        $dates = [];

        if (!preg_match_all(self::DATES_PATTERN, $text, $matches, PREG_SET_ORDER)) {
            return $dates;
        }

        foreach ($matches as $match) {
            $daysString = $match[1];
            $monthName = mb_strtolower($match[2]);
            $year = (int)$match[3];

            if (!isset(self::MONTHS[$monthName])) {
                continue;
            }

            $month = (int)self::MONTHS[$monthName];

            $days = preg_split('/\s*,\s*/u', $daysString);
            if ($days === false) {
                continue;
            }

            foreach ($days as $day) {
                $day = (int)$day;
                if ($day < 1 || $day > 31) {
                    continue;
                }
                $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return $dates;
    }
}
