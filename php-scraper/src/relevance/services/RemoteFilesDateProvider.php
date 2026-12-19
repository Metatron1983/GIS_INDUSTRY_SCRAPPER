<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileHelper;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\RemoteFilesDateResult;
use GispScraper\relevance\interfaces\FileLinkCollectorInterface;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\legalreference\downloaders\FileNamer;
use RuntimeException;
use Throwable;

/**
 * @file
 * Поставщик даты из файлов, скачанных с другого сайта.
 *
 * Общий компонент для offline_update-сценариев, где документ
 * приходится скачивать не из ГИСП, а с сайта первоисточника.
 *
 * Два режима работы — два публичных метода:
 *
 *   1. resolve() — сценарий legal_act_offline_update_Link. Документа
 *      в ГИСП нет, в таблице documents под GISP_url пустая строка:
 *      провайдер проверяет кеш по cardDocument, качает файл и
 *      дописывает сведения в documents (file_path, saved_filename,
 *      extracted_date). Это единственный режим, который пишет в
 *      documents.
 *
 *   2. resolveFromOtherSite() — сценарий other_act_offline_update_GISP
 *      и будущие сценарии с файлом на другом сайте. Документ в ГИСП
 *      есть, строка documents занята файлом ГИСП: писать в неё нельзя,
 *      иначе подмодель A прочитает чужую дату, а путь к файлу ГИСП
 *      будет потерян. Поэтому сведения пишутся в отдельную таблицу
 *      other_sites_documents, а documents не трогается вообще —
 *      ни чтение кеша, ни запись.
 *
 * Общая часть обоих режимов вынесена в приватные методы:
 * загрузка страницы и сбор ссылок, скачивание во временную папку,
 * выбор файла, перенос в storage/documents/<measure_id>/.
 *
 * Выбор файла: если из скачанных файлов удалось извлечь даты —
 * берётся файл с максимальной датой. Если ни из одного файла дату
 * извлечь не удалось — берётся первый скачанный файл, дата остаётся
 * null. Это нужно сценарию, который в таком случае сравнивает
 * содержимое документов вместо дат.
 *
 * Имя файла в папке меры задаёт вызывающий код ($fileNameBase):
 * сценарий, где файл ГИСП уже лежит в этой папке, передаёт имя с
 * приставкой, чтобы не затереть файл ГИСП.
 *
 * Не знает про правовые системы, не сравнивает даты. Это
 * ответственность оркестратора сценария.
 *
 * Временная папка — relevance['temp_path']/<measure_id>/. После
 * успешного переноса выбранного файла содержимое временной папки
 * очищается.
 */

/**
 * Класс RemoteFilesDateProvider — получить дату из файлов на другом сайте.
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
    private FileLinkCollectorInterface $fileLinkCollector;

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
     * Запись метаданных в таблицу documents (только режим resolve()).
     * @var DocumentRepository
     */
    private DocumentRepository $documentRepository;

    /**
     * Запись сведений о файлах с других сайтов (режим resolveFromOtherSite()).
     * @var OtherSitesDocumentsRepository
     */
    private OtherSitesDocumentsRepository $otherSitesDocumentsRepository;

    /**
     * Определение расширения: Content-Type + magic bytes.
     * @var DocumentValidatorInterface
     */
    private DocumentValidatorInterface $documentValidator;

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
     * @param WebPageFetcher                  $webPageFetcher                  Загрузчик HTML.
     * @param FileLinkCollector               $fileLinkCollector               Сборщик ссылок.
     * @param FileDownloader                  $fileDownloader                  Скачивание файлов.
     * @param FileDateResolver                $fileDateResolver                Извлечение дат.
     * @param FileNamer                       $fileNamer                       Генерация имени файла.
     * @param DocumentRepository              $documentRepository              Репозиторий documents.
     * @param OtherSitesDocumentsRepository   $otherSitesDocumentsRepository   Репозиторий other_sites_documents.
     * @param DocumentValidatorInterface               $documentValidator               Определение расширения.
     * @param string                          $documentsPath                   Базовая папка для сохранённых документов.
     * @param string                          $tempPath                        Базовая папка для временного скачивания.
     * @param int                             $folderPermissions               Права доступа к создаваемым папкам.
     */
    public function __construct(
        WebPageFetcher $webPageFetcher,
        FileLinkCollectorInterface $fileLinkCollector,
        FileDownloader $fileDownloader,
        FileDateResolver $fileDateResolver,
        FileNamer $fileNamer,
        DocumentRepository $documentRepository,
        OtherSitesDocumentsRepository $otherSitesDocumentsRepository,
        DocumentValidatorInterface $documentValidator,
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
        $this->otherSitesDocumentsRepository = $otherSitesDocumentsRepository;
        $this->documentValidator = $documentValidator;
        $this->documentsPath = rtrim($documentsPath, '/');
        $this->tempPath = rtrim($tempPath, '/');
        $this->folderPermissions = $folderPermissions;
    }

    /**
     * Режим сценария legal_act_offline_update_Link.
     *
     * Получает дату из файлов на внешнем сайте по адресу страницы,
     * переданному вызывающим кодом. Проверяет кеш по cardDocument,
     * скачивает файлы, выбирает файл с максимальной датой, сохраняет
     * его в папку меры и дописывает сведения в таблицу documents.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     *                               Из params читается только target_words.
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @param string $pageUrl        Адрес страницы, с которой собираются
     *                               ссылки на файлы.
     * @return RemoteFilesDateResult Результат: дата + путь + имя или errorComment.
     */
    public function resolve(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $pageUrl
    ): RemoteFilesDateResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        if ($gispUrl === '') {
            return $this->error('GISP_url не задан в конфигурации документа');
        }

        if ($pageUrl === '') {
            return $this->error('Не задан адрес страницы для поиска файлов');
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

        // ШАГ 2. Скачивание файлов со страницы во временную папку.
        $downloadResult = $this->downloadFilesToTemp($measureId, $pageUrl, $documentConfig, $cardDocument);
        if ($downloadResult['error'] !== null) {
            return $this->error($downloadResult['error']);
        }

        // ШАГ 3. Выбор файла и перенос в папку меры.
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $chosen = $this->chooseFile($downloadResult['downloaded']);
        if ($chosen === null) {
            return $this->error('Не удалось скачать ни одного файла со страницы');
        }

        $targetPath = $this->moveToDocuments(
            $measureId,
            $chosen['file_path'],
            $chosen['source_url'],
            $documentName
        );
        if ($targetPath === null) {
            return $this->error("Не удалось переместить файл {$chosen['file_path']} в папку меры");
        }

        $this->saveDocumentText($measureId, $gispUrl, (string) ($chosen['text'] ?? ''));

        // ШАГ 4. Запись в documents: save() + updateExtractedDate().
        // save() не принимает extracted_date (его обычно пишет
        // DateExtractorService из gisp-модуля). В этом сценарии
        // DateExtractorService не вызывается, поэтому дату пишем
        // отдельно через updateExtractedDate() — для работы кеша
        // при следующем прогоне без очистки.
        $ext = pathinfo($targetPath, PATHINFO_EXTENSION) ?: 'bin';
        $finalFilename = basename($targetPath);
        $fullTitle = (string) ($cardDocument['full_title'] ?? '');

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
            if ($chosen['date'] !== null) {
                $this->documentRepository->updateExtractedDate(
                    $measureId,
                    $gispUrl,
                    $chosen['date']
                );
            }
        } catch (Throwable $e) {
            Logger::log(
                "RemoteFilesDateProvider: ошибка записи в documents для меры {$measureId}: "
                    . $e->getMessage()
            );
        }

        return new RemoteFilesDateResult(
            date: $chosen['date'],
            filePath: $targetPath,
            savedFilename: $finalFilename,
            sourceUrl: $chosen['source_url'],
            errorComment: null,
        );
    }

    /**
     * Режим сценариев с файлом на другом сайте при заполненной
     * записи документа в ГИСП (other_act_offline_update_GISP и
     * будущие аналогичные).
     *
     * Отличия от resolve():
     *   - кеш читается из other_sites_documents, а не из cardDocument;
     *   - таблица documents не читается и не пишется вообще — файл
     *     ГИСП в ней остаётся нетронутым;
     *   - имя файла в папке меры задаёт вызывающий код ($fileNameBase),
     *     чтобы не совпасть с именем файла ГИСП;
     *   - при отсутствии дат возвращается путь к первому скачанному
     *     файлу с date = null — для сравнения содержимого.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     *                               Из params читается только target_words.
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title).
     * @param string $pageUrl        Адрес страницы первоисточника.
     * @param string $fileNameBase   Основа имени файла в папке меры.
     * @return RemoteFilesDateResult Результат: дата (может быть null) + путь + имя или errorComment.
     */
    public function resolveFromOtherSite(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $pageUrl,
        string $fileNameBase
    ): RemoteFilesDateResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        if ($gispUrl === '') {
            return $this->error('GISP_url не задан в конфигурации документа');
        }

        if ($pageUrl === '') {
            return $this->error('Не задан адрес страницы первоисточника');
        }

        // ШАГ 1. Проверка кеша по таблице other_sites_documents.
        $cached = $this->otherSitesDocumentsRepository->find($measureId, $gispUrl);
        if (
            $cached !== null
            && ($cached['file_path'] ?? null) !== null
            && is_file((string) $cached['file_path'])
        ) {
            Logger::log(
                "RemoteFilesDateProvider: используем ранее скачанный файл с другого сайта "
                    . "для меры {$measureId}: " . $cached['file_path']
            );

            return new RemoteFilesDateResult(
                date: $cached['extracted_date'] !== null ? (string) $cached['extracted_date'] : null,
                filePath: (string) $cached['file_path'],
                savedFilename: $cached['saved_filename'] !== null
                    ? (string) $cached['saved_filename']
                    : basename((string) $cached['file_path']),
                sourceUrl: $cached['source_url'] !== null ? (string) $cached['source_url'] : null,
                errorComment: null,
            );
        }

        // ШАГ 2. Скачивание файлов со страницы первоисточника.
        $downloadResult = $this->downloadFilesToTemp($measureId, $pageUrl, $documentConfig, $cardDocument);
        if ($downloadResult['error'] !== null) {
            return $this->error($downloadResult['error']);
        }

        // ШАГ 3. Выбор файла и перенос в папку меры.
        $chosen = $this->chooseFile(
            $downloadResult['downloaded'],
            [
                (string) ($cardDocument['full_title'] ?? ''),
                (string) ($cardDocument['document_name'] ?? ''),
            ]
        );
        if ($chosen === null) {
            return $this->error('Не удалось скачать ни одного файла со страницы');
        }

        $targetPath = $this->moveToDocuments(
            $measureId,
            $chosen['file_path'],
            $chosen['source_url'],
            $fileNameBase
        );
        if ($targetPath === null) {
            return $this->error("Не удалось переместить файл {$chosen['file_path']} в папку меры");
        }

        $this->saveDocumentText($measureId, $gispUrl, (string) ($chosen['text'] ?? ''));

        $finalFilename = basename($targetPath);
        $storedDate = $chosen['date'] !== null ? (string) $chosen['date'] : null;

        // ШАГ 4. Запись сведений в other_sites_documents.
        // Ошибка записи не отменяет результат проверки: файл уже
        // скачан и лежит в папке меры, а нерабочий кеш — не повод
        // записывать документ в ошибки. Пишем в лог и продолжаем.
        try {
            $this->otherSitesDocumentsRepository->save(
                $measureId,
                $gispUrl,
                $chosen['source_url'],
                $finalFilename,
                $targetPath,
                $storedDate
            );
        } catch (Throwable $e) {
            Logger::log(
                "RemoteFilesDateProvider: ошибка записи в other_sites_documents "
                    . "для меры {$measureId}: " . $e->getMessage()
            );
        }

        return new RemoteFilesDateResult(
            date: $chosen['date'],
            filePath: $targetPath,
            savedFilename: $finalFilename,
            sourceUrl: $chosen['source_url'],
            errorComment: null,
        );
    }

    /**
     * Загружает страницу, собирает ссылки на файлы и скачивает их
     * во временную папку меры.
     *
     * Временная папка создаётся при необходимости. Файлы, которые
     * не удалось скачать, пропускаются с записью в лог. Расширение
     * определяется через DocumentValidator: сначала по Content-Type,
     * при unknown — по magic bytes файла.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param string $pageUrl        Адрес страницы со ссылками.
     * @param array  $documentConfig Данные документа из JSON (target_words).
     * @param array  $cardDocument   Данные документа из карточки (названия).
     * @return array{downloaded: array<string, string>, error: string|null}
     *         downloaded — карта [локальный путь => URL источника]; error — причина неудачи.
     */
    private function downloadFilesToTemp(
        string $measureId,
        string $pageUrl,
        array $documentConfig,
        array $cardDocument
    ): array {
        // Загрузка HTML.
        $html = $this->webPageFetcher->fetch($pageUrl);
        if ($html === null) {
            return ['downloaded' => [], 'error' => "Не удалось загрузить страницу {$pageUrl}"];
        }

        // Сбор ссылок на файлы.
        $targetWords = $documentConfig['params']['target_words'] ?? false;
        $fullTitle = (string) ($cardDocument['full_title'] ?? '');
        $documentName = (string) ($cardDocument['document_name'] ?? '');

        try {
            $links = $this->fileLinkCollector->collect(
                $html,
                $pageUrl,
                $targetWords,
                $fullTitle,
                $documentName
            );
        } catch (RuntimeException $e) {
            return ['downloaded' => [], 'error' => $e->getMessage()];
        }

        // Скачивание всех файлов во временную папку.
        $tempDir = $this->tempPath . '/' . $measureId;
        try {
            FileHelper::ensureDirectory($tempDir, $this->folderPermissions);
        } catch (Throwable $e) {
            return [
                'downloaded' => [],
                'error' => "Не удалось создать временную папку {$tempDir}: " . $e->getMessage(),
            ];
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
            return ['downloaded' => [], 'error' => 'Не удалось скачать ни одного файла со страницы'];
        }

        return ['downloaded' => $downloaded, 'error' => null];
    }

    /**
     * Выбирает файл из скачанных.
     *
     * Если из файлов удалось извлечь даты — берётся файл с
     * максимальной датой. Если ни из одного файла дата не
     * извлечена — берётся первый скачанный, дата остаётся null.
     * Такой результат нужен сценариям, которые в этом случае
     * сравнивают содержимое документов.
     *
     * @param array<string, string> $downloaded Карта [локальный путь => URL источника].
     * @param array                 $names      Названия документа: полное, короткое.
     * @return array{file_path: string, date: string|null, source_url: string}|null
     *         Выбранный файл или null, если карта пуста.
     */
    private function chooseFile(array $downloaded, array $names = []): ?array
    {
        if ($downloaded === []) {
            return null;
        }

        $best = $this->fileDateResolver->resolve(array_keys($downloaded), $names);
        if ($best !== null) {
            return [
                'file_path' => $best['file_path'],
                'date' => $best['date'],
                'source_url' => $downloaded[$best['file_path']],
                'text' => (string) ($best['text'] ?? ''),
            ];
        }

        // Ни одной даты не извлечено. Берём первый скачанный файл:
        // сценарий сравнит его содержимое с содержимым файла ГИСП.
        $firstPath = array_key_first($downloaded);
        Logger::log(
            "RemoteFilesDateProvider: ни из одного файла дата не извлечена, "
                . "для сравнения содержимого выбран первый файл: {$firstPath}"
        );

        return [
            'file_path' => $firstPath,
            'date' => null,
            'source_url' => $downloaded[$firstPath],
            'text' => '',
        ];
    }

    /**
     * Переносит скачанный файл в папку меры под человекочитаемым
     * именем и очищает временную папку.
     *
     * @param string $measureId  ID меры в ГИСП.
     * @param string $filePath   Путь к скачанному файлу во временной папке.
     * @param string $sourceUrl  URL, с которого скачан файл.
     * @param string $fileNameBase Основа имени файла в папке меры.
     * @return string|null Путь к сохранённому файлу или null при ошибке.
     */
    private function moveToDocuments(
        string $measureId,
        string $filePath,
        string $sourceUrl,
        string $fileNameBase
    ): ?string {
        $ext = pathinfo($filePath, PATHINFO_EXTENSION) ?: 'bin';
        $finalFilename = $this->fileNamer->generateFileName(
            $sourceUrl,
            $fileNameBase,
            $ext
        );

        $targetDir = $this->documentsPath . '/' . $measureId;
        try {
            FileHelper::ensureDirectory($targetDir, $this->folderPermissions);
        } catch (Throwable $e) {
            Logger::log(
                "RemoteFilesDateProvider: не удалось создать папку меры {$targetDir}: " . $e->getMessage()
            );
            return null;
        }

        $targetPath = $targetDir . '/' . $finalFilename;
        if (!FileHelper::move($filePath, $targetPath)) {
            Logger::log(
                "RemoteFilesDateProvider: не удалось переместить файл {$filePath} → {$targetPath}"
            );
            return null;
        }

        // Очищаем временную папку от неиспользованных файлов.
        FileHelper::cleanDirectory($this->tempPath . '/' . $measureId);

        return $targetPath;
    }

    /**
     * Сохраняет извлечённый текст документа в document_contents.
     *
     * Одна запись на документ (upsert по document_id). Ошибка записи
     * не отменяет проверку: файл уже скачан и обработан.
     *
     * @param string $measureId ID меры в ГИСП.
     * @param string $gispUrl   URL документа из карточки ГИСП.
     * @param string $text      Извлечённый текст.
     * @return void
     */
    private function saveDocumentText(string $measureId, string $gispUrl, string $text): void
    {
        if ($text === '') {
            return;
        }

        try {
            $documentId = $this->documentRepository->findIdByGispUrl($measureId, $gispUrl);
            if ($documentId !== null) {
                $this->documentRepository->saveDocumentContent($documentId, $text);
            }
        } catch (Throwable $e) {
            Logger::log(
                "RemoteFilesDateProvider: ошибка записи document_contents "
                    . "для меры {$measureId}: " . $e->getMessage()
            );
        }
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


