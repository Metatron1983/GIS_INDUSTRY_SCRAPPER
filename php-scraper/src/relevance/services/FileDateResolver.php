<?php

namespace GispScraper\relevance\services;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\helpers\Logger;

/**
 * @file
 * Извлечение значений документов и выбор файла с самым свежим
 * значением.
 *
 * Значение — дата редакции, номер редакции или номер документа,
 * определяется по единой цепочке DocumentValueResolver: сначала
 * текст файла, затем названия документа и имя файла.
 *
 * Принимает массив локальных путей к файлам (уже скачанных во
 * временную папку), для каждого извлекает значение по правилу
 * 3.12 (через DocumentValueResolver + FileTextReader), возвращает
 * файл с максимальным значением.
 *
 * Выбор файла: сначала предпочитается дата (тип важнее номера),
 * среди дат — максимальная; если дат нет — среди номеров редакций
 * максимальный как число; если и их нет — первый файл с номером
 * документа.
 *
 * Не скачивает файлы, не загружает страницы, не сравнивает с
 * эталоном. Единственная ответственность — «из списка файлов
 * выбрать тот, у которого самое свежее значение».
 *
 * Если из файла не удаётся извлечь текст (пустой текст, битый
 * файл, неподдерживаемый формат) или значение не найдено — файл
 * пропускается с записью в лог. Если после обработки всех файлов
 * ни одного значения не извлечено — возвращает null. Оркестратор
 * сценария сам решает, что делать с null (ошибка через
 * RelevanceResultBuilder::buildError() или иначе).
 *
 * Если у нескольких файлов одинаковое максимальное значение —
 * берётся первый встреченный (порядок обхода массива). Это
 * допустимо: значения совпадают, содержимое должно быть
 * эквивалентным.
 */

/**
 * Класс FileDateResolver — извлечение значений из файлов и выбор максимального.
 */
final class FileDateResolver
{
    /**
     * Читатель текста из файлов.
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Извлекатель дат из текста.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Определение значения документа по цепочке.
     * @var DocumentValueResolver
     */
    private DocumentValueResolver $valueResolver;

    /**
     * Конструктор.
     *
     * @param FileTextReader        $fileTextReader Читатель текста из файлов.
     * @param DateExtractor         $dateExtractor  Извлекатель дат из текста.
     * @param DocumentValueResolver $valueResolver  Определение значения документа.
     */
    public function __construct(
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor,
        DocumentValueResolver $valueResolver
    ) {
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
        $this->valueResolver = $valueResolver;
    }

    /**
     * Извлекает значения из всех файлов и возвращает файл с максимальным.
     *
     * @param string[] $filePaths Массив локальных путей к файлам.
     * @param array    $names     Названия документа: полное, короткое, имя файла.
     * @return array|null Массив ['file_path' => string, 'date' => string, 'text' => string] или
     *                    null, если ни из одного файла значение не извлечено.
     *                    Ключ 'date' хранит значение: дату, номер редакции или номер документа.
     */
    public function resolve(array $filePaths, array $names = []): ?array
    {
        $best = null;
        $bestType = null;

        foreach ($filePaths as $filePath) {
            if (!is_file($filePath)) {
                Logger::log(
                    "FileDateResolver: файл не существует, пропуск: {$filePath}"
                );
                continue;
            }

            $text = $this->fileTextReader->extract($filePath);
            $value = $this->valueResolver->resolve($text, $names);

            if ($value === null) {
                Logger::log(
                    "FileDateResolver: значение не извлечено, пропуск: {$filePath}"
                );
                continue;
            }

            $type = DocumentValueResolver::type($value);
            Logger::log(
                "FileDateResolver: {$filePath} → значение {$value} ({$type})"
            );

            if ($this->isBetter($value, $type, $best, $bestType)) {
                $best = [
                    'file_path' => $filePath,
                    'date' => $value,
                    'text' => $text,
                ];
                $bestType = $type;
            }
        }

        if ($best === null) {
            Logger::log(
                'FileDateResolver: ни из одного файла значение не извлечено'
            );
        }

        return $best;
    }

    /**
     * Проверяет, свежее ли новое значение уже выбранного.
     *
     * @param string      $value    Новое значение.
     * @param string      $type     Тип нового значения.
     * @param array|null  $best     Текущий лучший результат.
     * @param string|null $bestType Тип текущего лучшего значения.
     * @return bool
     */
    private function isBetter(string $value, string $type, ?array $best, ?string $bestType): bool
    {
        if ($best === null || $bestType === null) {
            return true;
        }

        $newRank = $this->typeRank($type);
        $oldRank = $this->typeRank($bestType);

        if ($newRank !== $oldRank) {
            return $newRank > $oldRank;
        }

        $oldValue = (string) $best['date'];

        if ($type === DocumentValueResolver::TYPE_EDITION) {
            return $this->compareEditions($value, $oldValue) > 0;
        }

        return strcmp($value, $oldValue) > 0;
    }

    /**
     * Приоритет типа значения: дата важнее номера редакции, номер
     * редакции важнее номера документа.
     *
     * @param string $type Тип значения.
     * @return int
     */
    private function typeRank(string $type): int
    {
        return match ($type) {
            DocumentValueResolver::TYPE_DATE => 3,
            DocumentValueResolver::TYPE_EDITION => 2,
            default => 1,
        };
    }

    /**
     * Сравнивает номера редакций числово: 8.0 > 5.0, 10.1 > 8.9.
     *
     * @param string $a Первая версия.
     * @param string $b Вторая версия.
     * @return int -1, 0 или 1.
     */
    private function compareEditions(string $a, string $b): int
    {
        $partsA = explode('.', str_replace(',', '.', $a));
        $partsB = explode('.', str_replace(',', '.', $b));
        $length = max(count($partsA), count($partsB));

        for ($i = 0; $i < $length; $i++) {
            $numberA = (int) ($partsA[$i] ?? 0);
            $numberB = (int) ($partsB[$i] ?? 0);

            if ($numberA !== $numberB) {
                return $numberA <=> $numberB;
            }
        }

        return 0;
    }
}
