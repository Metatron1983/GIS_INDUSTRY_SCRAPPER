<?php

namespace GispScraper\scrapers\legalreference\dto;

/**
 * @file
 * DTO результата скачивания одного документа в модуле legalreference.
 *
 * Создаётся сервисом LegalDocumentDownloader после успешного скачивания
 * и сохранения файла. Содержит всё, что нужно парсеру, чтобы дальше
 * работать с файлом: путь, имя и расширение.
 *
 * DTO не содержит бизнес-логики: только данные и их типизацию.
 * Все поля — readonly, чтобы после создания объект нельзя было
 * случайно изменить.
 */

/**
 * Класс LegalDownloadedDocument — результат скачивания одного документа.
 *
 * Используется в LegalDocumentDownloader (создаётся) и в парсере
 * сценария legal_act_online_update (читается). Позволяет парсеру не
 * задумываться о том, как файл попал на диск, и сразу работать
 * с готовым результатом.
 */
final class LegalDownloadedDocument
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
    ) {}
}
