<?php

namespace GispScraper\core;

use GispScraper\core\interfaces\FileTextReaderInterface;

/**
 * @file
 * Содержит класс FileTextReader для извлечения текста из файлов
 * различных форматов.
 *
 * Поддерживаемые форматы:
 *   - TXT — прямое чтение;
 *   - DOCX — распаковка ZIP и извлечение word/document.xml;
 *   - PDF — двойная стратегия: сначала pdftotext (быстро, для
 *     текстовых PDF), при пустом результате — OCR через
 *     pdftoppm + tesseract (медленно, для сканов).
 *
 * Для PDF-сканов без текстового слоя (типично для официальных
 * публикаций на publication.pravo.gov.ru и подобных) pdftotext
 * возвращает не пустую строку, а form-feed (\x0C) — разделитель
 * страниц. Поэтому проверка «пустой или нет» делается после явного
 * удаления \f. При пустом результате включается OCR: PDF рендерится
 * постранично в PNG (400 DPI), каждая страница распознаётся
 * Tesseract с русским языком, результаты склеиваются.
 *
 * OCR-фолбэк автоматически используется во всех сценариях, которые
 * скачивают PDF-файлы (FRP_online_update, legal_act_offline_update_*,
 * FRP_offline_update_*, other_act_offline_update_*). Отдельно
 * подключать его к сценариям не нужно.
 *
 * Исправления в рамках рефакторинга:
 *   - Список поддерживаемых расширений вынесен в константу.
 *   - Логика определения типа файла упрощена.
 *   - Добавлен OCR-фолбэк для PDF-сканов.
 *   - Заменены ручные кавычки на escapeshellarg() — безопасность
 *     при кириллице, пробелах и спецсимволах в путях.
 */

/**
 * Класс FileTextReader извлекает текст из файлов разных форматов.
 */
class FileTextReader implements FileTextReaderInterface
{
    /**
     * Список поддерживаемых расширений.
     */
    private const SUPPORTED_EXTENSIONS = ['txt', 'docx', 'pdf'];

    /**
     * DPI для рендера PDF-страниц перед OCR.
     *
     * Эмпирически подобрано: при 300 DPI Tesseract путает близкие
     * цифры в датах (например, «2» и «8» в «11.02.2016» распознаётся
     * как «11.08.2016»). При 400 DPI эта ошибка исчезает на тестовом
     * скане (Распоряжение Правительства Челябинской области от
     * 11.02.2016 № 65-рп). Плата — примерно в 1.7 раза больше
     * времени на рендер и OCR. Для сканов с датами это оправдано.
     *
     * Решение принято после эксперимента: dpi=400/psm=3 даёт
     * правильную дату, dpi=300 (psm=3 и psm=6) — ошибочную.
     * См. 10_ТЕХДЕТАЛИ, раздел про FileTextReader::extractFromPdf().
     */
    private const OCR_DPI = 400;

    /**
     * Язык Tesseract. 'rus' — русский. При необходимости добавить
     * другие языки — перечислять через '+': 'rus+eng'.
     */
    private const OCR_LANG = 'rus';

    /**
     * Извлекает текст из файла в зависимости от расширения.
     *
     * @param string $filepath Полный путь к файлу
     * @return string Извлечённый текст (или пустая строка)
     */
    public function extract(string $filepath): string
    {
        $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

        if (!in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
            return file_get_contents($filepath) ?: '';
        }

        switch ($ext) {
            case 'txt':
                return $this->extractFromTxt($filepath);
            case 'docx':
                return $this->extractFromDocx($filepath);
            case 'pdf':
                return $this->extractFromPdf($filepath);
            default:
                return '';
        }
    }

    /**
     * Читает содержимое TXT-файла.
     *
     * @param string $filepath
     * @return string
     */
    private function extractFromTxt(string $filepath): string
    {
        return file_get_contents($filepath) ?: '';
    }

    /**
     * Извлекает текст из DOCX-файла через распаковку ZIP.
     *
     * @param string $filepath
     * @return string
     */
    private function extractFromDocx(string $filepath): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($filepath) === true) {
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml !== false) {
                $text = strip_tags($xml);
                $text = preg_replace('/\s+/', ' ', $text);
                return trim($text);
            }
        }
        return '';
    }

    /**
     * Проверяет, есть ли в файле текстовый слой.
     *
     * Нужна сценариям, которые сравнивают содержимое двух документов:
     * текст с текстового слоя сравнивается точно, а распознанный OCR —
     * по порогу схожести, потому что OCR вносит ошибки.
     *
     * Для PDF проверяется наличие текстового слоя через pdftotext
     * (OCR не запускается). Для остальных форматов (TXT, DOCX)
     * текстовый слой есть всегда — возвращается true.
     *
     * @param string $filepath Полный путь к файлу.
     * @return bool true — текстовый слой есть (или формат без сканов),
     *              false — PDF без текстового слоя, то есть скан.
     */
    public function hasTextLayer(string $filepath): bool
    {
        $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

        if ($ext !== 'pdf') {
            return true;
        }

        return $this->readPdfTextLayer($filepath) !== '';
    }

    /**
     * Читает текстовый слой PDF через pdftotext.
     *
     * На PDF-сканах pdftotext возвращает не пустую строку, а
     * последовательность form-feed-символов (\x0C, разделители
     * страниц), поэтому результат очищается от \f и обрезается.
     * OCR здесь не запускается — метод только читает готовый слой.
     *
     * @param string $filepath Путь к PDF-файлу.
     * @return string Текст слоя или пустая строка, если слоя нет.
     */
    private function readPdfTextLayer(string $filepath): string
    {
        $escaped = escapeshellarg($filepath);
        $output = shell_exec("pdftotext {$escaped} - 2>/dev/null");

        return trim(str_replace("\f", '', (string) $output));
    }

    /**
     * Извлекает текст из PDF-файла.
     *
     * Стратегия:
     *   1. pdftotext — быстро, извлекает текстовый слой, если он есть.
     *   2. Если результат пуст — это скан. Запускаем OCR
     *      (pdftoppm + tesseract).
     *
     * Важно: на PDF-сканах pdftotext возвращает не пустую строку, а
     * последовательность form-feed-символов (\x0C, разделители
     * страниц). trim() их не удаляет по умолчанию, поэтому
     * проверка "пустой или нет" делается после явного удаления
     * \f из результата.
     *
     * @param string $filepath
     * @return string
     */
    private function extractFromPdf(string $filepath): string
    {
        // Шаг 1. pdftotext
        $text = $this->readPdfTextLayer($filepath);

        if ($text !== '') {
            return $text;
        }

        // Шаг 2. Текстового слоя нет — скан. OCR.
        return $this->ocrFromPdf($filepath);
    }

    /**
     * Распознаёт текст в PDF-скане через pdftoppm + tesseract.
     *
     * Алгоритм:
     *   1. Рендерит каждую страницу PDF в PNG (OCR_DPI) во
     *      временную папку с уникальным префиксом.
     *   2. Для каждого PNG запускает tesseract с языком OCR_LANG,
     *      результат читает из stdout.
     *   3. Склеивает текст страниц через двойной перевод строки.
     *   4. Удаляет временные PNG.
     *
     * Если pdftoppm или tesseract недоступны, или файл битый —
     * возвращает пустую строку. Ошибки не выбрасываются наружу:
     * вызывающий код сам решает, что делать с пустым текстом
     * (обычно — пропуск файла с записью в лог на уровне
     * FileDateResolver).
     *
     * @param string $filepath Путь к PDF-файлу.
     * @return string Распознанный текст (или пустая строка).
     */
    private function ocrFromPdf(string $filepath): string
    {
        $escapedPdf = escapeshellarg($filepath);

        // Уникальный префикс для временных PNG, чтобы не конфликтовать
        // между параллельными вызовами и с другими процессами.
        $tempDir = sys_get_temp_dir();
        $prefix = $tempDir . '/ocr_' . md5($filepath . microtime(true));

        // Шаг 1. Рендер PDF в PNG. pdftoppm создаёт файлы вида
        // <prefix>-1.png, <prefix>-2.png, ...
        $escapedPrefix = escapeshellarg($prefix);
        $renderCmd = "pdftoppm -r " . self::OCR_DPI . " -png {$escapedPdf} {$escapedPrefix} 2>/dev/null";
        shell_exec($renderCmd);

        // Шаг 2. Собираем сгенерированные PNG.
        $pages = glob($prefix . '-*.png');
        if ($pages === false || $pages === []) {
            return '';
        }

        // Сортируем страницы по номеру, чтобы не зависеть от порядка
        // возврата glob (на некоторых FS порядок не гарантирован).
        usort($pages, function (string $a, string $b): int {
            return strnatcmp($a, $b);
        });

        // Шаг 3. OCR каждой страницы.
        $textParts = [];
        foreach ($pages as $pagePath) {
            $escapedPage = escapeshellarg($pagePath);
            $lang = self::OCR_LANG;
            $ocrCmd = "tesseract {$escapedPage} stdout -l {$lang} 2>/dev/null";
            $pageText = shell_exec($ocrCmd);
            if ($pageText !== null && trim($pageText) !== '') {
                $textParts[] = trim((string) $pageText);
            }
        }

        // Шаг 4. Чистим временные PNG.
        $this->cleanupFiles($pages);

        return implode("\n\n", $textParts);
    }

    /**
     * Удаляет временные файлы.
     *
     * @param string[] $files Массив путей к файлам.
     * @return void
     */
    private function cleanupFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
