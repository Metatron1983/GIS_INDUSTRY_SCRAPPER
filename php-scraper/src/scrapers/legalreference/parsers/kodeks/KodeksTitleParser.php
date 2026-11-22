<?php

namespace GispScraper\scrapers\legalreference\parsers\kodeks;

use GispScraper\core\DateExtractor;
use GispScraper\helpers\Logger;

/**
 * @file
 * Парсер даты документа Кодекса (docs.cntd.ru).
 *
 * Дата документа определяется по единому правилу, общему для всех
 * источников:
 *
 *   1. Фраза «с изменениями на <дата>».
 *      Может лежать в HTML или в JSON window.__NUXT__ в поле names.
 *   2. Если фразы нет — фрагменты «в ред. …», «ред. от …».
 *      Из всех найденных дат берётся максимальная наступившая.
 *   3. Если изменений нет — дата самого документа из шапки:
 *      фраза вида «от <дата>».
 *   4. Если ничего не найдено — null (вызывающий код фиксирует
 *      ошибку).
 *
 * Дата из фразы «(редакция, действующая с …)» датой документа
 * не считается и не используется.
 *
 * Общий класс для всех сценариев Кодекса.
 */
final class KodeksTitleParser
{
    /**
     * Регулярное выражение для фразы «с изменениями на <дата>».
     * Дата в формате дд.мм.гггг или «д месяц год г.»
     */
    private const CHANGES_PATTERN = '/с\s+изменениями\s+на\s+([^"\)]+)/iu';

    /**
     * Регулярное выражение для фрагментов «в ред. …», «ред. от …».
     */
    private const EDITION_PATTERN = '/(?:в\s+ред\.|ред\.\s*от)\s*([^;,"\)]+)/iu';

    /**
     * Регулярное выражение для даты самого документа из шапки.
     * Пример: «от 31 декабря 2013 года N 1190».
     */
    private const DOCUMENT_DATE_PATTERN = '/от\s+(\d{1,2}\s+[а-яё]+\s+\d{4}(?:\s+г\.?)?)/iu';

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
     * Извлекает дату документа из HTML страницы Кодекса.
     *
     * @param string $html HTML страницы.
     * @return string|null Дата в формате Y-m-d или null, если дата
     *                     не найдена.
     */
    public function extract(string $html): ?string
    {
        // 1. «с изменениями на <дата>»
        $date = $this->extractByChangesPhrase($html);
        if ($date !== null) {
            return $date;
        }

        // 2. «в ред. …», «ред. от …» — максимальная наступившая дата
        $date = $this->extractByEditionFragments($html);
        if ($date !== null) {
            return $date;
        }

        // 3. Дата самого документа из шапки
        $date = $this->extractByDocumentDate($html);
        if ($date !== null) {
            return $date;
        }

        Logger::log(
            "KodeksTitleParser: дата документа не найдена ни по одному правилу"
        );

        return null;
    }

    /**
     * Извлекает дату из фразы «с изменениями на <дата>».
     *
     * @param string $html HTML страницы.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function extractByChangesPhrase(string $html): ?string
    {
        if (!preg_match(self::CHANGES_PATTERN, $html, $matches)) {
            return null;
        }

        $fragment = trim($matches[1]);
        return $this->dateExtractor->extractFromText($fragment);
    }

    /**
     * Извлекает дату из фрагментов «в ред. …», «ред. от …».
     *
     * @param string $html HTML страницы.
     * @return string|null Максимальная наступившая дата в формате
     *                     Y-m-d или null.
     */
    private function extractByEditionFragments(string $html): ?string
    {
        if (!preg_match_all(self::EDITION_PATTERN, $html, $matches)) {
            return null;
        }

        $dates = [];
        foreach ($matches[1] as $fragment) {
            $date = $this->dateExtractor->extractFromText(trim($fragment));
            if ($date !== null) {
                $dates[] = $date;
            }
        }

        if (empty($dates)) {
            return null;
        }

        sort($dates);
        return end($dates);
    }

    /**
     * Извлекает дату самого документа из шапки («от <дата>»).
     *
     * @param string $html HTML страницы.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function extractByDocumentDate(string $html): ?string
    {
        if (!preg_match(self::DOCUMENT_DATE_PATTERN, $html, $matches)) {
            return null;
        }

        $fragment = trim($matches[1]);
        return $this->dateExtractor->extractFromText($fragment);
    }
}