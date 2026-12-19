<?php

namespace GispScraper\scrapers\frp\downloaders;

use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileHelper;
use GispScraper\helpers\Logger;
use GispScraper\scrapers\frp\dto\DownloadedDocument;
use Throwable;

/**
 * @file
 * Сервис скачивания и сохранения одного документа в модуле ФРП.
 *
 * Задача сервиса — выполнить четыре операции подряд и вернуть
 * готовый результат в виде DownloadedDocument:
 *   1. Скачать файл по URL через FileDownloader во временный файл.
 *   2. Определить расширение по Content-Type через DocumentValidator.
 *   3. Сформировать человекочитаемое имя через FileNamer.
 *   4. Переместить временный файл под финальным именем через FileHelper.
 *
 * Сервис не создаёт папку для сохранения — ожидает, что она уже
 * подготовлена вызывающим кодом (парсером). Это разделение
 * ответственности: парсер отвечает за окружение, downloader —
 * за скачивание и укладку файла.
 *
 * При любой ошибке на любом шаге возвращается null. Логирование
 * ошибок выполняется внутри, чтобы парсер мог просто проверить
 * результат на null и не заниматься разбором причин.
 */

/**
 * Класс DocumentDownloader — скачивание и сохранение документа ФРП.
 */
final class DocumentDownloader
{
    /**
     * Сервис скачивания файлов по URL.
     * @var FileDownloader
     */
    private FileDownloader $fileDownloader;

    /**
     * Валидатор ссылок. Используется для определения расширения
     * по Content-Type через getExtensionFromContentType().
     * @var DocumentValidatorInterface
     */
    private DocumentValidatorInterface $documentValidator;

    /**
     * Генератор человекочитаемого имени файла для ФРП.
     * @var FileNamer
     */
    private FileNamer $fileNamer;

    /**
     * Конструктор.
     *
     * @param FileDownloader    $fileDownloader    Сервис скачивания.
     * @param DocumentValidatorInterface $documentValidator Валидатор ссылок.
     * @param FileNamer         $fileNamer         Генератор имени файла ФРП.
     */
    public function __construct(
        FileDownloader $fileDownloader,
        DocumentValidatorInterface $documentValidator,
        FileNamer $fileNamer,
    ) {
        $this->fileDownloader = $fileDownloader;
        $this->documentValidator = $documentValidator;
        $this->fileNamer = $fileNamer;
    }

    /**
     * Скачивает документ по URL и сохраняет его под человекочитаемым
     * именем в указанной директории.
     *
     * @param string $url          URL для скачивания.
     * @param string $documentName Человекочитаемое название документа (из карточки).
     * @param string $measureDir   Путь к папке меры (должна существовать).
     * @return DownloadedDocument|null Результат или null при ошибке.
     */
    public function download(string $url, string $documentName, string $measureDir): ?DownloadedDocument
    {
        // ШАГ 1. Скачиваем во временный файл
        $tempFile = $measureDir . '/_download.tmp';

        try {
            $download = $this->fileDownloader->download($url, $tempFile);
        } catch (Throwable $e) {
            Logger::log(
                "DocumentDownloader: исключение при скачивании url={$url}: " . $e->getMessage()
            );
            return null;
        }

        if (!$download->success) {
            Logger::log(
                "DocumentDownloader: скачивание не удалось url={$url}: "
                . ($download->error ?? 'неизвестная ошибка')
            );
            return null;
        }

        // ШАГ 2. Определяем расширение по Content-Type
        $extension = $this->documentValidator->getExtensionFromContentType($download->contentType);

        if ($extension === 'unknown') {
            @unlink($tempFile);
            Logger::log(
                "DocumentDownloader: неизвестный Content-Type '{$download->contentType}' "
                . "для url={$url}"
            );
            return null;
        }

        // ШАГ 3. Формируем человекочитаемое имя
        $finalName = $this->fileNamer->generateFileName($url, $documentName, $extension);
        $finalPath = $measureDir . '/' . $finalName;

        // ШАГ 4. Перемещаем временный файл под финальным именем
        if (!FileHelper::move($tempFile, $finalPath)) {
            @unlink($tempFile);
            Logger::log(
                "DocumentDownloader: не удалось переместить файл '{$tempFile}' → '{$finalPath}'"
            );
            return null;
        }

        return new DownloadedDocument(
            filePath: $finalPath,
            fileName: $finalName,
            extension: $extension,
        );
    }
}

