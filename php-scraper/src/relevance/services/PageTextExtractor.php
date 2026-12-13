<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\HtmlNormalizer;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Извлечение текста из HTML-страницы.
 *
 * Нужен сценариям, где страница сама является контентом, а не
 * контейнером со ссылками на файлы. Сначала удаляются служебные
 * блоки, затем берётся основной контейнер страницы; если его нет —
 * текст body.
 *
 * Класс не знает про конкретные сайты и не ходит в сеть: HTML ему
 * передаёт вызывающий код.
 */
final class PageTextExtractor
{
    /**
     * Селекторы основного содержимого, от более точного к общему.
     * @var string[]
     */
    private const CONTENT_SELECTORS = [
        'main',
        'article',
        '[role="main"]',
        '.page-content',
        '#content',
        '.content',
    ];

    /**
     * Извлекает текст страницы.
     *
     * @param string $html HTML-код страницы.
     * @return string Нормализованный текст или пустая строка.
     */
    public function extract(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $crawler = new Crawler(HtmlNormalizer::prepareForDomParser($html));

        foreach (['script', 'style', 'noscript', 'template', 'svg', 'iframe'] as $tag) {
            $crawler->filter($tag)->each(static function (Crawler $node): void {
                $domNode = $node->getNode(0);
                if ($domNode !== null && $domNode->parentNode !== null) {
                    $domNode->parentNode->removeChild($domNode);
                }
            });
        }

        foreach (self::CONTENT_SELECTORS as $selector) {
            $nodes = $crawler->filter($selector);
            if ($nodes->count() === 0) {
                continue;
            }

            $text = $this->normalize($nodes->first()->text('', true));
            if ($text !== '') {
                return $text;
            }
        }

        $body = $crawler->filter('body');
        $text = $body->count() > 0
            ? $body->text('', true)
            : $crawler->text('', true);

        return $this->normalize($text);
    }

    /**
     * Убирает повторяющиеся пробелы и неразрывные пробелы.
     *
     * @param string $text Исходный текст.
     * @return string Нормализованный текст.
     */
    private function normalize(string $text): string
    {
        $text = str_replace(["\xC2\xA0", "\u{00A0}"], ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }
}
