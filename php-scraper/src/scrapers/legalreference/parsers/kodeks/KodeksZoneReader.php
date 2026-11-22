<?php

namespace GispScraper\scrapers\legalreference\parsers\kodeks;

use GispScraper\helpers\Logger;
use GispScraper\scrapers\legalreference\parsers\kodeks\loaders\KodeksPage;

/**
 * @file
 * Сборщик текста документа Кодекса (docs.cntd.ru).
 *
 * Работает через KodeksPage. Обходит контейнеры textContainer1 …
 * textContainerN строго по индексу. На каждом контейнере:
 *   - прокручивает страницу к контейнеру;
 *   - ждёт смены min-height с em на px (до wait_attempts * wait_pause_us);
 *   - если контейнер загрузился — читает innerText блока
 *     .document-text_block и сохраняет в общий массив;
 *   - если не загрузился за отведённое время — пишет в лог и
 *     переходит к следующему.
 *
 * Параметры ожидания передаются через конструктор из конфига
 * (config['relevance']['kodeks']): wait_attempts, wait_pause_us.
 *
 * После обхода сортирует массив по индексу и склеивает текст через
 * двойной перевод строки.
 *
 * Общий класс для всех сценариев Кодекса.
 */
final class KodeksZoneReader
{
    /**
     * CSS-селектор блока с текстом внутри контейнера.
     */
    private const TEXT_BLOCK_SELECTOR = '.document-text_block';

    /**
     * Selenium-обёртка над страницей Кодекса.
     * @var KodeksPage
     */
    private KodeksPage $page;

    /**
     * Максимальное количество попыток ожидания загрузки контейнера.
     * @var int
     */
    private int $waitAttempts;

    /**
     * Пауза между попытками ожидания (микросекунды).
     * @var int
     */
    private int $waitPauseUs;

    /**
     * Конструктор.
     *
     * @param KodeksPage $page         Selenium-обёртка страницы Кодекса.
     * @param int        $waitAttempts Максимальное количество попыток
     *                                 ожидания загрузки контейнера.
     * @param int        $waitPauseUs  Пауза между попытками (микросекунды).
     */
    public function __construct(
        KodeksPage $page,
        int $waitAttempts,
        int $waitPauseUs
    ) {
        $this->page = $page;
        $this->waitAttempts = $waitAttempts;
        $this->waitPauseUs = $waitPauseUs;
    }

    /**
     * Собирает полный текст документа из всех контейнеров.
     *
     * @return string Полный текст документа или пустая строка, если
     *                ни один контейнер не загрузился.
     */
    public function collect(): string
    {
        $total = $this->page->getContainerCount();
        if ($total === 0) {
            Logger::log(
                'KodeksZoneReader: на странице нет контейнеров текста'
            );
            return '';
        }

        $collected = [];

        for ($index = 1; $index <= $total; $index++) {
            $this->page->scrollToContainer($index);

            if (!$this->waitForContainer($index)) {
                Logger::log(
                    "KodeksZoneReader: контейнер {$index} не загрузился за отведённое время, пропуск"
                );
                continue;
            }

            $text = $this->readContainerText($index);
            if ($text !== '') {
                $collected[$index] = $text;
            }
        }

        if (empty($collected)) {
            return '';
        }

        ksort($collected);

        return implode("\n\n", $collected);
    }

    /**
     * Ждёт загрузки контейнера: min-height первого дочернего div
     * меняется с em на px.
     *
     * @param int $index Индекс контейнера (1 … N).
     * @return bool true, если контейнер загрузился за отведённое
     *              время.
     */
    private function waitForContainer(int $index): bool
    {
        for ($attempt = 0; $attempt < $this->waitAttempts; $attempt++) {
            if ($this->page->isContainerLoaded($index)) {
                return true;
            }
            usleep($this->waitPauseUs);
        }

        return false;
    }

    /**
     * Читает текст блока .document-text_block внутри контейнера.
     *
     * Используется innerText через JavaScript: он возвращает
     * видимый текст с сохранением переводов строк и без
     * HTML-сущностей. strip_tags по innerHTML для этой задачи
     * не подходит — не декодирует сущности и не разделяет блоки.
     *
     * @param int $index Индекс контейнера (1 … N).
     * @return string Текст контейнера или пустая строка.
     */
    private function readContainerText(int $index): string
    {
        $containerId = 'textContainer' . $index;

        $result = $this->page->getDriver()->executeScript(
            "var el = document.getElementById(arguments[0]);" .
                "if (!el) { return ''; }" .
                "var block = el.querySelector(arguments[1]);" .
                "if (!block) { return ''; }" .
                "return (block.innerText || block.textContent || '').trim();",
            [$containerId, self::TEXT_BLOCK_SELECTOR]
        );

        return (string)$result;
    }
}
