<?php

namespace GispScraper\scrapers\legalreference\services;

/**
 * @file
 * Содержит класс LegalSystemDetector для определения правовой
 * справочной системы по URL документа.
 */

/**
 * Класс LegalSystemDetector отвечает за определение правовой системы
 * (КонсультантПлюс, Гарант, Кодекс, Фонд правовых актов pravo.gov.ru)
 * по домену URL документа.
 *
 * Используется парсером сценария legal_act_online_update для выбора
 * подходящих парсеров даты, текста и ссылки на файл. Не знает о
 * конкретных реализациях парсеров — только сопоставляет домен с
 * именем системы.
 *
 * Карта соответствия домен → имя системы хранится в константе. При
 * необходимости добавить новую систему достаточно расширить карту и
 * создать соответствующие парсеры.
 *
 * pravo.gov.ru включает поддомены: fond.pravo.gov.ru (фонд правовых
 * актов), publication.pravo.gov.ru (публикация). Детекция срабатывает
 * для всех поддоменов через проверку str_ends_with('.pravo.gov.ru').
 */
final class LegalSystemDetector
{
    /**
     * Карта соответствия доменов правовым системам.
     *
     * Ключ — домен (или его суффикс), значение — имя системы
     * ('consultant', 'garant', 'kodeks', 'pravo'). Используется
     * для сопоставления хоста URL с известной системой.
     *
     * @var array<string, string>
     */
    private const DOMAIN_MAP = [
        'consultant.ru' => 'consultant',
        'garant.ru'     => 'garant',
        'cntd.ru'       => 'kodeks',
        'pravo.gov.ru'  => 'pravo',
    ];

    /**
     * Определяет имя правовой системы по URL.
     *
     * Проверяет хост URL на точное совпадение с доменом или на
     * окончание «.домен» (для поддоменов). Возвращает null, если
     * система не определена.
     *
     * @param string $url URL документа.
     * @return string|null Имя системы ('consultant', 'garant',
     *                     'kodeks', 'pravo') или null, если система
     *                     не распознана.
     */
    public function detect(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === false || $host === null) {
            return null;
        }

        $host = strtolower($host);

        foreach (self::DOMAIN_MAP as $domain => $system) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $system;
            }
        }

        return null;
    }
}