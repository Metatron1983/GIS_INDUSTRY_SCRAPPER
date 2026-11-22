<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileHelper;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\RemoteFilesDateResult;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\legalreference\downloaders\FileNamer;
use RuntimeException;
use Throwable;

/**
 * @file
 * Поставщик даты из файлов, скачанных с внешнего сайта.
 *
 * Общий компонент для offline_update-сценариев, где первичный
 * документ размещён не в ГИСП, а на внешнем сайте: legal_act_offline_
 * update_Link, FRP_offline_update_Link, FRP_offline_update_Link_DOC,
 * other_act_offline_update_Link_DOC и любые будущие сценарии
 * такого типа.
 *
 * Логика:
 *   1. Проверить cardDocument: если там уже есть непустые file_path
 *      и extracted_date, и файл по этому пути существует на диске —
 *      использовать готовые данные, не скачивать повторно. Это
 *      защита от повторного скачивания при прогоне без очистки
 *      (CLEAN_START=false).
 *   2. Определить целевой URL страницы: params.target_url, если он
 *      задан, непустой и не равен 'GISP_url'; иначе GISP_url.
 *   3. Загрузить HTML через WebPageFetcher (Guzzle → fallback
 *      Selenium).
 *   4. Собрать ссылки на файлы через FileLinkCollector. Collector
 *      бросает RuntimeException при нарушении сценария или
 *      отсутствии совпадений — превращаем в errorComment.
 *   5. Скачать все файлы во временную папку через FileDownloader.
 *      Расширение определяем через DocumentValidator::detectExtension:
 *      сначала по Content-Type, при unknown — по magic bytes файла.
 *      Ошибки скачивания отдельных файлов — лог и пропуск.
 *   6. Извлечь даты из скачанных файлов через FileDateResolver,
 *      выбрать файл с максимальной датой.
 *   7. Сформировать человекочитаемое имя через legalreference/
 *      downloaders/FileNamer, переместить файл в
 *      storage/documents/<measure_id>/ через FileHelper.
 *   8. Записать метаданные в таблицу documents через
 *      DocumentRepository::save() (file_path, saved_filename) и
 *      отдельно — extracted_date через updateExtractedDate().
 *      Два вызова: save() не принимает extracted_date (его обычно
 *      пишет DateExtractorService из gisp-модуля, а в этом сценарии
 *      он не вызывается). Кеш для повторного прогона без очистки
 *      (CLEAN_START=false) работает благодаря extracted_date в
 *      documents.
 *   9. Вернуть RemoteFilesDateResult.
 *
 * Не знает про правовые системы, не сравнивает даты с эталоном.
 * Это ответственность оркестратора сценария (композиция B + C + D).
 *
 * Временная папка — relevance['temp_path']/<measure_id>/. После
 * успешного переноса выбранного файла содержимое временной папки
 * очищается.
 */

/**
 * Класс RemoteFilesDateProvider — получить дату из файлов на внешнем сайте.
 */
final class RemoteFilesDateProvider
{
    /**
     * Загрузчик HTML с fallback Guzzle → Selenium.
     * @var WebPageFetcher
     */
    private WebPageFetcher $webPageFetcher;

    /**
     * Сборщик ссылок на файлы.
     * @var FileLinkCollector
     */
    private FileLinkCollector $fileLinkCollector;

    /**
     * Скачивание файлов по URL.
     * @var FileDownloader
     */
    private FileDownloader $fileDownloader;

    /**
     * Извлечение дат из файлов, выбор максимальной.
     * @var FileDateResolver
     */
    private FileDateResolver $fileDateResolver;

    /**
     * Генерация человекочитаемого имени файла.
     * @var FileNamer
     */
    private FileNamer $fileNamer;

    /**
     * Запись метаданных в таблицу documents.
     * @var DocumentRepository
     */
    private DocumentRepository $documentRepository;

    /**
     * Определение расширения: Content-Type + magic bytes.
     * @var DocumentValidator
     */
    private DocumentValidator $documentValidator;

    /**
     * Базовая папка для сохранённых документов.
     * @var string
     */
    private string $documentsPath;

    /**
     * Базовая папка для временного скачивания.
     * @var string
     */
    private string $tempPath;

    /**
     * Права доступа к создаваемым папкам.
     * @var int
     */
    private int $folderPermissions;

    /**
     * Конструктор.
     *
     * @param WebPageFetcher     $webPageFetcher     Загрузчик HTML.
     * @param FileLinkCollector  $fileLinkCollector  Сборщик ссылок.
     * @param FileDownloader     $fileDownloader     Скачивание файлов.
     * @param FileDateResolver   $fileDateResolver   Извлечение дат.
     * @param FileNamer          $fileNamer          Генерация имени файла.
     * @param DocumentRepository $documentRepository Репозиторий documents.
     * @param DocumentValidator  $documentValidator  Определение расширения.
     * @param string             $documentsPath      Базовая папка для сохранённых документов.
     * @param string             $tempPath           Базовая папка для временного скачивания.
     * @param int                $folderPermissions  Права доступа к создаваемым папкам.
     */
    public function __construct(
        WebPageFetcher $webPageFetcher,
        FileLinkCollector $fileLinkCollector,
        FileDownloader $fileDownloader,
        FileDateResolver $fileDateResolver,
        FileNamer $fileNamer,
        DocumentRepository $documentRepository,
        DocumentValidator $documentValidator,
        string $documentsPath,
        string $tempPath,
        int $folderPermissions
    ) {
        $this->webPageFetcher = $webPageFetcher;
        $this->fileLinkCollector = $fileLinkCollector;
        $this->fileDownloader = $fileDownloader;
        $this->fileDateResolver = $fileDateResolver;
        $this->fileNamer = $fileNamer;
        $this->documentRepository = $documentRepository;
        $this->documentValidator = $documentValidator;
        $this->documentsPath = rtrim($documentsPath, '/');
        $this->tempPath = rtrim($tempPath, '/');
        $this->folderPermissions = $folderPermissions;
    }

    /**
     * Получает дату из файлов на внешнем сайте по конфигурации документа.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @return RemoteFilesDateResult Результат: дата + путь + имя или errorComment.
     */
    public function resolve(
        string $measureId,
        array $documentConfig,
        array $cardDocument
    ): RemoteFilesDateResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        if ($gispUrl === '') {
            return $this->error('GISP_url не задан в конфигурации документа');
        }

        // ШАГ 1. Проверка кеша: файл уже скачан ранее?
        $cachedDate = $cardDocument['extracted_date'] ?? null;
        $cachedPath = $cardDocument['file_path'] ?? null;
        if ($cachedDate !== null && $cachedPath !== null && is_file((string) $cachedPath)) {
            Logger::log(
                "RemoteFilesDateProvider: используем ранее скачанный файл для меры {$measureId}: "
                    . $cachedPath . " (дата {$cachedDate})"
            );

            return new RemoteFilesDateResult(
                date: (string) $cachedDate,
                filePath: (string) $cachedPath,
                savedFilename: basename((string) $cachedPath),
                sourceUrl: null,
                errorComment: null,
            );
        }

        // ШАГ 2. Определение целевого URL
        $targetUrl = (string) ($documentConfig['params']['target_url'] ?? '');
        if ($targetUrl === '' || $targetUrl === 'GISP_url') {
            $targetUrl = $gispUrl;
        }

        // ШАГ 3. Загрузка HTML
        $html = $this->webPageFetcher->fetch($targetUrl);
        if ($html === null) {
            return $this->error("Не удалось загрузить страницу {$targetUrl}");
        }

        // ШАГ 4. Сбор ссылок на файлы
        $targetWords = $documentConfig['params']['target_words'] ?? false;
        $fullTitle = (string) ($cardDocument['full_title'] ?? '');
        $documentName = (string) ($cardDocument['document_name'] ?? '');

        try {
            $links = $this->fileLinkCollector->collect(
                $html,
                $targetUrl,
                $targetWords,
                $fullTitle,
                $documentName
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        // ШАГ 5. Скачивание всех файлов во временную папку
        $tempDir = $this->tempPath . '/' . $measureId;
        try {
            FileHelper::ensureDirectory($tempDir, $this->folderPermissions);
        } catch (Throwable $e) {
            return $this->error(
                "Не удалось создать временную папку {$tempDir}: " . $e->getMessage()
            );
        }

        /** @var array<string, string> $downloaded [localPath => sourceUrl] */
        $downloaded = [];
        foreach ($links as $link) {
            $tmpName = $tempDir . '/_download_' . md5($link) . '.tmp';
            $result = $this->fileDownloader->download($link, $tmpName);
            if (!$result->success) {
                Logger::log(
                    "RemoteFilesDateProvider: не удалось скачать {$link}: " . (string) $result->error
                );
                continue;
            }

            // Определение расширения: Content-Type, при 'unknown' — magic bytes.
            $ext = $this->documentValidator->detectExtension($tmpName, $result->contentType);
            if ($ext === 'unknown') {
                $ext = 'bin';
            }

            $finalName = $tmpName . '.' . $ext;
            if (!@rename($tmpName, $finalName)) {
                Logger::log(
                    "RemoteFilesDateProvider: не удалось переименовать временный файл {$tmpName} → {$finalName}"
                );
                continue;
            }

            $downloaded[$finalName] = $link;
        }

        if ($downloaded === []) {
            return $this->error('Не удалось скачать ни одного файла со страницы');
        }

        // ШАГ 6. Извлечение дат и выбор файла с максимальной датой
        $best = $this->fileDateResolver->resolve(array_keys($downloaded));
        if ($best === null) {
            return $this->error('Ни из одного скачанного файла не удалось извлечь дату');
        }

        // ШАГ 7. Имя файла + перенос в целевую папку
        $bestSourceUrl = $downloaded[$best['file_path']];
        $ext = pathinfo($best['file_path'], PATHINFO_EXTENSION) ?: 'bin';
        $finalFilename = $this->fileNamer->generateFileName(
            $bestSourceUrl,
            $documentName,
            $ext
        );

        $targetDir = $this->documentsPath . '/' . $measureId;
        try {
            FileHelper::ensureDirectory($targetDir, $this->folderPermissions);
        } catch (Throwable $e) {
            return $this->error(
                "Не удалось создать папку меры {$targetDir}: " . $e->getMessage()
            );
        }

        $targetPath = $targetDir . '/' . $finalFilename;
        if (!FileHelper::move($best['file_path'], $targetPath)) {
            return $this->error(
                "Не удалось переместить файл {$best['file_path']} → {$targetPath}"
            );
        }

        // Очищаем временную папку от неиспользованных файлов
        FileHelper::cleanDirectory($tempDir);

        // ШАГ 8. Запись в documents: save() + updateExtractedDate().
        // save() не принимает extracted_date (его обычно пишет
        // DateExtractorService из gisp-модуля). В этом сценарии
        // DateExtractorService не вызывается, поэтому дату пишем
        // отдельно через updateExtractedDate() — для работы кеша
        // при следующем прогоне без очистки.
        try {
            $this->documentRepository->save(
                $measureId,
                $documentName,
                $ext,
                $targetPath,
                null,
                $fullTitle,
                null,
                $gispUrl,
                $finalFilename
            );
            $this->documentRepository->updateExtractedDate(
                $measureId,
                $gispUrl,
                (string) $best['date']
            );
        } catch (Throwable $e) {
            Logger::log(
                "RemoteFilesDateProvider: ошибка записи в documents для меры {$measureId}: "
                    . $e->getMessage()
            );
        }

        return new RemoteFilesDateResult(
            date: $best['date'],
            filePath: $targetPath,
            savedFilename: $finalFilename,
            sourceUrl: $bestSourceUrl,
            errorComment: null,
        );
    }

    /**
     * Собирает результат с ошибкой.
     *
     * @param string $errorComment Причина ошибки.
     * @return RemoteFilesDateResult
     */
    private function error(string $errorComment): RemoteFilesDateResult
    {
        return new RemoteFilesDateResult(
            date: null,
            filePath: null,
            savedFilename: null,
            sourceUrl: null,
            errorComment: $errorComment,
        );
    }
}