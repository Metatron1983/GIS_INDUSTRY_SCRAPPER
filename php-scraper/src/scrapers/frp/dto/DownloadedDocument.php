<?php

namespace GispScraper\scrapers\frp\dto;

/**
 * @file
 * DTO результата скачивания одного документа в модуле ФРП.
 *
 * Создаётся сервисом DocumentDownloader после успешного скачивания
 * и сохранения файла. Содержит всё, что нужно парсеру, чтобы дальше
 * работать с файлом: путь, имя и расширение.
 *
 * DTO не содержит бизнес-логики: только данные и их типизацию.
 * Все поля — readonly, чтобы после создания объект нельзя было
 * случайно изменить.
 */

/**
 * Класс DownloadedDocument — результат скачивания одного документа.
 *
 * Используется в DocumentDownloader (создаётся) и в парсерах
 * (читается). Позволяет парсеру не задумываться о том, как файл
 * попал на диск, и сразу работать с готовым результатом.
 */
final class DownloadedDocument
{
    /**
     * Конструктор.
     *
     * @param string $filePath  Полный путь к сохранённому файлу.
     * @param string $fileName  Имя файла с расширением (например, "Условия_программы.pdf").
     * @param string $extension Расширение файла без точки (например, "pdf").
     */
    public function __construct(
        public readonly string $filePath,
        public readonly string $fileName,
        public readonly string $extension,
    ) {
    }
}