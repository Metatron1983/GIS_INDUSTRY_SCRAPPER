<?php

namespace GispScraper\relevance\interfaces;

/**
 * @file
 * Контракт сборщика ссылок на файлы со страницы.
 */
interface FileLinkCollectorInterface
{
    /**
     * Собирает ссылки на файлы.
     *
     * @param string      $html         HTML страницы.
     * @param string      $baseUrl      Базовый URL.
     * @param mixed       $targetWords  Ключевая фраза, false или null.
     * @param string      $fullTitle    Полное название документа.
     * @param string      $documentName Короткое название документа.
     * @return string[] Абсолютные URL.
     */
    public function collect(
        string $html,
        string $baseUrl,
        mixed $targetWords,
        string $fullTitle,
        string $documentName
    ): array;
}
