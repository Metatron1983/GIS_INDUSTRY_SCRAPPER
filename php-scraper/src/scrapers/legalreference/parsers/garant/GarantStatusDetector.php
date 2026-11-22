<?php

namespace GispScraper\scrapers\legalreference\parsers\garant;

use GispScraper\helpers\HtmlNormalizer;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Определитель статуса редакции документа Гаранта.
 *
 * Различает два состояния:
 *   1. Действующая редакция — статус «актуален».
 *   2. Утрата силы — статус «не актуален», комментарий содержит
 *      фрагмент текста с основанием.
 *
 * Признаки утраты силы у Гаранта лежат в блоке дополнительной
 * информации (div#doc_help). Формулировки разные: «признан
 * утратившим силу», «утратил силу», «документ не действует» и
 * другие. Поэтому проверяем по списку подстрок, а не по одной.
 *
 * Общий класс для всех сценариев Гаранта: признаки одинаковы.
 */
final class GarantStatusDetector
{
    /**
     * CSS-селектор блока дополнительной информации.
     */
    private const HELP_SELECTOR = 'div#doc_help';

    /**
     * Подстроки, указывающие на утрату силы документа.
     */
    private const LOST_FORCE_MARKERS = [
        'признан утратившим силу',
        'признан утратившей силу',
        'признано утратившим силу',
        'утратил силу',
        'утратила силу',
        'документ не действует',
        'отменён',
        'отменен',
        'не применяется',
    ];

    /**
     * Сколько символов от позиции маркера включать в комментарий.
     */
    private const COMMENT_LENGTH = 300;

    /**
     * Определяет статус редакции по HTML страницы документа.
     *
     * @param string $html HTML первой страницы документа Гаранта.
     * @return array Массив из двух элементов:
     *               [0] — статус (см. константы DocumentRelevanceResult),
     *               [1] — комментарий (string|null).
     */
    public function detect(string $html): array
    {
        $text = $this->extractHelpText($html);

        foreach (self::LOST_FORCE_MARKERS as $marker) {
            $pos = mb_stripos($text, $marker);
            if ($pos === false) {
                continue;
            }

            $reason = trim(mb_substr($text, $pos, self::COMMENT_LENGTH));

            return [
                DocumentRelevanceResult::STATUS_OUTDATED,
                $reason !== '' ? $reason : 'Документ утратил силу',
            ];
        }

        return [DocumentRelevanceResult::STATUS_ACTUAL, null];
    }

    /**
     * Собирает текст блока дополнительной информации.
     *
     * Если блока нет — берётся весь текст HTML. Это позволяет
     * поймать признак утраты силы в редких случаях, когда плашка
     * рендерится вне doc_help.
     *
     * HTML предварительно нормализуется через HtmlNormalizer:
     * DOMDocument внутри Crawler учитывает meta charset и без
     * нормализации ломает кириллицу.
     *
     * @param string $html HTML страницы.
     * @return string Текст для поиска маркеров.
     */
    private function extractHelpText(string $html): string
    {
        $preparedHtml = HtmlNormalizer::prepareForDomParser($html);
        $crawler = new Crawler($preparedHtml);
        $help = $crawler->filter(self::HELP_SELECTOR);

        if ($help->count() > 0) {
            return (string)$help->text('', false);
        }

        return (string)$crawler->text('', false);
    }
}
