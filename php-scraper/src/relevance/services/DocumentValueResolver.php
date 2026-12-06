<?php

namespace GispScraper\relevance\services;

use GispScraper\core\DateExtractor;

/**
 * @file
 * Определение значения документа по единой цепочке.
 *
 * Значение — это либо дата редакции (Y-m-d), либо номер редакции
 * или версии (8.0, 1.0, 2), либо номер документа (ФРПЧОПТ-001).
 * Цепочка одна для всех источников и выполняется по порядку:
 *
 *   1. дата редакции в тексте (якоря «с изменениями на», «в ред.»,
 *      «изменяющих документов», «с изменениями и дополнениями»);
 *   2. номер редакции или версии в тексте;
 *   3. дата в названии документа (полное название, короткое
 *      название, имя файла);
 *   4. номер редакции или версии в названии;
 *   5. номер документа в названии.
 *
 * Номер редакции в тексте сильнее даты утверждения: дата приказа
 * относится к первой редакции и подменяет актуальную. Поэтому
 * DateExtractor::extractEditionDate() возвращает null, если в шапке
 * найден номер редакции, — и управление уходит на шаг 2.
 *
 * Если ничего не найдено — null: документ ошибочный, сравнивать
 * нечем.
 */

/**
 * Класс DocumentValueResolver — значение документа по цепочке.
 */
final class DocumentValueResolver
{
    /**
     * Дата в формате Y-m-d.
     */
    public const TYPE_DATE = 'date';

    /**
     * Номер редакции или версии (число, возможно с точкой).
     */
    public const TYPE_EDITION = 'edition';

    /**
     * Номер документа (буквенно-цифровой).
     */
    public const TYPE_NUMBER = 'number';

    /**
     * Извлекатель дат и версий.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param DateExtractor $dateExtractor Извлекатель дат и версий.
     */
    public function __construct(DateExtractor $dateExtractor)
    {
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Определяет значение документа по цепочке.
     *
     * @param string|null $text  Текст документа (может быть null).
     * @param array       $names Названия документа: полное, короткое, имя файла.
     * @return string|null Значение или null, если ничего не найдено.
     */
    public function resolve(?string $text, array $names = []): ?string
    {
        if ($text !== null && trim($text) !== '') {
            $date = $this->dateExtractor->extractEditionDate($text);
            if ($date !== null) {
                return $date;
            }

            $edition = $this->dateExtractor->getVersion($text);
            if ($edition !== null && self::isEditionLike($edition)) {
                return self::normalizeEdition($edition);
            }
        }

        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            $date = $this->dateExtractor->extractFromFilename($name);
            if ($date === null) {
                $date = $this->dateExtractor->extractFromText($name);
            }
            if ($date !== null) {
                return $date;
            }
        }

        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            $edition = $this->dateExtractor->getVersion($name);
            if ($edition !== null && self::isEditionLike($edition)) {
                return self::normalizeEdition($edition);
            }
        }

        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            $number = $this->dateExtractor->extractDocumentNumber($name);
            if ($number !== null) {
                return $number;
            }
        }

        return null;
    }

    /**
     * Проверяет, что значение — дата в формате Y-m-d.
     *
     * @param string $value Значение.
     * @return bool
     */
    public static function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
    }

    /**
     * Проверяет, что значение — номер редакции или версии.
     *
     * @param string $value Значение.
     * @return bool
     */
    public static function isEditionLike(string $value): bool
    {
        return (bool) preg_match('/^\d+(?:[.,]\d+)*$/', trim($value));
    }

    /**
     * Определяет тип значения.
     *
     * @param string $value Значение.
     * @return string TYPE_DATE, TYPE_EDITION или TYPE_NUMBER.
     */
    public static function type(string $value): string
    {
        if (self::isDate($value)) {
            return self::TYPE_DATE;
        }
        if (self::isEditionLike($value)) {
            return self::TYPE_EDITION;
        }

        return self::TYPE_NUMBER;
    }

    /**
     * Приводит номер редакции к единому виду (запятая → точка).
     *
     * @param string $value Значение.
     * @return string
     */
    private static function normalizeEdition(string $value): string
    {
        return rtrim(str_replace(',', '.', trim($value)), '.');
    }
}
