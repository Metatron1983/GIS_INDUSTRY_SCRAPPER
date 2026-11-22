<?php

namespace GispScraper\reports;

/**
 * @file
 * Генерирует детальный Excel-отчёт по всем мерам поддержки.
 * 
 * Отчёт содержит:
 * - порядковый номер
 * - ID меры
 * - назначение
 * - требования
 * - необходимые документы
 * - порядок получения
 * - статус документов (скачаны, ошибки, презентации)
 * - наличие раздела НПА
 * - названия скачанных документов
 * 
 * Использует ExcelGenerator для формирования файла.
 */

use GispScraper\helpers\Logger;

/**
 * Класс DetailedReporter формирует детальный отчёт с полной информацией по каждой мере.
 */
class DetailedReporter extends BaseReporter
{
    /**
     * Генерирует детальный Excel-отчёт и сохраняет его в папке reports.
     *
     * @return string Полный путь к созданному файлу.
     */
    public function generate(): string
    {
        // Создаём папку для отчётов, если её нет
        $reportsPath = $this->config['reports_path'];
        if (!is_dir($reportsPath)) {
            mkdir($reportsPath, 0777, true);
        }

        // Получаем данные из БД
        $measures = $this->getMeasures();
        $docData = [];
        $documents = $this->getDocuments();
        foreach ($documents as $row) {
            $docData[$row['measure_id']][] = $row;
        }

        $errorData = [];
        $errors = $this->getMeasureErrors();
        foreach ($errors as $row) {
            $errorData[$row['measure_id']][] = $row;
        }

        // Заголовки колонок
        $headers = [
            '№ п/п',
            'ID меры (ГИСП)',
            'Назначение',
            'Требования',
            'Необходимые документы',
            'Порядок получения',
            'Статус документов',
            'Ссылка на НПА (раздел)',
            'Названия скачанных документов'
        ];

        // Формируем строки данных
        $rows = [];
        $measureNumber = 1;
        foreach ($measures as $measure) {
            $measureId = $measure['measure_id'];
            $docs = $docData[$measureId];
            $errors = $errorData[$measureId];

            // Статус документов (логика вынесена в отдельный метод)
            $status = $this->buildDocumentStatus($docs, $errors);

            // Названия скачанных документов (без ошибок)
            $downloadedNames = [];
            foreach ($docs as $doc) {
                if (empty($doc['download_error']) || $doc['download_error'] === 'presentation_ignored') {
                    $downloadedNames[] = $doc['document_name'];
                }
            }

            $rows[] = [
                $measureNumber++,
                $measureId,
                $measure['purpose'],
                $measure['requirements'],
                $measure['required_docs'],
                $measure['procedure_steps'],
                $status,
                ($measure['npa_section_exists'] ? 'Есть' : 'Нет'),
                implode('; ', array_unique($downloadedNames))
            ];
        }

        // Сохраняем Excel
        $filename = 'detailed_report_' . date('Ymd_His') . '.xlsx';
        $filepath = $reportsPath . '/' . $filename;
        ExcelGenerator::generate($filepath, 'Меры поддержки', $headers, $rows);

        Logger::log("Детальный Excel-отчёт сохранён: {$filepath}");
        return $filepath;
    }

    /**
     * Формирует статус документов для отображения в отчёте.
     *
     * @param array $docs   Список документов меры.
     * @param array $errors Список ошибок меры.
     * @return string Текстовое описание статуса.
     */
    private function buildDocumentStatus(array $docs, array $errors): string
    {
        // Если нет документов и нет ошибок – значит раздел НПА отсутствует
        if (empty($docs) && empty($errors)) {
            foreach ($errors as $e) {
                if ($e['error_type'] === 'no_npa_section') {
                    return 'НПА отсутствуют в карточке меры';
                }
            }
            return 'НПА отсутствуют (не найдено ссылок)';
        }

        $allDownloaded = true;
        $failed = [];
        $presentations = [];
        $duplicates = [];
        $docNames = [];

        foreach ($docs as $doc) {
            $docName = $doc['document_name'];
            $error = $doc['download_error'];

            // Презентации игнорируются, но отмечаются
            if ($error === 'presentation_ignored') {
                $presentations[] = $docName;
                continue;
            }

            // Проверяем дубликаты по имени
            if (isset($docNames[$docName])) {
                $duplicates[] = $docName;
            }
            $docNames[$docName] = true;

            // Если есть ошибка скачивания
            if ($error !== null && $error !== '') {
                $allDownloaded = false;
                if (strpos($error, '404') !== false) $failed[] = "{$docName} (404 Not Found)";
                elseif (strpos($error, '500') !== false) $failed[] = "{$docName} (500 Internal Server Error)";
                elseif (strpos($error, 'Не документ') !== false) $failed[] = "{$docName} (ссылка ведёт не на документ)";
                else $failed[] = "{$docName} (ошибка: {$error})";
            }
        }

        // Если есть ошибка отсутствия раздела НПА – она приоритетнее
        foreach ($errors as $e) {
            if ($e['error_type'] === 'no_npa_section') {
                return 'НПА отсутствуют в карточке меры';
            }
        }

        // Если всё скачано без ошибок
        if ($allDownloaded && empty($failed) && empty($presentations)) {
            return 'Все документы скачаны';
        }

        // Собираем части статуса
        $parts = [];
        if (!empty($failed)) $parts[] = 'Не удалось скачать: ' . implode('; ', $failed);
        if (!empty($presentations)) $parts[] = 'Презентации (игнорированы): ' . implode('; ', $presentations);
        if (!empty($duplicates)) $parts[] = 'Скачаны несколько НПА с одним названием: ' . implode('; ', array_unique($duplicates));
        return implode(' | ', $parts);
    }
}
