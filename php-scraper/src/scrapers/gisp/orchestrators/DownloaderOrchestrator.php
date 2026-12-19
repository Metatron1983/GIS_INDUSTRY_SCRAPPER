<?php

namespace GispScraper\scrapers\gisp\orchestrators;

/**
 * @file
 * Оркестратор процесса скачивания документов для меры поддержки.
 * 
 * Класс связывает воедино:
 * - FileDownloader — скачивает файл по URL во временный файл
 *   (GET с sink, реальный Content-Type из ответа);
 * - DocumentValidator — по Content-Type определяет расширение
 *   (getExtensionFromContentType);
 * - FileNamer — формирует человекочитаемое имя файла;
 * - FileHelper — перемещает временный файл под финальным именем;
 * - DocumentRepository — сохраняет метаданные в БД.
 * 
 * Схема скачивания: сразу GET через FileDownloader, тип файла
 * определяется по факту из реального ответа. Предварительная
 * HEAD-проверка не выполняется: на сайтах с антибот-защитой
 * (например, gisp.gov.ru) HEAD отдаёт ложный Content-Type text/html,
 * и проверка блокирует реальный документ. Мусор (html, unknown)
 * отсекается после скачивания по реальному Content-Type.
 * 
 * Оркестратор не занимается проверкой или именованием
 * самостоятельно, а только координирует работу перечисленных
 * компонентов. Это соответствует принципу Single Responsibility.
 */

use GispScraper\infrastructure\Config;
use GispScraper\helpers\Logger;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileHelper;
use GispScraper\scrapers\gisp\interfaces\DownloaderInterface;
use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\scrapers\gisp\downloaders\FileNamer;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;

/**
 * Класс DownloaderOrchestrator управляет процессом загрузки всех документов
 * для заданной меры.
 */
class DownloaderOrchestrator implements DownloaderInterface
{
    /**
     * Сервис скачивания файлов по URL (GET с sink, реальный
     * Content-Type из ответа).
     * @var FileDownloader
     */
    private FileDownloader $fileDownloader;

    /**
     * Валидатор ссылок.
     * @var DocumentValidatorInterface
     */
    private DocumentValidatorInterface $validator;

    /**
     * Генератор имён файлов.
     * @var FileNamer
     */
    private FileNamer $namer;

    /**
     * Репозиторий для сохранения в БД.
     * @var DocumentRepository
     */
    private DocumentRepository $repository;

    /**
     * Конфигурация проекта (пути, base_url и т.п.).
     * @var array
     */
    private Config $config;

    /**
     * Конструктор.
     *
     * @param FileDownloader     $fileDownloader Сервис скачивания файлов.
     * @param DocumentValidatorInterface  $validator      Валидатор ссылок (определение
     *                                           расширения по Content-Type).
     * @param FileNamer          $namer          Генератор имён.
     * @param DocumentRepository $repository     Репозиторий для БД.
     * @param array              $config         Конфигурация (documents_path,
     *                                           base_url и др.).
     */
    public function __construct(
        FileDownloader $fileDownloader,
        DocumentValidatorInterface $validator,
        FileNamer $namer,
        DocumentRepository $repository,
        Config $config
    ) {
        $this->fileDownloader = $fileDownloader;
        $this->validator = $validator;
        $this->namer = $namer;
        $this->repository = $repository;
        $this->config = $config;
    }

    /**
     * Скачивает все документы для указанной меры.
     * 
     * Для каждого документа выполняет:
     * 1. Скачивание через FileDownloader во временный файл
     *    (GET с sink, реальный Content-Type из ответа).
     * 2. Определение расширения по Content-Type.
     * 3. Отсев мусора (html, unknown, презентации).
     * 4. Генерацию человекочитаемого имени через FileNamer.
     * 5. Перемещение временного файла под финальным именем.
     * 6. Сохранение метаданных в БД.
     * 
     * Предварительная HEAD-проверка не выполняется: на сайтах
     * с антибот-защитой HEAD отдаёт ложный Content-Type.
     * 
     * Если ни один документ не был скачан (все ссылки битые
     * или это презентации/HTML-страницы), записывает специальную
     * ошибку в БД.
     *
     * @param string $measureId  ID меры.
     * @param array  $documents  Массив данных документов (url, text, full_title).
     * @return void
     */
    public function downloadDocuments(string $measureId, array $documents): void
    {
        // Путь к папке для хранения документов этой меры
        $docPath = $this->config['documents_path'] . '/' . $measureId;
        Logger::log("Начинаем скачивание для меры {$measureId}, документов: " . count($documents));

        // Создаём папку, если её нет, иначе очищаем её
        if (!is_dir($docPath)) {
            mkdir($docPath, 0777, true);
            Logger::log("Папка для документов: {$docPath}, создана: да");
        } else {
            $this->cleanDirectory($docPath);
        }

        $validCount = 0; // счётчик успешно скачанных документов

        // Обрабатываем каждый документ
        foreach ($documents as $doc) {
            $result = $this->processDocument($measureId, $doc, $docPath);
            if ($result) {
                $validCount++;
            }
        }

        // Если были документы, но ни один не скачался – записываем ошибку
        if (!empty($documents) && $validCount === 0) {
            $this->repository->save(
                $measureId,
                'no_valid_documents',
                'error',
                null,
                null,
                null,
                'Ни одна ссылка из раздела НПА не ведёт к документу или все документы являются презентациями/HTML-страницами'
            );
        }
    }

    /**
     * Обрабатывает один документ: скачивание, определение типа,
     * сохранение.
     *
     * Схема:
     *   1. Скачать файл через FileDownloader во временный файл
     *      _download.tmp в папке меры (GET с sink, реальный
     *      Content-Type из ответа).
     *   2. Определить расширение по Content-Type.
     *   3. Отсеять мусор: html, unknown, презентации. Временный
     *      файл в этих случаях удаляется.
     *   4. Сформировать человекочитаемое имя через FileNamer.
     *   5. Переместить временный файл под финальным именем через
     *      FileHelper::move().
     *   6. Записать метаданные в documents (gisp_url, saved_filename,
     *      file_path, hash, full_title).
     *
     * Предварительная HEAD-проверка не выполняется: на сайтах
     * с антибот-защитой HEAD отдаёт ложный Content-Type. Тип файла
     * определяется по реальному GET-ответу.
     *
     * @param string $measureId ID меры.
     * @param array  $doc       Данные документа (url, text, full_title).
     * @param string $docPath   Путь к папке меры.
     * @return bool             true – документ скачан, false – ошибка или игнорирование.
     */
    private function processDocument(string $measureId, array $doc, string $docPath): bool
    {
        // Формируем абсолютный URL (если ссылка относительная)
        $url = $doc['url'];
        if (strpos($url, 'http') !== 0) {
            $url = $this->config['base_url'] . $url;
        }

        $docName = $doc['text'];
        $tempFile = $docPath . '/_download.tmp';

        // Шаг 1: скачиваем во временный файл.
        // Реальный Content-Type берётся из GET-ответа, а не из HEAD.
        $download = $this->fileDownloader->download($url, $tempFile);

        if (!$download->success) {
            $this->repository->save(
                $measureId,
                $docName,
                'unknown',
                null,
                null,
                null,
                "Ссылка: {$url} | Ошибка скачивания: " . ($download->error ?? 'неизвестная ошибка')
            );
            return false;
        }

        // Шаг 2: определяем расширение по реальному Content-Type
        $ext = $this->validator->getExtensionFromContentType($download->contentType);
        Logger::log("Скачан во временный файл: {$url} => Content-Type: {$download->contentType}, ext: {$ext}");

        // Шаг 3: неизвестный тип — удаляем temp, сохраняем ошибку
        if ($ext === 'unknown') {
            @unlink($tempFile);
            $this->repository->save(
                $measureId,
                $docName,
                'unknown',
                null,
                null,
                null,
                "Неизвестный тип документа (Content-Type: {$download->contentType}): {$url}"
            );
            return false;
        }

        // Шаг 4: HTML-страница — не документ, удаляем temp
        if ($ext === 'html') {
            @unlink($tempFile);
            $this->repository->save(
                $measureId,
                $docName,
                $ext,
                null,
                null,
                null,
                "Ссылка ведёт на HTML-страницу (не документ): {$url}"
            );
            return false;
        }

        // Шаг 5: презентации игнорируем — они не являются НПА
        $isPresentation = (stripos($docName, 'презентац') !== false || in_array($ext, ['ppt', 'pptx']));
        if ($isPresentation) {
            @unlink($tempFile);
            Logger::log("Презентация игнорируется: {$docName}, ext: {$ext}");
            $this->repository->save(
                $measureId,
                $docName,
                $ext,
                null,
                null,
                null,
                'presentation_ignored'
            );
            return false;
        }

        // Шаг 6: формируем имя и перемещаем временный файл под финальным
        $filename = $this->namer->generateFileName($url, $doc['text'], $doc['full_title'], $ext);
        $filepath = $docPath . '/' . $filename;

        if (!FileHelper::move($tempFile, $filepath)) {
            @unlink($tempFile);
            $this->repository->save(
                $measureId,
                $docName,
                $ext,
                null,
                null,
                null,
                "Не удалось переместить файл '{$tempFile}' → '{$filepath}'"
            );
            return false;
        }

        Logger::log("Скачан файл: {$filename}");
        $hash = hash_file('sha256', $filepath);

        // Шаг 7: сохраняем метаданные успешного скачивания
        $this->repository->save(
            $measureId,
            $doc['text'],
            $ext,
            $filepath,
            $hash,
            $doc['full_title'],
            null,
            $url,
            $filename
        );
        return true;
    }

    /**
     * Очищает папку (удаляет все файлы внутри, но не саму папку).
     * Используется перед скачиванием, чтобы не было старых файлов.
     *
     * @param string $dir Путь к папке.
     * @return void
     */
    private function cleanDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            $files = glob($dir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}


