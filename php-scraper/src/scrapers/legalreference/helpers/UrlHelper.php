<?php

namespace GispScraper\scrapers\legalreference\helpers;

/**
 * @file
 * Вспомогательный класс для работы с URL в модуле legalreference.
 *
 * Содержит методы, общие для нескольких парсеров правовых систем.
 * Вынесен, чтобы избежать дублирования одинаковой логики в парсерах
 * ссылок на файл в загрузчиках правовых систем.
 */

/**
 * Класс UrlHelper — утилиты для преобразования URL.
 *
 * Без состояния, без зависимостей. Метод toAbsoluteUrl() — чистая
 * функция: один вход, один выход, никаких побочных эффектов.
 */
final class UrlHelper
{
    /**
     * Преобразует относительную ссылку в абсолютную.
     *
     * Если переданная ссылка уже начинается с 'http', она возвращается
     * как есть. Иначе собирается абсолютный URL из схемы и хоста
     * базового URL и относительного пути.
     *
     * @param string $href    Относительная или абсолютная ссылка.
     * @param string $baseUrl Базовый URL страницы.
     * @return string Абсолютная ссылка.
     */
    public static function toAbsoluteUrl(string $href, string $baseUrl): string
    {
        if (strpos($href, 'http') === 0) {
            return $href;
        }

        $scheme = parse_url($baseUrl, PHP_URL_SCHEME) ?: 'https';
        $host = parse_url($baseUrl, PHP_URL_HOST);

        return $scheme . '://' . $host . '/' . ltrim($href, '/');
    }
}
