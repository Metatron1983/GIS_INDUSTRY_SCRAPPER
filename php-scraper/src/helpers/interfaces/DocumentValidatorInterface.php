<?php

namespace GispScraper\helpers\interfaces;

/**
 * @file
 * Контракт определения типа файла.
 */
interface DocumentValidatorInterface
{
    /**
     * Определяет расширение файла: Content-Type, затем magic bytes.
     *
     * @param string $filePath    Путь к файлу.
     * @param string $contentType Content-Type из ответа.
     * @return string Расширение или 'unknown'.
     */
    public function detectExtension(string $filePath, string $contentType): string;

    /**
     * Определяет расширение по Content-Type.
     *
     * @param string $contentType Content-Type.
     * @return string Расширение или 'unknown'.
     */
    public function getExtensionFromContentType(string $contentType): string;

    /**
     * Определяет расширение по сигнатуре файла.
     *
     * @param string $filePath Путь к файлу.
     * @return string Расширение или 'unknown'.
     */
    public function detectExtensionByMagicBytes(string $filePath): string;
}
