<?php

namespace GispScraper\scrapers\gisp\downloaders;

use GispScraper\helpers\FileNameSanitizer;

/**
 * @file
 * Формирует человекочитаемое имя файла для сохраняемого документа
 * в контексте ГИС Промышленность.
 *
 * Класс отвечает только за выбор основы имени: по каким полям
 * карточки ГИСП строить имя файла. Универсальная обработка
 * (очистка от недопустимых символов, обрезка, добавление расширения)
 * делегируется в GispScraper\helpers\FileNameSanitizer.
 * 
 * Приоритеты выбора основы:
 *   1. Короткое имя (shortName), если оно не пустое и не совпадает
 *      с basename URL.
 *   2. Полное название (fullTitle), если оно есть.
 *   3. basename URL.
 *
 * Такое разделение (выбор основы здесь, обработка в helpers)
 * позволяет каждому источнику (ГИСП, ФРП, правовые системы) иметь
 * свои правила выбора имени, не дублируя при этом общую логику
 * очистки.
 */

/**
 * Класс FileNamer (ГИСП) — генерация имени файла для документов ГИСП.
 */
final class FileNamer
{
    /**
     * Универсальный очиститель имени файла.
     * @var FileNameSanitizer
     */
    private FileNameSanitizer $sanitizer;

    /**
     * Конструктор.
     *
     * @param FileNameSanitizer $sanitizer Универсальный очиститель имени.
     */
    public function __construct(FileNameSanitizer $sanitizer)
    {
        $this->sanitizer = $sanitizer;
    }

    /**
     * Формирует полное имя файла (с расширением).
     *
     * @param string $url       URL документа (нужен для basename, если нет других данных).
     * @param string $shortName Короткое имя документа (обычно текст ссылки или атрибут title).
     * @param string $fullTitle Полное название (может быть длинным, используется как fallback).
     * @param string $extension Расширение файла (определяется из Content-Type).
     * @return string Итоговое имя файла (например, "Приказ_о_субсидиях.pdf").
     */
    public function generateFileName(
        string $url,
        string $shortName,
        string $fullTitle,
        string $extension
    ): string {
        // Выбор основы имени по приоритетам ГИСП.
        $baseName = !empty($shortName) && $shortName !== basename($url)
            ? $shortName
            : ($fullTitle ?: basename($url));

        // Универсальная обработка (очистка, обрезка, расширение).
        return $this->sanitizer->sanitize($baseName, $extension);
    }
}
