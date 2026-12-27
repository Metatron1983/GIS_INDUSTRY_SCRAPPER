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
        'введен в действие',
        'введена в действие',
        'введено в действие',
        'введены в действие',
        'вводится в действие',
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
     * Сколько символов с начала текста считается шапкой документа
     * при поиске даты редакции.
     */
    private const EDITION_HEAD_LIMIT = 5000;

    /**
     * Окно поиска даты после фразы-якоря (символов).
     */
    private const EDITION_WINDOW = 150;

    /**
     * Окно поиска дат после фразы «с изменениями» или перечня редакций (символов).
     *
     * Шире EDITION_WINDOW: в шапке устава/постановления перечислены несколько
     * решений об изменениях, и дата последнего стоит дальше 150 символов.
     */
    private const AMENDMENT_WINDOW = 400;

    /**
     * Фразы-якоря для даты редакции, в порядке приоритета.
     */
    private const EDITION_ANCHORS = [
        'с изменениями на',
        'в ред.',
        'изменяющих документов',
    ];

    /**
     * Слова-якоря типа документа для шапок без «от»: дата может стоять
     * сразу после типа («ПРИКАЗ 28 декабря 2018 г.», «ПОСТАНОВЛЕНИЕ …»).
     */
    private const DOC_TYPE_ANCHORS = [
        'ПРИКАЗ',
        'ПОСТАНОВЛЕНИЕ',
        'РАСПОРЯЖЕНИЕ',
        'УКАЗ',
        'ПРИКАЗАНИЕ',
    ];

    /**
     * Зона шапки, в которой ищутся слова-якоря типа документа
     * (символов от начала текста).
     */
    private const DOC_TYPE_ZONE = 700;

    /**
     * Шаблон даты со словесным названием месяца.
     */
    private const WORD_DATE_PATTERN = '/[«"]?(\d{1,2})[»"]?\s+'
        . '(января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)'
        . '\s+(\d{4})(?:\s+г\.?)?/u';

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
     * Извлекает дату редакции документа.
     *
     * В отличие от extractFromText() не берёт самую позднюю дату по
     * всему тексту, а ищет фразу-якорь и берёт дату рядом с ней.
     * Приоритет якорей:
     *   1. «с изменениями на» — дата действующей редакции НПА;
     *   2. «в ред.» и «изменяющих документов» — даты редакций и
     *      изменяющих документов, берётся максимальная;
     *   3. «УТВЕРЖДЕН …» — дата утверждения из шапки (стандарты,
     *      уставы);
     *   4. тип документа — ПРИКАЗ, ПОСТАНОВЛЕНИЕ, РАСПОРЯЖЕНИЕ,
     *      УКАЗ, ПРИКАЗАНИЕ: дата может стоять сразу после слова, без
     *      «от» («ПРИКАЗ 28 декабря 2018 г.»); ищется в начале шапки;
     *   5. «от <дата>» — дата документа из шапки (например,
     *      «от 31 декабря 2013 года N 1190»).
     *
     * Правила 4 и 5 применяются только если в шапке нет признаков
     * изменений.
     *
     * Если признаков изменений нет и якоря 4–5 не найдены, берётся
     * самая поздняя дата текста (после отсева служебных) — это
     * резерв для сканов и документов без шапки.
     *
     * Якоря 1–4 ищутся только в шапке — первых EDITION_HEAD_LIMIT
     * символах текста. По всему тексту они не ищутся: «в ред.» в
     * теле документа часто относится к другому закону.
     *
     * Признаки изменений для правил 4–5 проверяются по шапке:
     * «в ред.», «изменяющих документов», «с изменениями». По всему
     * тексту они не проверяются: упоминания чужих редакций в теле
     * глушили дату документа (пример — приказ 748 от 28.12.2018).
     * Если признаки есть в шапке, дата документа не используется —
     * иначе вместо редакции получилась бы дата принятия.
     *
     * Даты вступления в силу («введен в действие с», «вступает в
     * силу с», «действует с») датой редакции не считаются: у
     * большого закона разные части могут вступать в силу в разные
     * даты.
     *
     * Если ни один якорь не найден — возвращает null. Оркестратор
     * сценария сам решает, что делать с неизвестной датой; тихая
     * подстановка максимума запрещена.
     *
     * @param string $text Текст документа.
     * @return string|null Дата в формате Y-m-d или null, если дата редакции не найдена.
     */
    public function extractEditionDate(string $text): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        $head = mb_substr($text, 0, self::EDITION_HEAD_LIMIT);

        $date = $this->findLatestDateAfterAnchors($head, self::EDITION_ANCHORS);
        if ($date !== null) {
            return $date;
        }

        // «с изменениями и дополнениями, утвержденными …» — не «на»:
        // в шапке перечислены протоколы изменений, берётся последняя
        // дата перечня, а не дата утверждения документа.
        $date = $this->findLatestDateAfterAmendmentPhrase($head);
        if ($date !== null) {
            return $date;
        }

        // «Редакция 8.0 от …» — номер редакции важнее даты утверждения:
        // сначала дата рядом с номером редакции.
        $date = $this->findDateAfterEditionNumber($head);
        if ($date !== null) {
            return $date;
        }

        $date = $this->findDateAfterAnchor($head, 'УТВЕРЖДЕН');
        if ($date !== null) {
            return $date;
        }

        if ($this->hasAmendmentMarkers($head)) {
            return null;
        }

        // Шапка без «от»: дата сразу после типа документа.
        $date = $this->findHeaderDocumentDate($head);
        if ($date !== null) {
            return $date;
        }

        $date = $this->findDateAfterAnchor($head, 'от ');
        if ($date !== null) {
            return $date;
        }

        // Номер редакции без даты: дату приказа не берём и в резерв
        // (максимальная дата текста) не уходим — значение документа
        // определяется как номер редакции.
        if ($this->getVersion($head) !== null) {
            return null;
        }

        // Последний резерв: документ без признаков изменений и без
        // якоря в шапке (например, скан, где OCR не дал «от») —
        // берём самую позднюю дату текста после отсева служебных.
        return $this->extractFromText($text);
    }

    /**
     * Ищет максимальную дату после всех вхождений якорей.
     *
     * @param string   $text    Шапка документа.
     * @param string[] $anchors Фразы-якоря.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function findLatestDateAfterAnchors(string $text, array $anchors): ?string
    {
        $best = null;

        foreach ($anchors as $anchor) {
            $offset = 0;
            $takeLatest = in_array($anchor, ['в ред.', 'изменяющих документов'], true);
            while (($position = mb_stripos($text, $anchor, $offset)) !== false) {
                $start = $position + mb_strlen($anchor);
                $window = mb_substr(
                    $text,
                    $start,
                    $takeLatest ? mb_strlen($text) - $start : self::EDITION_WINDOW
                );
                $date = $takeLatest
                    ? $this->findLatestDate($window)
                    : $this->findFirstDate($window);
                if ($date !== null && ($best === null || $date > $best)) {
                    $best = $date;
                }

                $offset = $position + mb_strlen($anchor);
            }
        }

        return $best;
    }

    /**
     * Ищет максимальную дату после фразы «с изменениями» (без «на»).
     *
     * Устав утверждён приказом от 09.03.2016, а ниже в шапке стоит
     * «с изменениями и дополнениями, утверждёнными Протоколом
     * заседания Наблюдательного Совета от 08.02.2017 № 4, от
     * 22.08.2018 № 13, от 26.12.2019 № 17». Датой документа является
     * последняя дата перечня — 26.12.2019. Поэтому берётся максимум
     * в широком окне, а не первая дата после фразы.
     *
     * Вхождения «с изменениями на <дата>» пропускаются: их
     * обрабатывает правило EDITION_ANCHORS (там нужна первая дата).
     *
     * @param string $head Шапка документа.
     * @return string|null Максимальная дата или null.
     */
    private function findLatestDateAfterAmendmentPhrase(string $head): ?string
    {
        $anchor = 'с изменениями';
        $offset = 0;
        $best = null;

        while (($position = mb_stripos($head, $anchor, $offset)) !== false) {
            $offset = $position + mb_strlen($anchor);
            $after = mb_substr($head, $offset, 4);

            if (str_starts_with($after, ' на')) {
                continue;
            }

            $window = mb_substr($head, $offset, self::AMENDMENT_WINDOW);
            $date = $this->findLatestDate($window);
            if ($date !== null && ($best === null || $date > $best)) {
                $best = $date;
            }
        }

        return $best;
    }

    /**
     * Ищет дату рядом с номером редакции («Редакция 8.0 от …»).
     *
     * В документе может быть несколько упоминаний редакций: текущая
     * на обложке и предыдущая в предисловии («Взамен редакции 5.2.1,
     * введенной в действие с …»). Дата предыдущей редакции не должна
     * становиться датой документа. Поэтому среди пар «номер редакции —
     * рядом стоящая дата» выбирается редакция с наибольшим номером,
     * а не самая поздняя дата.
     *
     * Если у текущей редакции даты рядом нет — возвращается null,
     * управление уходит к якорю «УТВЕРЖДЕН».
     *
     * @param string $head Шапка документа.
     * @return string|null Дата после номера редакции или null.
     */
    private function findDateAfterEditionNumber(string $head): ?string
    {
        $pattern = '/(?:редакци\w*|верси\w*)\s*[№#]?\s*(\d+(?:[.,]\d+)*)/iu';

        if (!preg_match_all($pattern, $head, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $bestVersion = null;
        $bestDate = null;
        foreach ($matches as $match) {
            $charOffset = mb_strlen(substr($head, 0, (int) $match[0][1]));
            $window = mb_substr(
                $head,
                $charOffset + mb_strlen((string) $match[0][0]),
                self::EDITION_WINDOW
            );
            $date = $this->findFirstDate($window);
            if ($date === null) {
                continue;
            }

            $version = str_replace(',', '.', (string) $match[1][0]);
            if ($bestVersion === null || $this->compareVersions($version, $bestVersion) > 0) {
                $bestVersion = $version;
                $bestDate = $date;
            }
        }

        return $bestDate;
    }

    /**
     * Сравнивает номера редакций числово: 5.10 > 5.2.1, 8.0 > 5.0.
     *
     * @param string $a Первая редакция.
     * @param string $b Вторая редакция.
     * @return int -1, 0 или 1.
     */
    private function compareVersions(string $a, string $b): int
    {
        $partsA = explode('.', str_replace(',', '.', $a));
        $partsB = explode('.', str_replace(',', '.', $b));
        $length = max(count($partsA), count($partsB));

        for ($i = 0; $i < $length; $i++) {
            $numberA = (int) ($partsA[$i] ?? 0);
            $numberB = (int) ($partsB[$i] ?? 0);

            if ($numberA !== $numberB) {
                return $numberA <=> $numberB;
            }
        }

        return 0;
    }

    /**
     * Возвращает самую позднюю дату во фрагменте текста.
     *
     * В отличие от findFirstDate() берёт максимум: нужен для перечня
     * изменений, где даты идут по возрастанию.
     *
     * @param string $text Фрагмент текста.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function findLatestDate(string $text): ?string
    {
        $dates = [];

        foreach (self::DATE_PATTERNS as $pattern) {
            $dates = array_merge($dates, $this->findDatesByPattern($text, $pattern));
        }
        $dates = array_merge($dates, $this->findDatesByWords($text));

        if ($dates === []) {
            return null;
        }

        sort($dates);

        return end($dates);
    }

    /**
     * Проверяет, есть ли в шапке признаки изменений документа.
     *
     * @param string $head Шапка документа.
     * @return bool true — документ менялся, дата из шапки ненадёжна.
     */
    private function hasAmendmentMarkers(string $head): bool
    {
        foreach (['в ред.', 'изменяющих документов', 'с изменениями'] as $marker) {
            if (mb_stripos($head, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ищет дату документа в шапке там, где она стоит без «от».
     *
     * Тип документа (ПРИКАЗ, ПОСТАНОВЛЕНИЕ, РАСПОРЯЖЕНИЕ, УКАЗ,
     * ПРИКАЗАНИЕ) ищется отдельным словом в начале шапки. Берётся
     * самое раннее вхождение — это шапка документа, а не упоминание
     * в преамбуле. После слова дата ищется в окне EDITION_WINDOW.
     *
     * @param string $head Шапка документа.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function findHeaderDocumentDate(string $head): ?string
    {
        $zone = mb_substr($head, 0, self::DOC_TYPE_ZONE);

        $bestPos = null;
        $bestWord = '';

        foreach (self::DOC_TYPE_ANCHORS as $anchor) {
            $pattern = '/(?<![\p{L}])' . preg_quote($anchor, '/') . '(?![\p{L}])/iu';
            if (!preg_match($pattern, $zone, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $pos = $matches[0][1];
            if ($bestPos === null || $pos < $bestPos) {
                $bestPos = $pos;
                $bestWord = $matches[0][0];
            }
        }

        if ($bestPos === null) {
            return null;
        }

        $charPos = mb_strlen(substr($zone, 0, $bestPos));
        $window = mb_substr($zone, $charPos + mb_strlen($bestWord), self::EDITION_WINDOW);

        return $this->findFirstDate($window);
    }

    /**
     * Ищет первую дату в окне после фразы-якоря.
     *
     * @param string $head   Шапка документа.
     * @param string $anchor Фраза-якорь.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function findDateAfterAnchor(string $head, string $anchor): ?string
    {
        $position = mb_stripos($head, $anchor);
        if ($position === false) {
            return null;
        }

        $window = mb_substr(
            $head,
            $position + mb_strlen($anchor),
            self::EDITION_WINDOW
        );

        return $this->findFirstDate($window);
    }

    /**
     * Возвращает самую раннюю дату во фрагменте текста.
     *
     * Нужен именно первый по позиции, а не максимальный: после
     * «с изменениями на 26.06.2026» в окне может оказаться дата
     * вступления в силу, и максимум выбрал бы её.
     *
     * @param string $text Фрагмент текста.
     * @return string|null Дата в формате Y-m-d или null.
     */
    private function findFirstDate(string $text): ?string
    {
        $candidates = [];

        foreach (self::DATE_PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $match) {
                    $candidates[] = [$match[0][1], $match[0][0]];
                }
            }
        }

        if (preg_match_all(self::WORD_DATE_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $candidates[] = [$match[0][1], $match[0][0]];
            }
        }

        usort($candidates, function (array $a, array $b): int {
            return $a[0] <=> $b[0];
        });

        foreach ($candidates as $candidate) {
            $date = $this->extractFromText($candidate[1]);
            if ($date !== null) {
                return $date;
            }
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
        if (preg_match_all(self::WORD_DATE_PATTERN, $text, $matches, PREG_SET_ORDER)) {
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
     * Извлекает номер документа из названия («№ ФРПЧОПТ-001»).
     *
     * Нужен как последний шаг цепочки: когда ни даты, ни номера
     * редакции нет ни в тексте, ни в названии, сравнивать можно
     * только номера документов.
     *
     * @param string $name Название документа или имя файла.
     * @return string|null Номер без знака «№» или null.
     */
    public function extractDocumentNumber(string $name): ?string
    {
        if (preg_match('/[№N]\s*([\p{L}\d][\p{L}\d\-.\/_]*)/u', $name, $matches)) {
            $number = trim($matches[1], " \t\n\r\0\x0B.,;");

            return $number !== '' ? $number : null;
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
