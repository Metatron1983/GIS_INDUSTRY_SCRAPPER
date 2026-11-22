<?php

namespace GispScraper\scrapers\legalreference\parsers\pravo;

/**
 * @file
 * Извлечение даты редакции документа pravo.gov.ru.
 *
 * Строка редакции читается со страницы-обёртки
 * (span.dropdown-drop span.text) в формате:
 *
 *   «1. на 22.05.2019, исходная, актуальная»
 *   «2. на 15.03.2021, изменённая, актуальная»
 *   «1. на 22.05.2019, исходная, неактуальная»
 *
 * Дата извлекается через DateExtractor::extractFromText(), который
 * уже умеет: находить даты в форматах DD.MM.YYYY, DD/MM/YYYY,
 * YYYY-MM-DD и словесных («22 мая 2019 г.»); нормализовать в Y-m-d;
 * фильтровать служебные даты по стоп-словам; при нескольких датах
 * в строке брать самую позднюю (что соответствует правилу 3.12:
 * при наличии «с изменениями на …» берётся эта дата).
 *
 * Используется сценарием legal_act_online_update для правовой
 * системы pravo.gov.ru. Общий класс для всех сценариев
 * pravo.gov.ru.
 */

use GispScraper\core\DateExtractor;

/**
 * Класс PravoTitleParser — извлечение даты редакции из строки
 * редакции pravo.gov.ru.
 */
final class PravoTitleParser
{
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
     * Извлекает дату редакции из строки редакции.
     *
     * Делегирует в DateExtractor::extractFromText(). Возвращает
     * Y-m-d или null, если дата не найдена.
     *
     * @param string $revisionText Строка редакции со страницы
     *                             (например, «1. на 22.05.2019,
     *                             исходная, актуальная»).
     * @return string|null Дата в формате Y-m-d или null.
     */
    public function extract(string $revisionText): ?string
    {
        return $this->dateExtractor->extractFromText($revisionText);
    }
}