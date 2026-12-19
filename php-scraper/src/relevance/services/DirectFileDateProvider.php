<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileHelper;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\RemoteFilesDateResult;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GispScraper\scrapers\legalreference\downloaders\FileNamer;
use Throwable;

/**
 * @file
 * Поставщик даты из файла, скачанного по прямой ссылке (подмодель B′).
 *
 * Отличие от подмодели B (RemoteFilesDateProvider): B загружает
 * страницу, собирает с неё ссылки на файлы, фильтрует их и выбирает
 * файл с максимальной датой. B′ ничего этого не делает — он получает
 * уже готовую прямую ссылку на файл, скачивает его и извлекает дату.
 * Нужен там, где вторая сторона даёт ссылку сразу на файл, а не на
 * страницу: params.official_url в FRP_offline_update_GISP, GISP_url в
 * legal_act_offline_update_Link_DOC и other_act_offline_update_Link_DOC.
 *
 * Два режима — по месту, куда попадает скачанный файл:
 *
 *   1. resolveGispFile() — файл по GISP_url, то есть «текущая»
 *      сторона документа, которая лежит не в хранилище ГИСП, а на
 *      внешнем сайте. Строка documents для документа карточки уже
 *      существует, но поля file_path и extracted_date в ней пустые.
 *      Файл кладётся в папку меры, сведения дописываются в documents
 *      (save() + updateExtractedDate()), чтобы подмодель A на
 *      следующем прогоне прочитала дату из уже скачанного файла.
 *      Используется сценариями *_Link_DOC.
 *
 *   2. resolveFromOtherSite() — файл найден на второй странице
 *      (сайт первоисточника, ФРП и т.п.), а строка documents занята
 *      файлом ГИСП. Писать в неё нельзя: подмодель A прочитала бы
 *      чужую дату, а путь к файлу ГИСП был бы потерян. Поэтому
 *      сведения пишутся в other_sites_documents, а documents не
 *      трогается вообще. Имя файла в папке меры задаёт вызывающий код
 *      ($fileNameBase) с приставкой, чтобы не затереть файл ГИСП.
 *
 * Имя файла в папке меры строит FileNamer по названию документа из
 * карточки. Расширение определяется через DocumentValidator: сначала
 * по Content-Type, при unknown — по magic bytes.
 *
 * Кеш. Оба режима при повторном прогоне без очистки берут уже
 * скачанный файл и его дату: resolveGispFile() — из cardDocument,
 * resolveFromOtherSite() — из other_sites_documents. Если дата в кеше
 * пустая, файл всё равно возвращается: оркестратор сам решает, что
 * делать с неизвестной датой.
 *
 * Не знает про правовые системы, не сравнивает даты, не решает,
 * какая дата правильная. Это ответственность оркестратора сценария.
 */

/**
 * Класс DirectFileDateProvider — скачать файл по прямой ссылке и
 * извлечь из него дату.
 */
final class DirectFileDateProvider
{
    /**
     * Скачивание файлов по URL.
     * @var FileDownloader
     */
    private FileDownloader $fileDownloader;

    /**
     * Извлечение даты из скачанного файла.
     * @var FileDateResolver
     */
    private FileDateResolver $fileDateResolver;

    /**
     * Определение расширения: Content-Type + magic bytes.
     * @var DocumentValidatorInterface
     */
    private DocumentValidatorInterface $documentValidator;

    /**
     * Генерация человекочитаемого имени файла.
     * @var FileNamer
     */
    private FileNamer $fileNamer;

    /**
     * Запись метаданных в таблицу documents (режим resolveGispFile()).
     * @var DocumentRepository
     */
    private DocumentRepository $documentRepository;

    /**
     * Запись сведений о файлах с других сайтов (режим resolveFromOtherSite()).
     * @var OtherSitesDocumentsRepository
     */
    private OtherSitesDocumentsRepository $otherSitesDocumentsRepository;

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
     * @param FileDownloader                $fileDownloader                Скачивание файлов.
     * @param FileDateResolver              $fileDateResolver              Извлечение даты из файла.
     * @param DocumentValidatorInterface             $documentValidator             Определение расширения.
     * @param FileNamer                     $fileNamer                     Генерация имени файла.
     * @param DocumentRepository            $documentRepository            Репозиторий documents.
     * @param OtherSitesDocumentsRepository $otherSitesDocumentsRepository Репозиторий other_sites_documents.
     * @param string                        $documentsPath                 Базовая папка для сохранённых документов.
     * @param string                        $tempPath                      Базовая папка для временного скачивания.
     * @param int                           $folderPermissions             Права доступа к создаваемым папкам.
     */
    public function __construct(
        FileDownloader $fileDownloader,
        FileDateResolver $fileDateResolver,
        DocumentValidatorInterface $documentValidator,
        FileNamer $fileNamer,
        DocumentRepository $documentRepository,
        OtherSitesDocumentsRepository $otherSitesDocumentsRepository,
        string $documentsPath,
        string $tempPath,
        int $folderPermissions
    ) {
        $this->fileDownloader = $fileDownloader;
        $this->fileDateResolver = $fileDateResolver;
        $this->documentValidator = $documentValidator;
        $this->fileNamer = $fileNamer;
        $this->documentRepository = $documentRepository;
        $this->otherSitesDocumentsRepository = $otherSitesDocumentsRepository;
        $this->documentsPath = rtrim($documentsPath, '/');
        $this->tempPath = rtrim($tempPath, '/');
        $this->folderPermissions = $folderPermissions;
    }

    /**
     * Режим *_Link_DOC: файл по GISP_url лежит на внешнем сайте.
     *
     * Строка documents для документа карточки уже создана модулем
     * gisp, но file_path и extracted_date в ней пустые — файл не
     * скачивался. Метод скачивает файл по прямой ссылке, извлекает
     * дату, кладёт файл в папку меры и дописывает сведения в
     * documents: путь, имя и дату. Благодаря этому подмодель A на
     * следующем прогоне получит дату из cardDocument, а кеш сработает
     * без повторного скачивания.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @param string $fileUrl        Прямая ссылка на файл (обычно GISP_url).
     * @return RemoteFilesDateResult Результат: дата (может быть null) + путь + имя или errorComment.
     */
    public function resolveGispFile(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $fileUrl
    ): RemoteFilesDateResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        if ($gispUrl === '') {
            return $this->error('GISP_url не задан в конфигурации документа');
        }

        if ($fileUrl === '') {
            return $this->error('Не задана прямая ссылка на файл');
        }

        // ШАГ 1. Проверка кеша: файл уже скачан ранее?
        $cachedDate = $cardDocument['extracted_date'] ?? null;
        $cachedPath = $cardDocument['file_path'] ?? null;
        if ($cachedDate !== null && $cachedPath !== null && is_file((string) $cachedPath)) {
            Logger::log(
                "DirectFileDateProvider: используем ранее скачанный файл для меры {$measureId}: "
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

        // ШАГ 2. Скачивание файла по прямой ссылке во временную папку.
        $download = $this->downloadDirect($measureId, $fileUrl);
        if ($download['error'] !== null) {
            return $this->error($download['error']);
        }

        // ШАГ 3. Перенос в папку меры под человекочитаемым именем.
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $targetPath = $this->moveToDocuments(
            $measureId,
            $download['path'],
            $fileUrl,
            $documentName
        );
        if ($targetPath === null) {
            return $this->error("Не удалось переместить файл {$download['path']} в папку меры");
        }

        // ШАГ 4. Значение и текст из скачанного файла.
        $fullTitle = (string) ($cardDocument['full_title'] ?? '');
        $resolved = $this->resolveDateAndText(
            $targetPath,
            [$fullTitle, $documentName, basename($targetPath)]
        );
        $date = $resolved['date'];
        $this->saveDocumentText($measureId, $gispUrl, $resolved['text']);

        // ШАГ 5. Запись в documents: путь, имя и дата. Дата пишется
        // отдельно через updateExtractedDate(), потому что save() её
        // не принимает (её обычно пишет DateExtractorService модуля
        // gisp, а здесь он не вызывается). Номер редакции — не дата,
        // в DATE-колонку не пишется.
        $ext = pathinfo($targetPath, PATHINFO_EXTENSION) ?: 'bin';
        $finalFilename = basename($targetPath);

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
            if ($date !== null) {
                $this->documentRepository->updateExtractedDate(
                    $measureId,
                    $gispUrl,
                    $date
                );
            }
        } catch (Throwable $e) {
            Logger::log(
                "DirectFileDateProvider: ошибка записи в documents для меры {$measureId}: "
                    . $e->getMessage()
            );
        }

        return new RemoteFilesDateResult(
            date: $date,
            filePath: $targetPath,
            savedFilename: $finalFilename,
            sourceUrl: $fileUrl,
            errorComment: null,
        );
    }

    /**
     * Режим FRP_offline_update_GISP и аналогичных сценариев: файл
     * найден на второй странице, строка documents занята файлом ГИСП.
     *
     * Отличия от resolveGispFile():
     *   - кеш читается из other_sites_documents, а не из cardDocument;
     *   - таблица documents не читается и не пишется вообще;
     *   - имя файла в папке меры задаёт вызывающий код ($fileNameBase),
     *     чтобы не совпасть с именем файла ГИСП.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title).
     * @param string $fileUrl        Прямая ссылка на файл (например, params.official_url).
     * @param string $fileNameBase   Основа имени файла в папке меры.
     * @return RemoteFilesDateResult Результат: дата (может быть null) + путь + имя или errorComment.
     */
    public function resolveFromOtherSite(
        string $measureId,
        array $documentConfig,
        array $cardDocument,
        string $fileUrl,
        string $fileNameBase
    ): RemoteFilesDateResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        if ($gispUrl === '') {
            return $this->error('GISP_url не задан в конфигурации документа');
        }

        if ($fileUrl === '') {
            return $this->error('Не задана прямая ссылка на файл');
        }

        // ШАГ 1. Проверка кеша по таблице other_sites_documents.
        $cached = $this->otherSitesDocumentsRepository->find($measureId, $gispUrl);
        if (
            $cached !== null
            && ($cached['file_path'] ?? null) !== null
            && is_file((string) $cached['file_path'])
        ) {
            Logger::log(
                "DirectFileDateProvider: используем ранее скачанный файл с другого сайта "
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

        // ШАГ 2. Скачивание файла по прямой ссылке во временную папку.
        $download = $this->downloadDirect($measureId, $fileUrl);
        if ($download['error'] !== null) {
            return $this->error($download['error']);
        }

        // ШАГ 3. Перенос в папку меры под именем с приставкой.
        $targetPath = $this->moveToDocuments(
            $measureId,
            $download['path'],
            $fileUrl,
            $fileNameBase
        );
        if ($targetPath === null) {
            return $this->error("Не удалось переместить файл {$download['path']} в папку меры");
        }

        // ШАГ 4. Значение и текст из скачанного файла.
        $resolved = $this->resolveDateAndText(
            $targetPath,
            [
                (string) ($cardDocument['full_title'] ?? ''),
                (string) ($cardDocument['document_name'] ?? ''),
                basename($targetPath),
            ]
        );
        $date = $resolved['date'];
        $this->saveDocumentText($measureId, $gispUrl, $resolved['text']);
        $finalFilename = basename($targetPath);
        $storedDate = ($date !== null && DocumentValueResolver::isDate($date)) ? $date : null;

        // ШАГ 5. Запись сведений в other_sites_documents. Ошибка
        // записи не отменяет результат: файл уже скачан и лежит в
        // папке меры, а нерабочий кеш — не повод записывать документ
        // в ошибки.
        try {
            $this->otherSitesDocumentsRepository->save(
                $measureId,
                $gispUrl,
                $fileUrl,
                $finalFilename,
                $targetPath,
                $storedDate
            );
        } catch (Throwable $e) {
            Logger::log(
                "DirectFileDateProvider: ошибка записи в other_sites_documents "
                    . "для меры {$measureId}: " . $e->getMessage()
            );
        }

        return new RemoteFilesDateResult(
            date: $date,
            filePath: $targetPath,
            savedFilename: $finalFilename,
            sourceUrl: $fileUrl,
            errorComment: null,
        );
    }

    /**
     * Скачивает файл по прямой ссылке во временную папку меры.
     *
     * Временная папка создаётся при необходимости. Расширение
     * определяется через DocumentValidator: сначала по Content-Type,
     * при unknown — по magic bytes файла.
     *
     * @param string $measureId ID меры в ГИСП.
     * @param string $fileUrl   Прямая ссылка на файл.
     * @return array{path: string, error: null}|array{path: null, error: string}
     *         path — путь к скачанному файлу во временной папке; error — причина неудачи.
     */
    private function downloadDirect(string $measureId, string $fileUrl): array
    {
        $tempDir = $this->tempPath . '/' . $measureId;
        try {
            FileHelper::ensureDirectory($tempDir, $this->folderPermissions);
        } catch (Throwable $e) {
            return [
                'path' => null,
                'error' => "Не удалось создать временную папку {$tempDir}: " . $e->getMessage(),
            ];
        }

        $tmpName = $tempDir . '/_direct_' . md5($fileUrl) . '.tmp';
        $result = $this->fileDownloader->download($fileUrl, $tmpName);
        if (!$result->success) {
            return [
                'path' => null,
                'error' => "Не удалось скачать файл {$fileUrl}: " . (string) $result->error,
            ];
        }

        $ext = $this->documentValidator->detectExtension($tmpName, $result->contentType);
        if ($ext === 'unknown') {
            $ext = 'bin';
        }

        $finalName = $tmpName . '.' . $ext;
        if (!@rename($tmpName, $finalName)) {
            return [
                'path' => null,
                'error' => "Не удалось переименовать временный файл {$tmpName} → {$finalName}",
            ];
        }

        return ['path' => $finalName, 'error' => null];
    }

    /**
     * Извлекает значение и текст из одного скачанного файла.
     *
     * @param string $filePath Путь к файлу.
     * @param array  $names    Названия документа: полное, короткое, имя файла.
     * @return array{date: string|null, text: string} Значение (дата, номер редакции или номер
     *                                                документа) и текст файла.
     */
    private function resolveDateAndText(string $filePath, array $names = []): array
    {
        $resolved = $this->fileDateResolver->resolve([$filePath], $names);
        if ($resolved === null) {
            return ['date' => null, 'text' => ''];
        }

        return [
            'date' => (string) $resolved['date'],
            'text' => (string) ($resolved['text'] ?? ''),
        ];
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
                "DirectFileDateProvider: ошибка записи document_contents "
                    . "для меры {$measureId}: " . $e->getMessage()
            );
        }
    }

    /**
     * Переносит скачанный файл в папку меры под человекочитаемым
     * именем и очищает временную папку.
     *
     * @param string $measureId    ID меры в ГИСП.
     * @param string $filePath     Путь к скачанному файлу во временной папке.
     * @param string $sourceUrl    URL, с которого скачан файл.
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
                "DirectFileDateProvider: не удалось создать папку меры {$targetDir}: " . $e->getMessage()
            );
            return null;
        }

        $targetPath = $targetDir . '/' . $finalFilename;
        if (!FileHelper::move($filePath, $targetPath)) {
            Logger::log(
                "DirectFileDateProvider: не удалось переместить файл {$filePath} → {$targetPath}"
            );
            return null;
        }

        // Очищаем временную папку от неиспользованных файлов.
        FileHelper::cleanDirectory($this->tempPath . '/' . $measureId);

        return $targetPath;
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


