<?php

namespace GispScraper\core;

/**
 * @file
 * Предоставляет методы для извлечения дат и версий из текстов документов и имён файлов.
 * Используется при проверке актуальности и сравнении документов.
 *
 * Исправления в рамках рефакторинга:
 * - Форматы дат и стоп-слова вынесены в константы для упрощения поддержки.
 * - Метод extractFromText разбит на отдельные приватные методы для улучшения читаемости.
 */

/**
 * Класс DateExtractor отвечает за извлечение дат и версий из текстов и имён файлов.
 */
class DateExtractor
{
    /**
     * Список поддерживаемых форматов дат (регулярные выражения).
     */
    private const DATE_PATTERNS = [
        '/(\d{2})\.(\d{2})\.(\d{4})/',          // 14.03.2019
        '/(\d{2})\/(\d{2})\/(\d{4})/',          // 14/03/2019
        '/(\d{4})-(\d{2})-(\d{2})/',            // 2019-03-14
    ];

    /**
     * Список стоп-слов для фильтрации служебных дат.
     */
    private const SERVICE_KEYWORDS = [
        'выгрузк',
        'выгруж',
        'скачиван',
        'скачан',
        'печать',
        'сохран',
        'экспорт',
        'вступает в силу',
        'актуально на',
        'сформирован',
        'изменен',
        'дата выгрузки',
        'дата скачивания',
        'дата печати',
        'консультант',
        'гарант',
        'справочная система'
    ];

    /**
     * Радиус контекстного поиска (символов).
     */
    private const CONTEXT_RADIUS = 50;

    /**
     * Максимальный допустимый год.
     */
    private const MAX_YEAR = 2100;

    /**
     * Минимальный допустимый год.
     */
    private const MIN_YEAR = 2000;

    /**
     * Извлекает самую позднюю дату из текста документа.
     *
     * @param string $text Текст документа
     * @return string|null Дата в формате Y-m-d или null
     */
    public function extractFromText(string $text): ?string
    {
        $allDates = [];

        // Поиск по числовым форматам
        foreach (self::DATE_PATTERNS as $pattern) {
            $allDates = array_merge($allDates, $this->findDatesByPattern($text, $pattern));
        }

        // Поиск по словесным форматам (русские месяцы)
        $allDates = array_merge($allDates, $this->findDatesByWords($text));

        if (!empty($allDates)) {
            sort($allDates);
            return end($allDates); // самая поздняя
        }

        return null;
    }

    /**
     * Извлекает даты из текста по регулярному выражению.
     *
     * @param string $text
     * @param string $pattern
     * @return array
     */
    private function findDatesByPattern(string $text, string $pattern): array
    {
        $dates = [];
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (isset($match[1], $match[2], $match[3])) {
                    $day = $match[1];
                    $month = $match[2];
                    $year = $match[3];
                    $this->addDateIfValid($dates, $day, $month, $year, $text, $match[0]);
                }
            }
        }
        return $dates;
    }

    /**
     * Извлекает даты в словесном формате (русские месяцы).
     *
     * @param string $text
     * @return array
     */
    private function findDatesByWords(string $text): array
    {
        $dates = [];
        $months = [
            'января' => '01',
            'февраля' => '02',
            'марта' => '03',
            'апреля' => '04',
            'мая' => '05',
            'июня' => '06',
            'июля' => '07',
            'августа' => '08',
            'сентября' => '09',
            'октября' => '10',
            'ноября' => '11',
            'декабря' => '12'
        ];
        $monthsPattern = implode('|', array_keys($months));
        $pattern = "/[«\"]?(\d{1,2})[»\"]?\s+({$monthsPattern})\s+(\d{4})(?:\s+г\.?)?/u";
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $day = str_pad($match[1], 2, '0', STR_PAD_LEFT);
                $month = $months[$match[2]];
                $year = $match[3];
                $this->addDateIfValid($dates, $day, $month, $year, $text, $match[0]);
            }
        }
        return $dates;
    }

    /**
     * Добавляет дату в массив, если она валидна и не является служебной.
     *
     * @param array &$allDates
     * @param string $day
     * @param string $month
     * @param string $year
     * @param string $fullText
     * @param string $matchedFragment
     * @return void
     */
    private function addDateIfValid(array &$allDates, string $day, string $month, string $year, string $fullText, string $matchedFragment): void
    {
        $yearInt = (int)$year;
        $monthInt = (int)$month;
        $dayInt = (int)$day;

        if (
            $yearInt >= self::MIN_YEAR && $yearInt <= self::MAX_YEAR &&
            $monthInt >= 1 && $monthInt <= 12 &&
            $dayInt >= 1 && $dayInt <= 31
        ) {
            $dateStr = "{$year}-{$month}-{$day}";
            if (!$this->isServiceDate($dateStr, $fullText, $matchedFragment)) {
                $allDates[] = $dateStr;
            }
        }
    }

    /**
     * Проверяет, является ли дата служебной.
     *
     * @param string $dateStr
     * @param string $fullText
     * @param string $matchedFragment
     * @return bool
     */
    private function isServiceDate(string $dateStr, string $fullText, string $matchedFragment): bool
    {
        $context = $this->getContext($fullText, $matchedFragment, self::CONTEXT_RADIUS);
        foreach (self::SERVICE_KEYWORDS as $keyword) {
            if (stripos($context, $keyword) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Возвращает фрагмент текста вокруг найденной строки.
     *
     * @param string $text
     * @param string $fragment
     * @param int $radius
     * @return string
     */
    private function getContext(string $text, string $fragment, int $radius): string
    {
        $pos = strpos($text, $fragment);
        if ($pos === false) {
            return $fragment;
        }
        $start = max(0, $pos - $radius);
        $length = min(strlen($text) - $start, strlen($fragment) + $radius * 2);
        return substr($text, $start, $length);
    }

    /**
     * Извлекает дату из имени файла.
     *
     * @param string $filename
     * @return string|null
     */
    public function extractFromFilename(string $filename): ?string
    {
        $allDates = [];

        // Заменяем подчёркивания на точки
        $processed = str_replace('_', '.', $filename);
        $dateFromText = $this->extractFromText($processed);
        if ($dateFromText !== null) {
            $allDates[] = $dateFromText;
        }

        // Поиск 8-значных чисел
        if (preg_match_all('/\b(\d{8})\b/', $filename, $matches)) {
            foreach ($matches[1] as $number) {
                $year = substr($number, 0, 4);
                $month = substr($number, 4, 2);
                $day = substr($number, 6, 2);
                if (checkdate((int)$month, (int)$day, (int)$year)) {
                    $allDates[] = "{$year}-{$month}-{$day}";
                } else {
                    // Пробуем как DDMMYYYY
                    $day = substr($number, 0, 2);
                    $month = substr($number, 2, 2);
                    $year = substr($number, 4, 4);
                    if (checkdate((int)$month, (int)$day, (int)$year)) {
                        $allDates[] = "{$year}-{$month}-{$day}";
                    }
                }
            }
        }

        if (!empty($allDates)) {
            sort($allDates);
            return end($allDates);
        }

        return null;
    }

    /**
     * Извлекает номер версии документа.
     *
     * @param string $text
     * @return string|null
     */
    public function getVersion(string $text): ?string
    {
        $keywords = ['версия', 'вер\.', 'редакция', 'ред\.', 'в редакции'];
        $pattern = '/(?:' . implode('|', $keywords) . ')\s*([\d\-\.]+)/ui';

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $versionCandidate = $match[1];
                if ($this->extractFromText($versionCandidate) === null) {
                    return $versionCandidate;
                }
            }
        }
        return null;
    }
}
