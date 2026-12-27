<?php

namespace GispScraper\relevance\repositories;

use GispScraper\helpers\Logger;
use PDO;
use PDOException;

/**
 * @file
 * Репозиторий для таблицы measure_texts.
 *
 * Принимает measure_id, document_url и text_content, сохраняет
 * строку в таблицу measure_texts. Отвечает только за запись в БД —
 * никакой бизнес-логики, никаких проверок, никаких решений.
 * Только SQL и маппинг полей.
 *
 * Использование:
 *   $repo = new MeasureTextRepository($pdo);
 *   $repo->save('9114476', 'https://bod.frprf.ru/...', 'Текст документа...');
 *
 * Дедупликация. При повторных прогонах (bin/app.php, затем
 * bin/document_relevance_checker.php) один и тот же документ может
 * сохраняться дважды. Уникальный ключ uniq_measure_document_url
 * (measure_id, document_url) и INSERT ... ON DUPLICATE KEY UPDATE
 * обновляют существующую строку вместо создания новой. Это
 * обеспечивает идемпотентность: сколько бы раз ни запускали
 * проверку, в таблице будет ровно одна запись на каждый уникальный
 * документ меры.
 */

/**
 * Класс MeasureTextRepository — запись текстов документов,
 * которые впоследствии пойдут в LLM-компаратор.
 */
final class MeasureTextRepository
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
     * Удаляет ранее сохранённый текст документа из LLM-корпуса.
     *
     * @param string $measureId   ID меры.
     * @param string $documentUrl URL документа.
     * @return void
     */
    public function delete(string $measureId, string $documentUrl): void
    {
        if (trim($documentUrl) === '') {
            return;
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM measure_texts WHERE measure_id = ? AND document_url = ?'
        );
        $stmt->execute([$measureId, $documentUrl]);
    }

    /**
     * Сохраняет текст документа в таблицу measure_texts.
     *
     * Если textContent пустой (пустая строка) — запись не выполняется,
     * в лог пишется предупреждение. Это защита от мусора в БД: нет
     * смысла хранить пустые строки, они бесполезны для LLM-компаратора.
     *
     * Если documentUrl пустой — запись не выполняется, в лог пишется
     * предупреждение. Причина: document_url входит в уникальный ключ
     * uniq_measure_document_url. С пустой строкой в MySQL ключ
     * сработает (пустая строка != NULL), но такая запись бесполезна:
     * по ней нельзя отличить один документ от другого. Пустой URL —
     * признак сбоя выше по стеку (sourceUrl ?? gispUrl дал пустоту),
     * такой текст не должен попадать в БД.
     *
     * Используется INSERT ... ON DUPLICATE KEY UPDATE по уникальному
     * ключу uniq_measure_document_url (measure_id, document_url):
     * повторная запись того же документа обновляет text_content и
     * extracted_at, а не создаёт дубль.
     *
     * @param string $measureId   ID меры в ГИСП.
     * @param string $documentUrl Ссылка на документ (обычно sourceUrl ?? gispUrl из DTO).
     * @param string $textContent Извлечённый текст документа.
     * @return void
     * @throws PDOException При ошибке вставки в БД.
     */
    public function save(string $measureId, string $documentUrl, string $textContent): void
    {
        // Пустой текст не сохраняем — незачем засорять БД
        if (trim($textContent) === '') {
            Logger::log(
                "MeasureTextRepository: пропуск сохранения пустого текста для "
                . "measure_id={$measureId}, document_url={$documentUrl}"
            );
            return;
        }

        // Пустой URL не сохраняем — он входит в уникальный ключ,
        // с пустым значением запись бесполезна и создаёт шум.
        if (trim($documentUrl) === '') {
            Logger::log(
                "MeasureTextRepository: пропуск сохранения с пустым document_url для "
                . "measure_id={$measureId}"
            );
            return;
        }

        $sql = "
            INSERT INTO measure_texts (
                measure_id,
                document_url,
                text_content,
                extracted_at
            ) VALUES (
                :measure_id,
                :document_url,
                :text_content,
                NOW()
            )
            ON DUPLICATE KEY UPDATE
                text_content = VALUES(text_content),
                extracted_at = VALUES(extracted_at)
        ";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':measure_id' => $measureId,
                ':document_url' => $documentUrl,
                ':text_content' => $textContent,
            ]);
        } catch (PDOException $e) {
            Logger::log(
                "MeasureTextRepository: ошибка сохранения для measure_id={$measureId}, "
                . "document_url={$documentUrl}: " . $e->getMessage()
            );
            throw $e;
        }
    }
}