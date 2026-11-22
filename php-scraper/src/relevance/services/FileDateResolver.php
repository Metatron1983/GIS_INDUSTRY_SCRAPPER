<?php

namespace GispScraper\relevance\services;

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\Logger;

/**
 * @file
 * Извлечение дат из скачанных файлов и выбор файла с максимальной
 * датой.
 *
 * Принимает массив локальных путей к файлам (уже скачанных во
 * временную папку), для каждого извлекает дату по правилу 3.12
 * (через DateExtractor + FileTextReader), возвращает файл с
 * максимальной датой.
 *
 * Не скачивает файлы, не загружает страницы, не сравнивает с
 * эталоном. Единственная ответственность — «из списка файлов
 * выбрать тот, у которого самая поздняя дата».
 *
 * Если из файла не удаётся извлечь текст (пустой текст, битый
 * файл, неподдерживаемый формат) или в тексте нет дат — файл
 * пропускается с записью в лог. Если после обработки всех файлов
 * ни одной даты не извлечено — возвращает null. Оркестратор
 * сценария сам решает, что делать с null (ошибка через
 * RelevanceResultBuilder::buildError() или иначе).
 *
 * Если у нескольких файлов одинаковая максимальная дата — берётся
 * первый встреченный (порядок обхода массива). Это допустимо: даты
 * совпадают, содержимое должно быть эквивалентным.
 */

/**
 * Класс FileDateResolver — извлечение дат из файлов и выбор максимальной.
 */
final class FileDateResolver
{
    /**
     * Читатель текста из файлов.
     * @var FileTextReader
     */
    private FileTextReader $fileTextReader;

    /**
     * Извлекатель дат из текста.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param FileTextReader $fileTextReader Читатель текста из файлов.
     * @param DateExtractor  $dateExtractor  Извлекатель дат из текста.
     */
    public function __construct(
        FileTextReader $fileTextReader,
        DateExtractor $dateExtractor
    ) {
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Извлекает даты из всех файлов и возвращает файл с максимальной датой.
     *
     * @param string[] $filePaths Массив локальных путей к файлам.
     * @return array|null Массив ['file_path' => string, 'date' => string] или
     *                    null, если ни из одного файла не извлечена дата.
     */
    public function resolve(array $filePaths): ?array
    {
        $best = null;

        foreach ($filePaths as $filePath) {
            if (!is_file($filePath)) {
                Logger::log(
                    "FileDateResolver: файл не существует, пропуск: {$filePath}"
                );
                continue;
            }

            $text = $this->fileTextReader->extract($filePath);
            if ($text === '') {
                Logger::log(
                    "FileDateResolver: пустой текст, пропуск: {$filePath}"
                );
                continue;
            }

            $date = $this->dateExtractor->extractFromText($text);
            if ($date === null) {
                Logger::log(
                    "FileDateResolver: дата не извлечена, пропуск: {$filePath}"
                );
                continue;
            }

            Logger::log(
                "FileDateResolver: {$filePath} → дата {$date}"
            );

            if ($best === null || $date > $best['date']) {
                $best = [
                    'file_path' => $filePath,
                    'date' => $date,
                ];
            }
        }

        if ($best === null) {
            Logger::log(
                'FileDateResolver: ни из одного файла не извлечена дата'
            );
        }

        return $best;
    }
}
