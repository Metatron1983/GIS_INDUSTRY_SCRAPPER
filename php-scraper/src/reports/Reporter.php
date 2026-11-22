<?php

namespace GispScraper\reports;

/**
 * @file
 * Генерирует сводный отчёт об ошибках и рекомендациях в форматах JSON и Excel.
 * 
 * Отчёт содержит четыре листа в Excel:
 * 1. Ошибки мер
 * 2. Расхождения (из сравнения с LLM)
 * 3. Ошибки документов
 * 4. Рекомендации (на основе ошибок и расхождений)
 * 
 * Также создаёт JSON-версию отчёта для машинной обработки.
 */

use GispScraper\helpers\Logger;

/**
 * Класс Reporter формирует сводный отчёт по проблемам.
 * Использует ExcelGenerator, JsonGenerator, RecommendationEngine.
 */
class Reporter extends BaseReporter
{
    /**
     * Генерирует отчёт в двух форматах: JSON и Excel.
     *
     * @return array{
     *     json: string,   // Полный путь к JSON-файлу
     *     excel: string   // Полный путь к Excel-файлу
     * }
     */
    public function generate(): array
    {
        // Создаём папку для отчётов, если её нет
        $reportsPath = $this->config['reports_path'];
        if (!is_dir($reportsPath)) {
            mkdir($reportsPath, 0777, true);
        }

        // Получаем данные из БД
        $measureErrors = $this->getMeasureErrors();
        $discrepancies = $this->getDiscrepancies();
        $documentErrors = $this->getDocumentErrors();

        // Структура отчёта
        $report = [
            'generated_at' => date('Y-m-d H:i:s'),
            'errors' => [
                'measure_errors' => $measureErrors,
                'discrepancies' => $discrepancies,
                'document_errors' => $documentErrors,
            ],
            'recommendations' => RecommendationEngine::generate($measureErrors, $discrepancies),
        ];

        // ----- JSON -----
        $jsonFile = $reportsPath . '/report_' . date('Ymd_His') . '.json';
        JsonGenerator::generate($jsonFile, $report);
        Logger::log("JSON-отчёт сохранён: {$jsonFile}");

        // ----- Excel -----
        $excelFile = $reportsPath . '/report_' . date('Ymd_His') . '.xlsx';
        $this->generateExcelReport($report, $excelFile);
        Logger::log("Excel-отчёт сохранён: {$excelFile}");

        return ['json' => $jsonFile, 'excel' => $excelFile];
    }

    /**
     * Генерирует Excel-отчёт с четырьмя листами.
     *
     * @param array  $report   Данные отчёта (структура из метода generate).
     * @param string $filepath Путь для сохранения Excel-файла.
     * @return void
     */
    private function generateExcelReport(array $report, string $filepath): void
    {
        // ----- Лист 1: Ошибки мер -----
        $headers1 = ['ID меры', 'Тип ошибки', 'Описание', 'Дата'];
        $rows1 = [];
        foreach ($report['errors']['measure_errors'] as $e) {
            $rows1[] = [$e['measure_id'], $e['error_type'], $e['error_text'], $e['created_at']];
        }
        ExcelGenerator::generate($filepath, 'Ошибки мер', $headers1, $rows1);

        // ----- Лист 2: Расхождения -----
        $headers2 = ['ID меры', 'Тип', 'Фрагмент', 'Описание', 'Сводка'];
        $rows2 = [];
        foreach ($report['errors']['discrepancies'] as $d) {
            $discs = json_decode($d['discrepancies_json'], true);
            if (is_array($discs)) {
                foreach ($discs as $disc) {
                    $rows2[] = [
                        $d['measure_id'],
                        $disc['type'],
                        $disc['fragment'],
                        $disc['description'],
                        $d['summary']
                    ];
                }
            }
        }
        ExcelGenerator::generate($filepath, 'Расхождения', $headers2, $rows2);

        // ----- Лист 3: Ошибки документов -----
        $headers3 = ['ID меры', 'Документ', 'Ошибка'];
        $rows3 = [];
        foreach ($report['errors']['document_errors'] as $e) {
            $rows3[] = [$e['measure_id'], $e['document_name'], $e['download_error']];
        }
        ExcelGenerator::generate($filepath, 'Ошибки документов', $headers3, $rows3);

        // ----- Лист 4: Рекомендации -----
        $headers4 = ['№', 'Рекомендация'];
        $rows4 = [];
        $idx = 1;
        foreach ($report['recommendations'] as $rec) {
            $rows4[] = [$idx++, $rec];
        }
        ExcelGenerator::generate($filepath, 'Рекомендации', $headers4, $rows4);
    }
}
