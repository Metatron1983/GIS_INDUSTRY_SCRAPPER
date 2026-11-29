<?php

namespace GispScraper\relevance\repositories;

use GispScraper\helpers\Logger;
use PDO;
use PDOException;

/**
 * @file
 * Репозиторий для таблицы other_sites_documents.
 *
 * Хранит файлы, скачанные модулем проверки актуальности (relevance)
 * с сайтов первоисточников, а не из ГИСП. Отвечает только за запись
 * и чтение БД — никакой бизнес-логики, никаких решений о том, какой
 * файл скачивать. Только SQL и маппинг полей.
 *
 * Зачем отдельная таблица. documents — реестр документов из карточки
 * ГИСП: одна строка на документ карточки, её создаёт и обновляет
 * модуль gisp. Файл с другого сайта относится к тому же документу,
 * но имеет другой источник, другую дату и другой путь на диске.
 * Если писать его в documents, запись файла ГИСП будет затёрта,
 * и подмодель A (дата из файла ГИСП) прочитает чужую дату.
 *
 * Использование:
 *   $repo = new OtherSitesDocumentsRepository($pdo);
 *   $repo->save($measureId, $gispUrl, $sourceUrl, $filename, $filePath, $date);
 *   $row = $repo->find($measureId, $gispUrl);
 */

/**
 * Класс OtherSitesDocumentsRepository — запись и чтение сведений
 * о документах, скачанных с других сайтов.
 */
final class OtherSitesDocumentsRepository
{
    /**
     * Подключение к БД.
     * @var PDO
     */
    private PDO $pdo;

    /**
     * Конструктор.
     *
     * @param PDO $pdo Подключение к БД с настроенными атрибутами
     *                 (ERRMODE_EXCEPTION, FETCH_ASSOC).
     */
    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Сохраняет сведения о скачанном файле с другого сайта.
     *
     * Если запись с такой парой (measure_id, gisp_url) уже
     * существует — она обновляется (ON DUPLICATE KEY UPDATE):
     * повторный прогон обновляет ссылку, имя, путь и дату, а не
     * создаёт дубль.
     *
     * extracted_date передаётся как null, если дату извлечь не
     * удалось: это штатная ситуация, при которой сценарий
     * сравнивает содержимое документов вместо дат.
     *
     * @param string      $measureId     ID меры в ГИСП.
     * @param string      $gispUrl       URL документа из карточки ГИСП,
     *                                   к которому относится проверка.
     * @param string      $sourceUrl     URL файла на сайте первоисточника.
     * @param string|null $savedFilename Имя файла в папке меры (человекочитаемое).
     * @param string|null $filePath      Путь к сохранённому файлу на диске.
     * @param string|null $extractedDate Дата из файла в формате Y-m-d или null.
     * @return void
     * @throws PDOException При ошибке записи в БД.
     */
    public function save(
        string $measureId,
        string $gispUrl,
        string $sourceUrl,
        ?string $savedFilename,
        ?string $filePath,
        ?string $extractedDate
    ): void {
        $sql = "
            INSERT INTO other_sites_documents (
                measure_id,
                gisp_url,
                source_url,
                saved_filename,
                file_path,
                extracted_date,
                downloaded_at
            ) VALUES (
                :measure_id,
                :gisp_url,
                :source_url,
                :saved_filename,
                :file_path,
                :extracted_date,
                CURRENT_TIMESTAMP
            )
            ON DUPLICATE KEY UPDATE
                source_url = VALUES(source_url),
                saved_filename = VALUES(saved_filename),
                file_path = VALUES(file_path),
                extracted_date = VALUES(extracted_date),
                downloaded_at = CURRENT_TIMESTAMP
        ";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':measure_id' => $measureId,
                ':gisp_url' => $gispUrl,
                ':source_url' => $sourceUrl,
                ':saved_filename' => $savedFilename,
                ':file_path' => $filePath,
                ':extracted_date' => $extractedDate,
            ]);
        } catch (PDOException $e) {
            Logger::log(
                "OtherSitesDocumentsRepository: ошибка сохранения для measure_id={$measureId}, "
                    . "gisp_url='{$gispUrl}': " . $e->getMessage()
            );
            throw $e;
        }
    }

    /**
     * Возвращает сведения о ранее скачанном файле с другого сайта.
     *
     * Используется для проверки кеша: если файл уже скачан,
     * его не нужно скачивать повторно.
     *
     * @param string $measureId ID меры в ГИСП.
     * @param string $gispUrl   URL документа из карточки ГИСП.
     * @return array<string, mixed>|null Строка таблицы или null, если записи нет.
     */
    public function find(string $measureId, string $gispUrl): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM other_sites_documents WHERE measure_id = ? AND gisp_url = ? LIMIT 1'
        );
        $stmt->execute([$measureId, $gispUrl]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}
