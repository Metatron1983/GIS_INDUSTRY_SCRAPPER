<?php

namespace GispScraper\helpers;

/**
 * @file
 * Нормализация URL для сравнения документов карточки ГИСП
 * с документами из measure_scenarios.json.
 *
 * Причина: кириллические URL в карточке ГИСП приходят в разной
 * кодировке (раскодированная кириллица, percent-кодировка), хост
 * может отличаться регистром, слеш на конце может отсутствовать
 * или присутствовать. Прямое сравнение строк даёт ложные
 * срабатывания card_only_document и json_only_document.
 *
 * Класс без состояния, работает как утилита с двумя методами:
 *   - normalize() — нормализовать один URL;
 *   - buildMap() — построить карту [normalizedUrl => data]
 *                  с логированием коллизий.
 */

/**
 * Класс UrlNormalizer — нормализация URL и построение карт.
 */
final class UrlNormalizer
{
    /**
     * Нормализует URL для сравнения.
     *
     * Порядок: trim, urldecode, схема и хост в нижний регистр,
     * удаление слеша на конце пути (кроме корневого).
     *
     * При невалидном URL возвращает пустую строку — такой
     * документ не сопоставится ни с чем.
     *
     * @param string $url Исходный URL.
     * @return string Нормализованный URL или пустая строка.
     */
    public function normalize(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $url = urldecode($url);

        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['host'])) {
            return '';
        }

        $scheme = strtolower($parsed['scheme'] ?? '');
        $host = strtolower($parsed['host']);
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '';
        $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
        $fragment = isset($parsed['fragment']) ? '#' . $parsed['fragment'] : '';

        if ($path === '/') {
            $path = '';
        } elseif ($path !== '' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        return $scheme . '://' . $host . $port . $path . $query . $fragment;
    }

    /**
     * Строит карту документов с нормализованными URL в качестве
     * ключей.
     *
     * Если два документа дают одинаковый нормализованный ключ —
     * побеждает первый, второй игнорируется, в лог пишется
     * предупреждение.
     *
     * @param array $documents Исходный массив [url => data].
     * @return array Массив [normalizedUrl => data].
     */
    public function buildMap(array $documents): array
    {
        $map = [];
        foreach ($documents as $url => $data) {
            $key = $this->normalize((string)$url);
            if ($key === '') {
                continue;
            }
            if (isset($map[$key])) {
                Logger::log(
                    "UrlNormalizer: коллизия нормализованных URL, ключ '{$key}' уже занят, документ '{$url}' пропущен"
                );
                continue;
            }
            $map[$key] = $data;
        }
        return $map;
    }
}
