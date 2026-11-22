<?php

namespace GispScraper\relevance\services;

use GispScraper\scrapers\legalreference\helpers\UrlHelper;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Универсальный сборщик ссылок на файлы со страницы внешнего сайта.
 *
 * Принимает HTML и набор критериев, возвращает массив абсолютных
 * URL файлов, которые нужно скачать для дальнейшей проверки дат.
 *
 * Не знает ни о правовых системах, ни о ГИСП, ни о конкретных
 * сайтах. Работает по трём признакам одновременно:
 *
 *   1. Расширение файла в href (pdf, doc, docx, odt, rtf).
 *   2. Типовой паттерн API-скачивания в href (/file/pdf, /download/,
 *      /getfile и подобные). Нужен, когда сервер отдаёт файл по
 *      URL без явного расширения (например,
 *      /file/pdf?eoNumber=...). На таких ссылках расширения в href
 *      нет, но паттерн присутствует.
 *   3. Совпадение target_words или названия документа из ГИСП
 *      с текстом ссылки, атрибутом title или basename URL. Нужен,
 *      когда на странице несколько файлов, и надо отобрать
 *      целевой.
 *
 * Логика фильтрации по признаку 3 (строгая, без fallback):
 *   - если params.target_words — значащая строка (не false, не
 *     "FALSE", не пустая), фильтруем ТОЛЬКО по вхождению этой
 *     фразы. Названия из ГИСП не используются;
 *   - если params.target_words = false (булево) или "FALSE"
 *     (строка) — фильтруем по вхождению full_title ИЛИ
 *     document_name из карточки ГИСП;
 *   - если params.target_words = false и оба названия пусты —
 *     это нарушение сценария: искать не по чему, бросаем
 *     исключение (см. ниже).
 *
 * Ссылка включается в результат, если она соответствует хотя бы
 * одному из признаков 1 или 2 И прошла фильтр по признаку 3.
 * То есть расширение/паттерн — необходимое условие «это файл»,
 * фильтр по словам — уточнение «этот файл нам нужен».
 *
 * Сигналы об ошибках (наружу бросается RuntimeException, оркестратор
 * ловит и превращает в errorComment):
 *   - «target_words не задан и оба названия из ГИСП пусты» — до
 *     разбора HTML;
 *   - «по target_words ничего не найдено» — после фильтрации;
 *   - «по названиям ГИСП ничего не найдено» — после фильтрации
 *     (когда target_words = false).
 *
 * Если HTML пришёл в не-UTF8 кодировке с meta charset=windows-1251,
 * вызывающий код должен заранее прогнать его через HtmlNormalizer —
 * иначе DOMCrawler испортит кириллицу в текстах и title.
 */

/**
 * Класс FileLinkCollector — сбор ссылок на файлы со страницы.
 */
final class FileLinkCollector
{
    /**
     * Расширения файлов, которые считаем документами.
     * @var string[]
     */
    private const FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'rtf'];

    /**
     * Типовые паттерны URL для скачивания файлов без расширения.
     * @var string[]
     */
    private const DOWNLOAD_URL_PATTERNS = [
        '/file/pdf',
        '/file/doc',
        '/file/docx',
        '/file/odt',
        '/file/rtf',
        '/download/',
        '/getfile',
        '/get_file',
        '/attach/',
        '/attachment/',
    ];

    /**
     * Собирает абсолютные URL файлов со страницы.
     *
     * @param string       $html         HTML-код страницы.
     * @param string       $baseUrl      Базовый URL страницы (для преобразования относительных ссылок).
     * @param string|false $targetWords  Ключевая фраза для фильтрации или false.
     * @param string       $fullTitle    Полное название документа из карточки ГИСП.
     * @param string       $documentName Короткое название документа из карточки ГИСП.
     * @return string[] Массив абсолютных URL (уникальные, без дублей).
     * @throws RuntimeException Если сценарий нарушен или файлы не найдены.
     */
    public function collect(
        string $html,
        string $baseUrl,
        $targetWords,
        string $fullTitle,
        string $documentName
    ): array {
        // Проверка сценария — до разбора HTML.
        $useTargetWords = $this->isTargetWordsString($targetWords);

        if (!$useTargetWords && $fullTitle === '' && $documentName === '') {
            throw new RuntimeException(
                'Сценарий нарушен: params.target_words не задан (FALSE), '
                . 'а в карточке ГИСП отсутствуют full_title и document_name. '
                . 'Искать файлы не по чему.'
            );
        }

        $crawler = new Crawler($html);

        $links = [];
        $crawler->filter('a[href]')->each(function (Crawler $node) use (
            &$links,
            $baseUrl,
            $targetWords,
            $fullTitle,
            $documentName,
            $useTargetWords
        ): void {
            $href = (string) $node->attr('href');
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'javascript:')) {
                return;
            }

            $absolute = UrlHelper::toAbsoluteUrl($href, $baseUrl);

            // Признаки 1 и 2: это вообще файл?
            if (!$this->looksLikeFileUrl($absolute)) {
                return;
            }

            // Признак 3: этот файл нам нужен?
            if (!$this->matchesTarget($node, $absolute, $targetWords, $fullTitle, $documentName, $useTargetWords)) {
                return;
            }

            $links[$absolute] = true;
        });

        // Пустой результат — сигнал об ошибке с указанием, по чему искали.
        if ($links === []) {
            if ($useTargetWords) {
                throw new RuntimeException(
                    "По ключевой фразе '" . (string) $targetWords . "' "
                    . 'файлы на странице не найдены.'
                );
            }

            $parts = [];
            if ($fullTitle !== '') {
                $parts[] = "'{$fullTitle}'";
            }
            if ($documentName !== '') {
                $parts[] = "'{$documentName}'";
            }
            $needles = implode(' или ', $parts);

            throw new RuntimeException(
                "По названиям документов из ГИСП ({$needles}) "
                . 'файлы на странице не найдены.'
            );
        }

        return array_keys($links);
    }

    /**
     * Проверяет, что URL похож на файл: расширение или типовой
     * паттерн скачивания.
     *
     * @param string $url Абсолютный URL.
     * @return bool true, если URL похож на файл.
     */
    private function looksLikeFileUrl(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $pathLower = strtolower($path);

        // Расширение в пути
        foreach (self::FILE_EXTENSIONS as $ext) {
            if (str_ends_with($pathLower, '.' . $ext)) {
                return true;
            }
        }

        // Типовой паттерн API-скачивания
        $urlLower = strtolower($url);
        foreach (self::DOWNLOAD_URL_PATTERNS as $pattern) {
            if (str_contains($urlLower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверяет, что ссылка соответствует фильтру target_words
     * или названию документа из ГИСП.
     *
     * @param Crawler      $node           Узел <a>.
     * @param string       $url            Абсолютный URL.
     * @param string|false $targetWords    Ключевая фраза или false.
     * @param string       $fullTitle      Полное название из ГИСП.
     * @param string       $documentName   Короткое название из ГИСП.
     * @param bool         $useTargetWords Использовать target_words (true) или названия ГИСП (false).
     * @return bool true, если ссылка проходит фильтр.
     */
    private function matchesTarget(
        Crawler $node,
        string $url,
        $targetWords,
        string $fullTitle,
        string $documentName,
        bool $useTargetWords
    ): bool {
        // Собираем то, с чем можно сравнивать: текст, title, basename URL.
        $text = mb_strtolower($node->text('', false), 'UTF-8');
        $title = mb_strtolower((string) $node->attr('title'), 'UTF-8');
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $baseName = mb_strtolower(basename($path), 'UTF-8');

        // Что ищем — строго по target_words или по названиям ГИСП.
        $needles = [];
        if ($useTargetWords) {
            $needles[] = mb_strtolower((string) $targetWords, 'UTF-8');
        } else {
            if ($fullTitle !== '') {
                $needles[] = mb_strtolower($fullTitle, 'UTF-8');
            }
            if ($documentName !== '') {
                $needles[] = mb_strtolower($documentName, 'UTF-8');
            }
        }

        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }
            if (
                ($text !== '' && str_contains($text, $needle))
                || ($title !== '' && str_contains($title, $needle))
                || ($baseName !== '' && str_contains($baseName, $needle))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверяет, что target_words — значащая строка (не false,
     * не "FALSE", не пустая).
     *
     * @param mixed $targetWords Значение из params.
     * @return bool true, если это значащая строка для фильтра.
     */
    private function isTargetWordsString($targetWords): bool
    {
        if ($targetWords === false) {
            return false;
        }
        if (!is_string($targetWords)) {
            return false;
        }
        if ($targetWords === '' || $targetWords === 'FALSE') {
            return false;
        }
        return true;
    }
}