<?php

namespace GispScraper\scrapers\frp\downloaders;

use GispScraper\helpers\FileNameSanitizer;

/**
 * @file
 * Формирует человекочитаемое имя файла для сохраняемого документа
 * в контексте Фонда развития промышленности (ФРП, bod.frprf.ru).
 *
 * Класс отвечает только за выбор основы имени: по каким полям
 * карточки документа строить имя файла. Универсальная обработка
 * (очистка от недопустимых символов, обрезка, добавление расширения)
 * делегируется в GispScraper\helpers\FileNameSanitizer.
 * 
 * Приоритеты выбора основы:
 *   1. documentName — человекочитаемое название документа,
 *      полученное из карточки ГИСП (поле document_name). Для документов
 *      ФРП это обычно готовое название программы или перечня.
 *   2. basename URL — если documentName пустой или совпадает
 *      с basename URL (то есть не несёт дополнительной информации).
 *
 * Логика проще, чем у Gisp\FileNamer, потому что в карточке ФРП
 * нет отдельного поля shortName: там сразу есть document_name.
 */

/**
 * Класс FileNamer (ФРП) — генерация имени файла для документов ФРП.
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
     * @param string $url          URL документа (нужен для basename, если нет других данных).
     * @param string $documentName Человекочитаемое название документа из карточки.
     * @param string $extension    Расширение файла (определяется из Content-Type).
     * @return string Итоговое имя файла.
     */
    public function generateFileName(
        string $url,
        string $documentName,
        string $extension
    ): string {
        // Выбор основы имени: documentName, если он информативен,
        // иначе — basename URL.
        $baseName = !empty($documentName) && $documentName !== basename($url)
            ? $documentName
            : basename($url);

        // Универсальная обработка (очистка, обрезка, расширение).
        return $this->sanitizer->sanitize($baseName, $extension);
    }
}