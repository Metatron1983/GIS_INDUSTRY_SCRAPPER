<?php

namespace GispScraper\relevance\services;

use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\DocumentsContentComparisonResult;
use GispScraper\relevance\interfaces\DocumentsContentComparatorInterface;

/**
 * @file
 * Сравнение содержимого двух документов — вместо сравнения дат.
 *
 * Используется сценариями, где дату документа извлечь не удалось:
 * сравнить две даты невозможно, но можно сравнить сам текст. Типичный
 * случай — other_act_offline_update_GISP: файл в ГИСП без даты,
 * файл на сайте первоисточника тоже без даты.
 *
 * Логика:
 *   1. Прочитать текст обоих файлов через FileTextReader. Если файл
 *      скан, FileTextReader сам запустит OCR (см. 3.6.1).
 *   2. Определить режим сравнения по наличию текстового слоя:
 *      оба файла с текстовым слоем — точное сравнение нормализованного
 *      текста; хотя бы один файл без текстового слоя (скан) — сравнение
 *      по порогу схожести, потому что OCR вносит ошибки распознавания.
 *   3. Нормализовать текст: нижний регистр, ё → е, пунктуация и
 *      служебные символы заменены пробелами, пробелы схлопнуты.
 *      Это убирает различия оформления (переносы, кавычки, тире), но
 *      не различия формулировок.
 *   4. Посчитать схожесть. Мера — коэффициент Дайса по словам:
 *      учитываются совпавшие слова с учётом количества вхождений.
 *      Выбрана потому, что ошибки OCR портят отдельные слова, а не
 *      соседние пары: при пороге 90 % она не срабатывает на шуме,
 *      в отличие от мер на n-граммах. Порядок слов мерой не
 *      учитывается — для сравнения редакций одного документа этого
 *      достаточно; при необходимости мера уточняется.
 *
 * Не скачивает файлы, не извлекает даты, не собирает результат для
 * БД. Единственная ответственность — сказать, совпадает ли
 * содержимое двух файлов.
 */

/**
 * Класс DocumentsContentComparator — сравнение содержимого двух документов.
 */
final class DocumentsContentComparator implements DocumentsContentComparatorInterface
{
    /**
     * Порог схожести (в процентах) для режима с OCR.
     *
     * Хотя бы один документ — скан, текст получен распознаванием,
     * поэтому полного совпадения ждать нельзя. При схожести не ниже
     * порога содержимое считается совпадающим.
     */
    private const OCR_SIMILARITY_THRESHOLD = 90.0;

    /**
     * Форматы, из которых FileTextReader извлекает текст.
     *
     * Для остальных форматов (doc, rtf, odt, архив и прочее) текст не
     * извлекается — FileTextReader отдаёт сырые байты файла. Сравнивать
     * их бессмысленно, поэтому сравнение содержимого для таких файлов
     * не выполняется: сценарий получает ошибку, а не ложный статус.
     */
    private const SUPPORTED_EXTENSIONS = ['txt', 'docx', 'pdf'];

    /**
     * Читатель текста из файлов.
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Конструктор.
     *
     * @param FileTextReader $fileTextReader Читатель текста из файлов
     *                                       (включая OCR-фолбэк для сканов).
     */
    public function __construct(FileTextReaderInterface $fileTextReader)
    {
        $this->fileTextReader = $fileTextReader;
    }

    /**
     * Сравнивает содержимое двух документов.
     *
     * @param string $gispFilePath      Путь к файлу документа из ГИСП.
     * @param string $otherSiteFilePath Путь к файлу документа с другого сайта.
     * @return DocumentsContentComparisonResult Результат сравнения или ошибка.
     */
    public function compare(string $gispFilePath, string $otherSiteFilePath): DocumentsContentComparisonResult
    {
        if (!is_file($gispFilePath)) {
            return $this->error("Файл документа из ГИСП не найден: {$gispFilePath}");
        }

        if (!is_file($otherSiteFilePath)) {
            return $this->error("Файл документа с другого сайта не найден: {$otherSiteFilePath}");
        }

        $unsupportedFormat = $this->findUnsupportedFormat($gispFilePath, $otherSiteFilePath);
        if ($unsupportedFormat !== null) {
            return $this->error($unsupportedFormat);
        }

        $gispText = $this->fileTextReader->extract($gispFilePath);
        if ($gispText === '') {
            return $this->error("Не удалось извлечь текст из файла ГИСП: {$gispFilePath}");
        }

        $otherSiteText = $this->fileTextReader->extract($otherSiteFilePath);
        if ($otherSiteText === '') {
            return $this->error("Не удалось извлечь текст из файла с другого сайта: {$otherSiteFilePath}");
        }

        // Режим сравнения: наличие текстового слоя у обоих документов.
        $isOcrMode = !$this->fileTextReader->hasTextLayer($gispFilePath)
            || !$this->fileTextReader->hasTextLayer($otherSiteFilePath);
        $mode = $isOcrMode
            ? DocumentsContentComparisonResult::MODE_OCR
            : DocumentsContentComparisonResult::MODE_EXACT;

        $normalizedGisp = $this->normalize($gispText);
        $normalizedOther = $this->normalize($otherSiteText);

        if ($mode === DocumentsContentComparisonResult::MODE_EXACT) {
            $matched = $normalizedGisp === $normalizedOther;
            $similarity = $matched
                ? 100.0
                : $this->diceSimilarity($normalizedGisp, $normalizedOther);
        } else {
            $similarity = $this->diceSimilarity($normalizedGisp, $normalizedOther);
            $matched = $similarity >= self::OCR_SIMILARITY_THRESHOLD;
        }

        Logger::log(
            "DocumentsContentComparator: режим {$mode}, схожесть {$similarity}%, "
                . ($matched ? 'содержимое совпадает' : 'содержимое различается')
        );

        return new DocumentsContentComparisonResult(
            matched: $matched,
            similarity: $similarity,
            mode: $mode,
            gispText: $gispText,
            otherSiteText: $otherSiteText,
            errorComment: null,
        );
    }

    /**
     * Проверяет, поддерживаются ли форматы обоих файлов для сравнения.
     *
     * @param string $gispFilePath      Путь к файлу документа из ГИСП.
     * @param string $otherSiteFilePath Путь к файлу документа с другого сайта.
     * @return string|null Текст ошибки или null, если форматы поддерживаются.
     */
    private function findUnsupportedFormat(string $gispFilePath, string $otherSiteFilePath): ?string
    {
        foreach ([$gispFilePath, $otherSiteFilePath] as $filePath) {
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            if (!in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
                $format = $ext === '' ? 'без расширения' : $ext;
                return "Формат файла ({$format}) не поддерживается для сравнения содержимого: {$filePath}";
            }
        }

        return null;
    }

    /**
     * Нормализует текст для сравнения.
     *
     * Нижний регистр, ё → е, пунктуация и служебные символы заменены
     * пробелами, пробелы схлопнуты. Так снимаются различия
     * оформления: переносы строк, неразрывные пробелы, form-feed,
     * кавычки, тире, знаки препинания.
     *
     * @param string $text Исходный текст.
     * @return string Нормализованный текст.
     */
    private function normalize(string $text): string
    {
        // Служебные символы: переводы строк, form-feed, неразрывные
        // и нулевой ширины пробелы, мягкий перенос.
        $text = str_replace(
            ["\r\n", "\r", "\f", "\xC2\xA0", "\u{00A0}", "\u{200B}", "\u{00AD}"],
            ' ',
            $text
        );

        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace('ё', 'е', $text);

        // Пунктуация и любые символы, кроме букв и цифр, — в пробелы.
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Считает схожесть двух нормализованных текстов в процентах.
     *
     * Коэффициент Дайса по словам с учётом количества вхождений:
     * 2 * (число совпавших слов) / (слов в первом + слов во втором).
     * 100 % — тексты состоят из одинаковых слов в одинаковом количестве.
     *
     * @param string $firstText  Первый нормализованный текст.
     * @param string $secondText Второй нормализованный текст.
     * @return float Схожесть в процентах (0–100), округлённая до сотых.
     */
    private function diceSimilarity(string $firstText, string $secondText): float
    {
        $firstWords = $this->countWords($firstText);
        $secondWords = $this->countWords($secondText);

        $firstTotal = array_sum($firstWords);
        $secondTotal = array_sum($secondWords);
        if ($firstTotal === 0 || $secondTotal === 0) {
            return 0.0;
        }

        $intersection = 0;
        foreach ($firstWords as $word => $count) {
            if (isset($secondWords[$word])) {
                $intersection += min($count, $secondWords[$word]);
            }
        }

        return round(2 * $intersection / ($firstTotal + $secondTotal) * 100, 2);
    }

    /**
     * Считает вхождения слов в нормализованном тексте.
     *
     * @param string $text Нормализованный текст.
     * @return array<string, int> Карта [слово => количество вхождений].
     */
    private function countWords(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $counts = [];
        foreach ($words as $word) {
            $counts[$word] = ($counts[$word] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Собирает результат с ошибкой.
     *
     * @param string $errorComment Причина ошибки.
     * @return DocumentsContentComparisonResult
     */
    private function error(string $errorComment): DocumentsContentComparisonResult
    {
        Logger::log("DocumentsContentComparator: {$errorComment}");

        return new DocumentsContentComparisonResult(
            matched: false,
            similarity: 0.0,
            mode: '',
            gispText: '',
            otherSiteText: '',
            errorComment: $errorComment,
        );
    }
}
