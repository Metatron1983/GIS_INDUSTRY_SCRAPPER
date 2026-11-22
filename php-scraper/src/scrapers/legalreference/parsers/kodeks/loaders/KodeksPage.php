<?php

namespace GispScraper\scrapers\legalreference\parsers\kodeks\loaders;

/**
 * @file
 * Selenium-обёртка над страницей документа Кодекса (docs.cntd.ru).
 *
 * Отвечает за всё, что связано с браузером: загрузку страницы,
 * чтение статуса документа, количество контейнеров текста,
 * прокрутку к контейнеру, ожидание смены min-height с em на px,
 * чтение HTML контейнера.
 *
 * Структура страницы Кодекса:
 *   - div.document-top-status_tx — статус («Действующий» или иной);
 *   - div.document-content → div.document-text → цепочка
 *     div#textContainer1 … div#textContainerN;
 *   - в каждом контейнере — div.document-text_block с текстом;
 *   - активные контейнеры имеют min-height в px, неактивные — в em.
 *
 * Драйвер берётся через DriverHolder при каждой операции. Метод
 * getDriver() возвращает актуальный драйвер на момент вызова — это
 * важно для KodeksZoneReader, который не кэширует драйвер и работает
 * через KodeksPage: после recreate() в Scraper он получит новый
 * драйвер, а не старый мёртвый.
 *
 * Общий класс для всех сценариев Кодекса.
 */

use Facebook\WebDriver\Remote\RemoteWebDriver;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;

/**
 * Класс KodeksPage — Selenium-обёртка над страницей Кодекса.
 */
final class KodeksPage
{
    /**
     * CSS-селектор статуса документа.
     */
    private const STATUS_SELECTOR = 'div.document-top-status_tx';

    /**
     * Префикс id контейнеров текста.
     */
    private const CONTAINER_PREFIX = 'textContainer';

    /**
     * CSS-селектор блока с текстом внутри контейнера.
     */
    private const TEXT_BLOCK_SELECTOR = '.document-text_block';

    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждой операции.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Загрузчик страниц с ожиданием элементов.
     * @var PageLoader
     */
    private PageLoader $pageLoader;

    /**
     * Таймаут ожидания появления элементов (сек).
     * @var int
     */
    private int $waitTimeout;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder Держатель Selenium WebDriver.
     * @param PageLoader   $pageLoader   Загрузчик страниц.
     * @param int          $waitTimeout  Таймаут ожидания элементов (сек).
     */
    public function __construct(
        DriverHolder $driverHolder,
        PageLoader $pageLoader,
        int $waitTimeout
    ) {
        $this->driverHolder = $driverHolder;
        $this->pageLoader = $pageLoader;
        $this->waitTimeout = $waitTimeout;
    }

    /**
     * Открывает страницу документа и возвращает HTML.
     *
     * Ждёт появления div.document-content — контейнера с текстом.
     * Если загрузка не удалась — возвращает null.
     *
     * @param string $url URL страницы документа.
     * @return string|null HTML страницы или null при ошибке.
     */
    public function open(string $url): ?string
    {
        $html = $this->pageLoader->loadPage(
            $url,
            'div.document-content',
            $this->waitTimeout
        );

        if ($html === null || $html === '') {
            Logger::log(
                "KodeksPage: не удалось загрузить страницу документа (url={$url})"
            );
            return null;
        }

        return $html;
    }

    /**
     * Возвращает текст статуса документа.
     *
     * @return string Текст статуса или пустая строка, если не найден.
     */
    public function getStatusText(): string
    {
        $result = $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "return el ? el.textContent.trim() : '';",
            [self::STATUS_SELECTOR]
        );

        return (string)$result;
    }

    /**
     * Возвращает количество контейнеров текста на странице.
     *
     * @return int Количество контейнеров.
     */
    public function getContainerCount(): int
    {
        return (int)$this->driverHolder->getDriver()->executeScript(
            "return document.querySelectorAll('[id^=\"textContainer\"]').length;"
        );
    }

    /**
     * Прокручивает страницу к контейнеру по его индексу (1-based).
     *
     * @param int $index Индекс контейнера (1 … N).
     * @return void
     */
    public function scrollToContainer(int $index): void
    {
        $containerId = self::CONTAINER_PREFIX . $index;

        $this->driverHolder->getDriver()->executeScript(
            "var el = document.getElementById(arguments[0]);" .
                "if (el) { el.scrollIntoView({block: 'center'}); }",
            [$containerId]
        );
    }

    /**
     * Проверяет, загружен ли контейнер.
     *
     * Признак загруженности — min-height первого дочернего div
     * заканчивается на 'px'. Если на 'em' — контейнер ещё не
     * загружен.
     *
     * @param int $index Индекс контейнера (1 … N).
     * @return bool true, если контейнер загружен.
     */
    public function isContainerLoaded(int $index): bool
    {
        $containerId = self::CONTAINER_PREFIX . $index;

        $minHeight = (string)$this->driverHolder->getDriver()->executeScript(
            "var el = document.getElementById(arguments[0]);" .
                "if (!el) { return ''; }" .
                "var child = el.firstElementChild;" .
                "return child ? child.style.minHeight : '';",
            [$containerId]
        );

        return strpos($minHeight, 'px') !== false;
    }

    /**
     * Читает HTML блока с текстом внутри контейнера.
     *
     * @param int $index Индекс контейнера (1 … N).
     * @return string innerHTML блока .document-text_block или пустая строка.
     */
    public function readContainerHtml(int $index): string
    {
        $containerId = self::CONTAINER_PREFIX . $index;

        $result = $this->driverHolder->getDriver()->executeScript(
            "var el = document.getElementById(arguments[0]);" .
                "if (!el) { return ''; }" .
                "var block = el.querySelector(arguments[1]);" .
                "return block ? block.innerHTML : '';",
            [$containerId, self::TEXT_BLOCK_SELECTOR]
        );

        return (string)$result;
    }

    /**
     * Возвращает актуальный драйвер (для KodeksZoneReader).
     *
     * KodeksZoneReader не кэширует драйвер и вызывает этот метод
     * при каждом чтении контейнера. После recreate() в Scraper
     * метод вернёт новый драйвер, а не старый мёртвый.
     *
     * @return RemoteWebDriver
     */
    public function getDriver(): RemoteWebDriver
    {
        return $this->driverHolder->getDriver();
    }
}