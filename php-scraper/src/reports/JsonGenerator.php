<?php

namespace GispScraper\reports;

/**
 * @file
 * Статический класс для генерации JSON-файлов.
 * 
 * Сохраняет переданные данные в формате JSON с отступами для читаемости.
 * Используется в Reporter для сохранения структурированного отчёта.
 */

/**
 * Класс JsonGenerator сохраняет данные в формате JSON.
 */
class JsonGenerator
{
    /**
     * Сохраняет данные в JSON-файл.
     *
     * @param string $filepath Путь для сохранения файла (включая имя и расширение .json).
     * @param array  $data     Данные для сериализации в JSON.
     * @return void
     */
    public static function generate(string $filepath, array $data): void
    {
        file_put_contents(
            $filepath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }
}