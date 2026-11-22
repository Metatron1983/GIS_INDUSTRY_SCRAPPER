<?php

namespace GispScraper\helpers;

/**
 * @file
 * Утилита для подготовки HTML к разбору через DOMDocument.
 *
 * DOMDocument::loadHTML() (который используется внутри Symfony
 * DomCrawler) при загрузке HTML учитывает meta-тег charset. Если в
 * HTML указано charset=windows-1251, а фактически строка пришла в
 * UTF-8, DOMDocument декодирует кириллицу как windows-1251 и
 * превращает её в мусор.
 *
 * Решение — перед подачей в DOMDocument превратить все не-ASCII
 * символы в числовые HTML-сущности. Тогда meta charset не влияет
 * на кириллицу. Обратно в UTF-8 символы собираются автоматически
 * при чтении текста через ->text() или ->textContent.
 *
 * Класс без состояния, работает как утилита.
 */

/**
 * Класс HtmlNormalizer — подготовка HTML к DOMDocument.
 */
final class HtmlNormalizer
{
    /**
     * Подготавливает HTML к разбору через DOMDocument.
     *
     * Кодирует все не-ASCII символы в числовые HTML-сущности.
     * Строка на выходе — валидный ASCII, в котором любая кириллица
     * представлена как &#NNNN;. DOMDocument корректно читает такие
     * сущности и возвращает исходные символы при ->text() и
     * ->textContent.
     *
     * @param string $html Исходный HTML в UTF-8.
     * @return string HTML с не-ASCII символами, закодированными в
     *                числовые сущности.
     */
    public static function prepareForDomParser(string $html): string
    {
        return mb_encode_numericentity(
            $html,
            [0x80, 0x10FFFF, 0, 0x1FFFFF],
            'UTF-8'
        );
    }
}
