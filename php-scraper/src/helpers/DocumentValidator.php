<?php

namespace GispScraper\helpers;

/**
 * @file
 * Определение расширения файла: по Content-Type, а при
 * необходимости — по сигнатуре файла (magic bytes).
 *
 * Порядок:
 *   1. Content-Type — первичный сигнал. Если сервер вернул
 *      осмысленный MIME-тип (application/pdf, application/vnd...),
 *      используем его.
 *   2. Magic bytes — fallback, когда Content-Type не даёт ответа
 *      (application/octet-stream, пустой, неизвестный). Читаем
 *      первые байты скачанного файла и определяем формат по
 *      сигнатуре.
 *
 * Покрытие magic bytes:
 *   - PDF (%PDF-) — 100%, спецификация требует эту сигнатуру;
 *   - RTF ({\rtf) — 100%;
 *   - ZIP-семейство (PK\x03\x04) — определяется как 'zip'.
 *     Различение docx / xlsx / pptx / odt требует разбора структуры
 *     архива, это задача ЭТАП 3 (07_ТУДУ, задача 3.1);
 *   - OLE (D0 CF 11 E0) — старые DOC/XLS, определяется как 'doc'
 *     информационно, но не поддерживается FileTextReader.
 *
 * Не покрывается magic bytes:
 *   - HTML — нет обязательной сигнатуры. Content-Type обычно
 *     отдаётся корректно;
 *   - TXT — нет сигнатуры. Content-Type обычно отдаётся корректно.
 *
 * Утилита без состояния и зависимостей. Класс находится в helpers/,
 * а не в core/, потому что работает с абстракциями HTTP (Content-Type)
 * и сигнатурами файлов — это инфраструктура, не ядро.
 */

/**
 * Класс DocumentValidator — определение расширения по Content-Type и magic bytes.
 */
class DocumentValidator
{
    /**
     * Определяет расширение файла. Сначала Content-Type, при 'unknown' —
     * magic bytes.
     *
     * @param string $filePath    Путь к скачанному файлу.
     * @param string $contentType Content-Type из ответа сервера.
     * @return string Расширение ('pdf', 'docx', 'rtf', 'zip', 'doc' и т.д.)
     *                или 'unknown', если ни один способ не дал результата.
     */
    public function detectExtension(string $filePath, string $contentType): string
    {
        $fromContentType = $this->getExtensionFromContentType($contentType);
        if ($fromContentType !== 'unknown') {
            return $fromContentType;
        }

        return $this->detectExtensionByMagicBytes($filePath);
    }

    /**
     * Определяет расширение файла по его Content-Type.
     *
     * Сопоставляет MIME-тип со стандартным расширением. Используется
     * для того, чтобы правильно назвать скачанный файл, а также для
     * отсева мусора (html, unknown) после скачивания.
     *
     * Если MIME-тип не удаётся сопоставить ни с одним известным
     * расширением — возвращает строку 'unknown'. Это сигнал вызывающему
     * коду, что перед нами что-то незнакомое, и решение о дальнейшей
     * судьбе такого файла должно приниматься осознанно (например,
     * запись в лог для ручного разбора), а не автоматически.
     *
     * @param string $contentType MIME-тип из заголовка ответа.
     * @return string Расширение ('pdf', 'docx', 'html', 'zip' и т.д.)
     *                или 'unknown', если тип не распознан.
     */
    public function getExtensionFromContentType(string $contentType): string
    {
        // Документы
        if (strpos($contentType, 'msword') !== false) return 'doc';
        if (strpos($contentType, 'presentationml') !== false) return 'pptx';
        if (strpos($contentType, 'ms-powerpoint') !== false) return 'ppt';
        if (strpos($contentType, 'openxmlformats') !== false) return 'docx';
        if (strpos($contentType, 'rtf') !== false) return 'rtf';
        if (strpos($contentType, 'oasis') !== false) return 'odt';
        if (strpos($contentType, 'text/plain') !== false) return 'txt';
        if (strpos($contentType, 'text/html') !== false) return 'html';

        // Архивы
        if (strpos($contentType, 'application/zip') !== false) return 'zip';
        if (strpos($contentType, 'application/x-rar-compressed') !== false) return 'rar';
        if (strpos($contentType, 'application/x-7z-compressed') !== false) return '7z';
        if (strpos($contentType, 'application/x-tar') !== false) return 'tar';
        if (strpos($contentType, 'application/gzip') !== false) return 'gz';

        // PDF распознаём явно, а не по умолчанию
        if (strpos($contentType, 'application/pdf') !== false) return 'pdf';

        // Всё остальное — неизвестный формат
        return 'unknown';
    }

    /**
     * Определяет расширение по сигнатуре файла (первые байты).
     *
     * Читает первые 16 байт файла и сопоставляет с известными
     * сигнатурами форматов. Используется, когда Content-Type не
     * даёт ответа (application/octet-stream или unknown).
     *
     * Если файл не существует, недоступен для чтения или сигнатура
     * не распознана — возвращает 'unknown'. Ошибки не выбрасываются:
     * это служебная операция, вызывающий код работает с результатом.
     *
     * @param string $filePath Путь к скачанному файлу.
     * @return string Расширение ('pdf', 'rtf', 'zip', 'doc') или 'unknown'.
     */
    public function detectExtensionByMagicBytes(string $filePath): string
    {
        if (!is_file($filePath)) {
            Logger::log("DocumentValidator: файл не существует для magic bytes: {$filePath}");
            return 'unknown';
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            Logger::log("DocumentValidator: не удалось открыть файл для magic bytes: {$filePath}");
            return 'unknown';
        }

        $header = fread($handle, 16);
        fclose($handle);

        if ($header === false || $header === '') {
            return 'unknown';
        }

        // PDF — спецификация требует сигнатуру %PDF- в начале файла
        if (str_starts_with($header, '%PDF-')) {
            return 'pdf';
        }

        // RTF — начинается с {\rtf
        if (str_starts_with($header, '{\\rtf')) {
            return 'rtf';
        }

        // ZIP-семейство (docx, xlsx, pptx, odt, zip): PK\x03\x04.
        // Различение этих форматов — задача ЭТАП 3 (07_ТУДУ, 3.1).
        if (str_starts_with($header, "PK\x03\x04")) {
            return 'zip';
        }

        // OLE (doc, xls): D0 CF 11 E0. Не поддерживаем, но сигнатуру знаем.
        if (str_starts_with($header, "\xD0\xCF\x11\xE0")) {
            return 'doc';
        }

        return 'unknown';
    }
}