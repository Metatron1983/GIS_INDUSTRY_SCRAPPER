<?php

namespace GispScraper\relevance\scenarios;

/**
 * @file
 * Контракт поставщика значения документа для сценариев.
 *
 * Реализуется поставщиками источника (файл ГИСП) и эталона
 * (правовая система, страница сайта). Сценарий не знает, откуда
 * взято значение, — только получает его.
 *
 * Результат — массив с ключами:
 *   value       — дата, номер редакции или номер документа (null при ошибке);
 *   error       — причина ошибки или null;
 *   file_path   — путь к скачанному файлу (если есть);
 *   text        — текст документа (если есть);
 *   source_url  — ссылка на источник эталона;
 *   status      — статус правовой системы (только для эталона-системы);
 *   comment     — комментарий источника статуса.
 */

/**
 * Интерфейс ValueProviderInterface — поставщик значения документа.
 */
interface ValueProviderInterface
{
    /**
     * Возвращает значение документа и сопутствующие данные.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array;
}
