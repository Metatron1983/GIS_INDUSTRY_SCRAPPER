<?php

namespace GispScraper\relevance\dto;

/**
 * @file
 * DTO результата сравнения содержимого двух документов.
 *
 * Возвращается компонентом DocumentsContentComparator, когда даты
 * документов извлечь не удалось и сценарий сравнивает сам текст:
 * файл из ГИСП против файла с другого сайта.
 *
 * Содержит либо результат сравнения (similarity, matched, mode и
 * тексты обоих документов), либо только текст ошибки (errorComment
 * непустой, similarity = 0).
 *
 * Тексты передаются здесь, потому что они уже прочитаны из файлов:
 * для скана чтение означает OCR, а запускать его повторно ради
 * сохранения текста в measure_texts недопустимо по времени.
 *
 * Не содержит бизнес-логики: только данные.
 */

/**
 * Класс DocumentsContentComparisonResult — результат сравнения
 * содержимого двух документов.
 */
final class DocumentsContentComparisonResult
{
    /**
     * Режим сравнения: точное сравнение текста с текстового слоя.
     */
    public const MODE_EXACT = 'exact';

    /**
     * Режим сравнения: по порогу схожести, потому что хотя бы один
     * документ — скан, и его текст получен через OCR.
     */
    public const MODE_OCR = 'ocr';

    /**
     * Конструктор.
     *
     * @param bool        $matched       Совпадает ли содержимое документов.
     * @param float       $similarity    Схожесть текстов в процентах (0–100).
     * @param string      $mode          Режим сравнения (см. константы MODE_*).
     * @param string      $gispText      Текст документа из ГИСП.
     * @param string      $otherSiteText Текст документа с другого сайта.
     * @param string|null $errorComment  Причина ошибки, если сравнить не удалось; null при успехе.
     */
    public function __construct(
        public readonly bool $matched,
        public readonly float $similarity,
        public readonly string $mode,
        public readonly string $gispText,
        public readonly string $otherSiteText,
        public readonly ?string $errorComment,
    ) {}
}
