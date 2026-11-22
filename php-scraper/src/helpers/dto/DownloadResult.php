<?php

namespace GispScraper\helpers\dto;

/**
 * @file
 * DTO для передачи результата скачивания одного файла.
 *
 * Создаётся сервисом FileDownloader после попытки скачать файл по URL.
 * Содержит информацию о том, удалось ли скачивание, каков был HTTP-статус,
 * какой Content-Type вернул сервер, куда сохранён файл (если успешно)
 * и текст ошибки (если не удалось).
 *
 * DTO не содержит бизнес-логики: только данные и их типизацию.
 * Все поля — readonly, чтобы после создания объект нельзя было
 * случайно изменить.
 */

/**
 * Класс DownloadResult — результат скачивания одного файла.
 *
 * Используется в FileDownloader (создаётся) и в парсерах
 * (читается). Позволяет вызывающему коду единообразно проверить,
 * что скачивание прошло успешно, и получить все сопутствующие данные.
 */
final class DownloadResult
{
    /**
     * Конструктор.
     *
     * @param bool        $success      true — файл скачан, false — ошибка.
     * @param int         $statusCode   HTTP-статус ответа (0 при сетевой ошибке).
     * @param string      $contentType  Content-Type из заголовка ответа ('' при ошибке).
     * @param string|null $tempFilePath Путь к скачанному файлу (null при ошибке).
     * @param string|null $error        Текст ошибки (null при успехе).
     */
    public function __construct(
        public readonly bool $success,
        public readonly int $statusCode,
        public readonly string $contentType,
        public readonly ?string $tempFilePath,
        public readonly ?string $error,
    ) {
    }
}