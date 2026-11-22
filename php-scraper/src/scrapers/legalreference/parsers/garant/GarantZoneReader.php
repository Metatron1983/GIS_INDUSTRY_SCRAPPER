<?php

namespace GispScraper\scrapers\legalreference\parsers\garant;

use GispScraper\helpers\HtmlNormalizer;
use GispScraper\scrapers\legalreference\parsers\garant\loaders\GarantPage;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Сборщик текста документа Гаранта.
 *
 * Работает с обёрткой GarantPage: берёт HTML текущей страницы,
 * собирает текст блока #doc_content (без оглавления и служебных
 * кнопок), затем шагает вперёд через GarantPage::next() и повторяет
 * сбор до конца документа. Все куски склеиваются через двойной
 * перевод строки.
 *
 * В отличие от ConsultantZoneReader у Гаранта нет динамической
 * подгрузки текста и нет словаря parnum. Зато есть последовательная
 * навигация по страницам документа: оглавление, главы, статьи.
 *
 * Общий класс для всех сценариев Гаранта: структура страниц и
 * порядок обхода одинаковы.
 */
final class GarantZoneReader
{
    /**
     * Собирает полный текст документа.
     *
     * Начинает с HTML, который уже загружен в GarantPage (результат
     * open()). Затем в цикле вызывает next() до тех пор, пока есть
     * следующая страница. Каждая страница превращается в текстовый
     * кусок, куски склеиваются.
     *
     * @param GarantPage $page Загрузчик страниц Гаранта, уже
     *                         прошедший open().
     * @return string Полный текст документа.
     */
    public function collect(GarantPage $page): string
    {
        $chunks = [];

        $firstChunk = $this->extractFromHtml($page->getCurrentHtml());
        if ($firstChunk !== '') {
            $chunks[] = $firstChunk;
        }

        while (($html = $page->next()) !== null) {
            $chunk = $this->extractFromHtml($html);
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
        }

        return implode("\n\n", $chunks);
    }

    /**
     * Извлекает текст одной страницы документа.
     *
     * Берёт содержимое #doc_content, вырезает оглавление и служебные
     * управляющие блоки (nav_bottom, save-button, links_control,
     * script), возвращает оставшийся текст.
     *
     * HTML предварительно нормализуется через HtmlNormalizer:
     * DOMDocument учитывает meta charset и без нормализации ломает
     * кириллицу.
     *
     * @param string $html HTML страницы.
     * @return string Текст страницы или пустая строка.
     */
    private function extractFromHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $preparedHtml = HtmlNormalizer::prepareForDomParser($html);

        $dom = new \DOMDocument();
        @$dom->loadHTML($preparedHtml);
        $xpath = new \DOMXPath($dom);

        $removePatterns = [
            '//ul[starts-with(@id, "ul_num")]',
            '//div[contains(concat(" ", normalize-space(@class), " "), " save-button ")]',
            '//table[contains(concat(" ", normalize-space(@class), " "), " nav_bottom ")]',
            '//div[@id="links_control"]',
            '//script',
        ];

        foreach ($removePatterns as $pattern) {
            $nodes = $xpath->query($pattern);
            if ($nodes === false) {
                continue;
            }

            $snapshot = [];
            foreach ($nodes as $node) {
                $snapshot[] = $node;
            }

            foreach ($snapshot as $node) {
                if ($node->parentNode !== null) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        $content = $xpath->query('//div[@id="doc_content"]');
        if ($content === false || $content->length === 0) {
            return '';
        }

        $contentHtml = $dom->saveHTML($content->item(0));
        if ($contentHtml === false) {
            return '';
        }

        $crawler = new Crawler($contentHtml);
        $text = (string)$crawler->text('', false);

        return trim($text);
    }
}
