<?php

namespace GispScraper\scrapers\legalreference\dto;

/**
 * @file
 * DTO результата получения даты из правовой системы.
 *
 * Возвращается провайдером LegalSystemDateProvider после хождения
 * в правовую систему (Консультант, Гарант, Кодекс, pravo.gov.ru).
 * Содержит либо дату и сопутствующие данные, либо только текст
 * ошибки (поле errorComment непустое, остальные null).
 *
 * Не содержит бизнес-логики: только данные. Используется
 * оркестраторами offline_update-сценариев через композицию.
 */

/**
 * Класс LegalSystemDateResult — результат получения даты из правовой системы.
 */
final class LegalSystemDateResult
{
    /**
     * Конструктор.
     *
     * @param string|null $date         Дата редакции в формате Y-m-d или null, если не извлечена.
     * @param string|null $textContent  Текст эталонной редакции для LLM или null, если не извлечён.
     * @param string|null $sourceUrl    URL правовой системы, из которого получены данные, или null.
     * @param string|null $errorComment Причина ошибки, если дата не получена; null при успехе.
     * @param string|null $status       Статус документа по детектору правовой системы
     *                                  (см. константы DocumentRelevanceResult) или null.
     * @param string|null $comment      Комментарий детектора (например, «Документ утратил силу») или null.
     */
    public function __construct(
        public readonly ?string $date,
        public readonly ?string $textContent,
        public readonly ?string $sourceUrl,
        public readonly ?string $errorComment,
        public readonly ?string $status = null,
        public readonly ?string $comment = null,
    ) {}
}
