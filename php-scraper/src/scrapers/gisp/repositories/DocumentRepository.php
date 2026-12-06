<?php

namespace GispScraper\scrapers\gisp\repositories;

/**
 * @file
 * Репозиторий для работы с таблицей documents.
 * 
 * Записывает метаданные документа: ID меры, URL источника,
 * короткое имя документа, имя файла в папке, тип, путь к сохранённому
 * файлу, хеш, полное название, ошибку скачивания.
 * 
 * Таблица documents — полный реестр документов меры из карточки ГИСП.
 * Запись создаётся MeasureProcessor для каждого документа из npa_links
 * (даже если файл не скачивается). DownloaderOrchestrator затем
 * дополняет её данными о скачивании (file_path, file_hash,
 * saved_filename, document_type, download_error). Один документ —
 * одна запись: ключ uniq_measure_gisp_url (measure_id, gisp_url).
 * Вставка идёт через INSERT ... ON DUPLICATE KEY UPDATE, поэтому
 * повторные прогоны обновляют существующую строку, а не создают дубль.
 * 
 * Читает документы меры: путь к скачанному файлу и извлечённую дату
 * (для передачи в relevance-модуль через MeasureProcessor и
 * document_relevance_checker.php).
 * 
 * Отдельный метод updateExtractedDate() — для случая, когда дату
 * извлекает не gisp-модуль, а relevance (сценарий
 * legal_act_offline_update_Link: RemoteFilesDateProvider сам скачал
 * файл с внешнего сайта и сам извлёк дату через FileDateResolver).
 * DateExtractorService в этом сценарии не вызывается, поэтому дату
 * в documents надо записать отдельно, иначе кеш не сработает при
 * следующем прогоне без очистки.
 * 
 * Это отдельный класс, чтобы логика работы с БД была изолирована от
 * скачивания. В будущем его легко заменить на другой драйвер
 * (например, Elasticsearch), не трогая остальной код.
 */

use PDO;

/**
 * Класс DocumentRepository отвечает за операции с таблицей documents.
 * 
 * Поддерживает вставку новой записи с обновлением существующей
 * (save, INSERT ... ON DUPLICATE KEY UPDATE по uniq_measure_gisp_url),
 * чтение документов меры (findByMeasureId) и запись извлечённой
 * даты (updateExtractedDate). Методы удаления добавляются по мере
 * необходимости.
 */
class DocumentRepository
{
    /**
     * Подключение к базе данных.
     * @var PDO
     */
    private PDO $db;

    /**
     * Конструктор.
     *
     * @param PDO $db Активное подключение к БД (уже с настроенным PDO::ERRMODE_EXCEPTION).
     */
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Сохраняет запись о документе в таблицу documents.
     *
     * Использует INSERT ... ON DUPLICATE KEY UPDATE по уникальному
     * ключу uniq_measure_gisp_url (measure_id, gisp_url):
     *   - первый вызов (MeasureProcessor, до скачивания) создаёт
     *     запись с базовыми полями: document_name, full_title,
     *     gisp_url; остальные поля NULL;
     *   - второй вызов (DownloaderOrchestrator, после скачивания)
     *     обновляет ту же строку: file_path, file_hash,
     *     saved_filename, document_type, download_error;
     *   - повторный прогон не создаёт дубль, а обновляет значения.
     *
     * Если gisp_url пустой (запись об ошибке без привязки к URL),
     * уникальный ключ не сработает и будет создана новая строка.
     * Это допустимо для служебных записей вроде no_valid_documents.
     *
     * Поле extracted_date здесь не заполняется. Его пишет либо
     * DateExtractorService (для gisp-модуля), либо
     * updateExtractedDate() (для RemoteFilesDateProvider, сценарий
     * legal_act_offline_update_Link).
     *
     * @param string      $measureId     ID меры (связь с таблицей measures).
     * @param string      $documentName  Короткое имя документа (из карточки ГИСП).
     * @param string      $documentType  MIME-тип или расширение (pdf, docx и т.д.).
     * @param string|null $filePath      Путь к сохранённому файлу (если скачали).
     * @param string|null $fileHash      SHA256-хеш файла (для проверки целостности).
     * @param string|null $fullTitle     Полное название документа (из атрибута title).
     * @param string|null $downloadError Текст ошибки, если скачивание не удалось.
     * @param string|null $gispUrl       URL документа из карточки ГИСП (откуда скачан).
     * @param string|null $savedFilename Имя файла в папке (человекочитаемое, от FileNamer).
     * @return void
     */
    public function save(
        string $measureId,
        string $documentName,
        string $documentType,
        ?string $filePath = null,
        ?string $fileHash = null,
        ?string $fullTitle = null,
        ?string $downloadError = null,
        ?string $gispUrl = null,
        ?string $savedFilename = null
    ): void {
        // INSERT ... ON DUPLICATE KEY UPDATE по uniq_measure_gisp_url
        // (measure_id, gisp_url): один документ — одна запись.
        // Первый вызов создаёт базовую запись, второй (после скачивания)
        // дополняет её. Повторный прогон обновляет значения.
        $stmt = $this->db->prepare("
            INSERT INTO documents 
            (measure_id, document_name, document_type, file_path, file_hash, full_title, download_error, gisp_url, saved_filename)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                document_name = VALUES(document_name),
                document_type = VALUES(document_type),
                file_path = VALUES(file_path),
                file_hash = VALUES(file_hash),
                full_title = VALUES(full_title),
                download_error = VALUES(download_error),
                saved_filename = VALUES(saved_filename)
        ");

        // Выполняем с переданными значениями
        $stmt->execute([
            $measureId,
            $documentName,
            $documentType,
            $filePath,
            $fileHash,
            $fullTitle,
            $downloadError,
            $gispUrl,
            $savedFilename
        ]);
    }

    /**
     * Записывает извлечённую дату в documents.extracted_date.
     *
     * Используется relevance-модулем (RemoteFilesDateProvider,
     * сценарий legal_act_offline_update_Link), когда дату извлекает
     * он сам, а не DateExtractorService. Запись в documents уже
     * создана ранее (MeasureProcessor::registerCardDocuments), так
     * что UPDATE по уникальному ключу (measure_id, gisp_url) должен
     * сработать. Если записи нет — UPDATE просто не затронет ни
     * одной строки, ошибки не будет. Это допустимо: файл уже
     * сохранён, дата в DTO возвращена, а в documents инфа
     * появится при следующем вызове save() из gisp-модуля.
     *
     * @param string $measureId ID меры.
     * @param string $gispUrl   URL документа из карточки ГИСП.
     * @param string $date      Извлечённая дата в формате Y-m-d.
     * @return void
     */
    public function updateExtractedDate(
        string $measureId,
        string $gispUrl,
        string $date
    ): void {
        $stmt = $this->db->prepare("
            UPDATE documents
            SET extracted_date = ?
            WHERE measure_id = ? AND gisp_url = ?
        ");
        $stmt->execute([$date, $measureId, $gispUrl]);
    }

    /**
     * Возвращает ID документа меры по URL из карточки ГИСП.
     *
     * @param string $measureId ID меры.
     * @param string $gispUrl   URL документа из карточки ГИСП.
     * @return int|null ID документа или null, если записи нет.
     */
    public function findIdByGispUrl(string $measureId, string $gispUrl): ?int
    {
        $stmt = $this->db->prepare("
            SELECT id
            FROM documents
            WHERE measure_id = ? AND gisp_url = ?
            LIMIT 1
        ");
        $stmt->execute([$measureId, $gispUrl]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Сохраняет извлечённый текст документа в document_contents.
     *
     * Одна запись на документ: INSERT ... ON DUPLICATE KEY UPDATE
     * по уникальному ключу document_id. Повторное извлечение
     * перезаписывает текст и время, дублей не создаёт.
     *
     * @param int    $documentId ID документа (documents.id).
     * @param string $text       Извлечённый текст.
     * @return void
     */
    public function saveDocumentContent(int $documentId, string $text): void
    {
        if ($documentId <= 0 || $text === '') {
            return;
        }

        $stmt = $this->db->prepare("
            INSERT INTO document_contents (document_id, content_text, extracted_at)
            VALUES (?, ?, CURRENT_TIMESTAMP)
            ON DUPLICATE KEY UPDATE
                content_text = VALUES(content_text),
                extracted_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([$documentId, $text]);
    }

    /**
     * Возвращает документы меры из таблицы documents.
     *
     * Используется MeasureProcessor::buildCardDocuments() для передачи
     * в relevance-модуль пути к скачанному файлу и извлечённой даты,
     * а также document_relevance_checker.php для обогащения
     * cardDocuments при повторной проверке актуальности.
     * Ключ результата — gisp_url (как в карточке ГИСП).
     *
     * @param string $measureId ID меры.
     * @return array Массив [gisp_url => ['document_name' => ..., 'full_title' => ..., 'file_path' => ..., 'extracted_date' => ...]].
     */
    public function findByMeasureId(string $measureId): array
    {
        $stmt = $this->db->prepare("
            SELECT gisp_url, document_name, full_title, file_path, extracted_date
            FROM documents
            WHERE measure_id = ?
        ");
        $stmt->execute([$measureId]);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $url = (string)($row['gisp_url'] ?? '');
            if ($url === '') {
                continue;
            }
            $result[$url] = [
                'document_name' => (string)($row['document_name'] ?? ''),
                'full_title' => (string)($row['full_title'] ?? ''),
                'file_path' => $row['file_path'] !== null ? (string)$row['file_path'] : null,
                'extracted_date' => $row['extracted_date'] !== null ? (string)$row['extracted_date'] : null,
            ];
        }

        return $result;
    }
}