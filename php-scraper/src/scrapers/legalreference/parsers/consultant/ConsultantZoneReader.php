<?php

namespace GispScraper\scrapers\legalreference\parsers\consultant;

/**
 * @file
 * Сборщик текста документа КонсультантПлюс из зон внутри iframe.
 *
 * Работает в контексте iframe document_inner. Обходит зоны .zone
 * строго по индексу. На каждой итерации:
 *   - прокручивает контейнер к offsetTop зоны;
 *   - ждёт появления хотя бы одного абзаца с parnum в этой зоне
 *     (до таймаута wait_timeout);
 *   - после появления делает паузу scroll_pause_ms для догрузки
 *     остальных абзацев зоны;
 *   - собирает абзацы с parnum в общий словарь [номер => текст].
 *
 * Если зона не подгрузилась за таймаут — пишет в лог, пропускает.
 *
 * После обхода сортирует словарь по номеру и склеивает в полный
 * текст. Словарь защищает от потери данных: если зона выгрузится
 * после прохода, собранные абзацы уже в словаре.
 *
 * Драйвер берётся через DriverHolder. Вспомогательные Scroller и
 * DomReader создаются в конструкторе с тем же DriverHolder — они
 * тоже переведены на него и получают актуальный драйвер при каждой
 * операции. Это гарантирует, что после recreate() в Scraper они
 * работают с новым драйвером, а не со старым мёртвым.
 *
 * Общий класс для всех сценариев Консультанта.
 */

use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DomReader;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\Scroller;

/**
 * Класс ConsultantZoneReader — сбор текста из зон Консультанта.
 */
final class ConsultantZoneReader
{
    /**
     * CSS-селектор зон документа.
     */
    private const ZONE_SELECTOR = 'div.zone';

    /**
     * CSS-селектор контейнера, внутри которого происходит прокрутка
     * содержимого iframe.
     */
    private const SCROLLBAR_SELECTOR = '.scrollbar';

    /**
     * CSS-селектор абзацев с атрибутом parnum.
     */
    private const PARAGRAPH_SELECTOR = '[parnum]';

    /**
     * Пауза между проверками появления абзацев в зоне (микросекунды).
     * 200 000 мкс = 0.2 секунды.
     */
    private const WAIT_POLL_US = 200000;

    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() внутри вспомогательных классов при каждой операции.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Пауза после скролла к очередной зоне (миллисекунды).
     * Применяется после появления первого абзаца — чтобы догрузить
     * остальные.
     * @var int
     */
    private int $scrollPauseMs;

    /**
     * Таймаут ожидания появления абзацев в зоне (сек).
     * @var int
     */
    private int $waitTimeout;

    /**
     * Универсальная прокрутка контейнера.
     * @var Scroller
     */
    private Scroller $scroller;

    /**
     * Чтение DOM.
     * @var DomReader
     */
    private DomReader $domReader;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder  Держатель Selenium WebDriver.
     *                                    Драйвер должен быть переключён
     *                                    в iframe document_inner перед
     *                                    вызовом метода collect().
     * @param int          $scrollPauseMs Пауза после появления первого
     *                                    абзаца зоны (миллисекунды).
     * @param int          $waitTimeout   Таймаут ожидания появления
     *                                    абзацев в зоне (сек).
     */
    public function __construct(
        DriverHolder $driverHolder,
        int $scrollPauseMs,
        int $waitTimeout = 15
    ) {
        $this->driverHolder = $driverHolder;
        $this->scrollPauseMs = $scrollPauseMs;
        $this->waitTimeout = $waitTimeout;

        $this->scroller = new Scroller($driverHolder);
        $this->domReader = new DomReader($driverHolder);
    }

    /**
     * Собирает полный текст документа из всех зон.
     *
     * Предполагает, что драйвер уже переключён в iframe document_inner.
     * Если зоны не найдены — возвращает пустую строку.
     *
     * Перед обходом зон ждёт их появления (waitForZones). Это
     * защита от гонки: ConsultantPage::open() дождался самого iframe
     * и переключился в него, но JS внутри iframe может отрисовать
     * зоны позже. Без ожидания count() вернул бы 0, и метод тихо
     * вернул бы пустую строку.
     *
     * @return string Полный текст документа или пустая строка.
     */
    public function collect(): string
    {
        if (!$this->waitForZones()) {
            Logger::log(
                "ConsultantZoneReader: зоны (" . self::ZONE_SELECTOR . ") "
                    . "не появились за {$this->waitTimeout} сек"
            );
            return '';
        }

        $zonesCount = $this->domReader->count(self::ZONE_SELECTOR);
        if ($zonesCount === 0) {
            return '';
        }

        $paragraphs = $this->collectParagraphs($zonesCount);
        if (empty($paragraphs)) {
            return '';
        }

        uksort($paragraphs, static function ($a, $b) {
            return (int)$a <=> (int)$b;
        });

        return implode("\n\n", $paragraphs);
    }

    /**
     * Ждёт появления хотя бы одной зоны .zone в iframe.
     *
     * Проверяет count() каждые WAIT_POLL_US микросекунд до истечения
     * waitTimeout. Возвращает true, как только зоны появились.
     *
     * @return bool true, если зоны появились за отведённое время.
     */
    private function waitForZones(): bool
    {
        $deadline = microtime(true) + $this->waitTimeout;

        while (microtime(true) < $deadline) {
            if ($this->domReader->count(self::ZONE_SELECTOR) > 0) {
                return true;
            }
            usleep(self::WAIT_POLL_US);
        }

        return false;
    }

    /**
     * Обходит зоны по индексу и собирает абзацы в словарь.
     *
     * @param int $zonesCount Общее количество зон.
     * @return array Словарь [parnum => текст].
     */
    private function collectParagraphs(int $zonesCount): array
    {
        $paragraphs = [];
        $pauseMicroseconds = $this->scrollPauseMs * 1000;

        for ($index = 0; $index < $zonesCount; $index++) {
            $offsetTop = $this->getZoneOffsetTop($index);

            $this->scroller->scrollTo(self::SCROLLBAR_SELECTOR, $offsetTop);

            if (!$this->waitForZoneParagraphs($index)) {
                Logger::log(
                    "ConsultantZoneReader: зона {$index} не подгрузилась за {$this->waitTimeout} сек, пропуск"
                );
                continue;
            }

            usleep($pauseMicroseconds);

            $zoneParagraphs = $this->domReader->collectByAttribute(
                self::ZONE_SELECTOR
                    . ':nth-of-type(' . ($index + 1) . ') '
                    . self::PARAGRAPH_SELECTOR,
                'parnum'
            );

            foreach ($zoneParagraphs as $parnum => $text) {
                $paragraphs[$parnum] = $text;
            }
        }

        return $paragraphs;
    }

    /**
     * Ждёт появления хотя бы одного абзаца с parnum в зоне.
     *
     * @param int $zoneIndex Индекс зоны.
     * @return bool true, если абзацы появились за отведённое время.
     */
    private function waitForZoneParagraphs(int $zoneIndex): bool
    {
        $selector = self::ZONE_SELECTOR
            . ':nth-of-type(' . ($zoneIndex + 1) . ') '
            . self::PARAGRAPH_SELECTOR;

        $deadline = microtime(true) + $this->waitTimeout;

        while (microtime(true) < $deadline) {
            if ($this->domReader->count($selector) > 0) {
                return true;
            }
            usleep(self::WAIT_POLL_US);
        }

        return false;
    }

    /**
     * Возвращает offsetTop зоны по её индексу.
     *
     * @param int $zoneIndex Индекс зоны.
     * @return int Позиция верхней границы зоны в пикселях.
     *             Если зона не найдена — 0.
     */
    private function getZoneOffsetTop(int $zoneIndex): int
    {
        $result = $this->domReader->executeScript(
            'var zones = document.querySelectorAll(arguments[0]);'
                . 'if (!zones[arguments[1]]) { return 0; }'
                . 'return zones[arguments[1]].offsetTop;',
            [self::ZONE_SELECTOR, $zoneIndex]
        );

        return (int)$result;
    }
}