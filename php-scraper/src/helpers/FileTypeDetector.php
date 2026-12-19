<?php

namespace GispScraper\helpers;

/**
 * @file
 * Определение расширения файла по сигнатуре (magic bytes).
 *
 * Отделено от DocumentValidator: MIME-соответствия и порядок
 * определения — там, здесь только чтение первых байт.
 */
final class FileTypeDetector
{
    /**
     * Определяет расширение по сигнатуре файла.
     *
     * @param string $filePath Путь к файлу.
     * @return string Расширение ('pdf', 'rtf', 'zip', 'doc') или 'unknown'.
     */
    public function detectByMagicBytes(string $filePath): string
    {
        if (!is_file($filePath)) {
            Logger::log("FileTypeDetector: файл не существует для magic bytes: {$filePath}");
            return 'unknown';
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            Logger::log("FileTypeDetector: не удалось открыть файл для magic bytes: {$filePath}");
            return 'unknown';
        }

        $header = fread($handle, 16);
        fclose($handle);

        if ($header === false || $header === '') {
            return 'unknown';
        }

        if (str_starts_with($header, '%PDF-')) {
            return 'pdf';
        }

        if (str_starts_with($header, '{\\rtf')) {
            return 'rtf';
        }

        if (str_starts_with($header, "PK\x03\x04")) {
            return 'zip';
        }

        if (str_starts_with($header, "\xD0\xCF\x11\xE0")) {
            return 'doc';
        }

        return 'unknown';
    }
}
