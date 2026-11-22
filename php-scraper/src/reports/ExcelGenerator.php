<?php

namespace GispScraper\reports;

/**
 * @file
 * Статический класс для генерации Excel-файлов (.xlsx).
 * 
 * Использует библиотеку PhpSpreadsheet для создания таблиц с заголовками
 * и данными. Поддерживает автоматическую и ручную настройку ширины колонок.
 * 
 * Используется в DetailedReporter и Reporter для формирования Excel-отчётов.
 */

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Класс ExcelGenerator создаёт Excel-файлы с заданными заголовками и данными.
 * 
 * Принимает:
 * - путь для сохранения
 * - название листа
 * - массив заголовков
 * - массив строк данных
 * - (опционально) ширину колонок
 */
class ExcelGenerator
{
    /**
     * Генерирует Excel-файл и сохраняет его по указанному пути.
     *
     * @param string $filepath     Путь для сохранения файла (включая имя и расширение .xlsx).
     * @param string $title        Название активного листа (отображается внизу).
     * @param array  $headers      Массив заголовков колонок (например, ['ID', 'Название']).
     * @param array  $rows         Массив строк данных (каждая строка – массив значений).
     * @param array  $columnWidths (опционально) Массив ширины колонок (например, [20, 30, 15]).
     * @return void
     */
    public static function generate(string $filepath, string $title, array $headers, array $rows, array $columnWidths = []): void
    {
        // Создаём новую книгу Excel
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($title);

        // ----- Заголовки -----
        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col . '1', $header);
            $col++;
        }
        // Жирный шрифт для заголовков
        $sheet->getStyle('A1:' . $col . '1')->getFont()->setBold(true);

        // ----- Данные -----
        $rowIndex = 2;
        foreach ($rows as $row) {
            $col = 'A';
            foreach ($row as $value) {
                $sheet->setCellValue($col . $rowIndex, $value);
                $col++;
            }
            $rowIndex++;
        }

        // ----- Ширина колонок -----
        if (!empty($columnWidths)) {
            // Ручная настройка (если переданы размеры)
            $colIndex = 0;
            foreach (range('A', $col) as $letter) {
                $width = $columnWidths[$colIndex] ?? null;
                if ($width) {
                    $sheet->getColumnDimension($letter)->setWidth($width);
                }
                $colIndex++;
            }
        } else {
            // Автоширина по содержимому
            foreach (range('A', $col) as $letter) {
                $sheet->getColumnDimension($letter)->setAutoSize(true);
            }
        }

        // ----- Сохранение -----
        $writer = new Xlsx($spreadsheet);
        $writer->save($filepath);
    }
}
