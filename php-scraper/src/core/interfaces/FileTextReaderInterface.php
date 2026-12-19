<?php

namespace GispScraper\core\interfaces;

/**
 * @file
 * Контракт чтения текста из файлов.
 */
interface FileTextReaderInterface
{
    /**
     * Извлекает текст из файла.
     *
     * @param string $filepath Путь к файлу.
     * @return string Текст или пустая строка.
     */
    public function extract(string $filepath): string;

    /**
     * Проверяет наличие текстового слоя.
     *
     * @param string $filepath Путь к файлу.
     * @return bool
     */
    public function hasTextLayer(string $filepath): bool;
}
