<?php

namespace GispScraper\compare;

/**
 * @file
 * Реализует логику сравнения текста карточки меры поддержки
 * с текстом прикреплённых документов с использованием YandexGPT.
 * В текущей версии работает в диагностическом режиме (без вызова LLM).
 */

use PDO;
use GispScraper\helpers\Logger;
use GispScraper\core\FileTextReader;

/**
 * Класс Comparator управляет процессом сопоставления данных из карточки меры
 * и извлечённого текста из документов. Формирует карточку, читает документы,
 * отправляет запрос в LLMComparator (временно отключён) и сохраняет результаты.
 * Также логирует карточку и текст документа для отладки.
 */
class Comparator
{
    private $config;
    private $db;
    private $llmComparator;

    public function __construct(array $config, PDO $db, LLMComparator $llmComparator)
    {
        $this->config = $config;
        $this->db = $db;
        $this->llmComparator = $llmComparator;
    }

    /**
     * Запускает процесс сравнения для всех мер, у которых есть документы.
     * Для каждой меры формирует текст карточки, извлекает текст документов,
     * отправляет в LLM-компаратор и сохраняет результаты в БД.
     *
     * @return void
     */
    public function run()
    {
        $measures = $this->db->query("SELECT measure_id, title, purpose, requirements, required_docs, procedure_steps FROM measures")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($measures as $m) {
            $cardText = implode("\n\n", array_filter([
                "Назначение: " . ($m['purpose'] ?? ''),
                "Требования: " . ($m['requirements'] ?? ''),
                "Необходимые документы: " . ($m['required_docs'] ?? ''),
                "Порядок получения: " . ($m['procedure_steps'] ?? ''),
            ]));

            $stmt = $this->db->prepare("SELECT file_path FROM documents WHERE measure_id = ? AND download_error IS NULL");
            $stmt->execute([$m['measure_id']]);
            $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $reader = new FileTextReader();
            $docText = '';
            foreach ($docs as $d) {
                $docText .= $reader->extract($d['file_path']);
            }

            if (empty($cardText) || empty($docText)) {
                Logger::log("Мера {$m['measure_id']}: недостаточно данных");
                continue;
            }

            // Logger::log("Мера {$m['measure_id']}: отправка в YandexGPT...");
            // $result = $this->llmComparator->compare($cardText, $docText, $m['title']);

            // $stmt = $this->db->prepare("INSERT INTO comparison_results (measure_id, has_discrepancies, discrepancies_json, summary) VALUES (?, ?, ?, ?)");
            // $stmt->execute([
            //     $m['measure_id'],
            //     !empty($result['discrepancies']) ? 1 : 0,
            //     json_encode($result['discrepancies'] ?? [], JSON_UNESCAPED_UNICODE),
            //     $result['summary'] ?? ''
            // ]);

            Logger::log("Мера {$m['measure_id']}: карточка ({$m['title']}) — " . mb_substr($cardText, 0, 200) . "...");
            Logger::log("Мера {$m['measure_id']}: документ — " . mb_substr($docText, 0, 200) . "...");

            sleep(2);
        }

        Logger::log("Сравнение завершено.");
    }
}
