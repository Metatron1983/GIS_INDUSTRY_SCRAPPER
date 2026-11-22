<?php

namespace GispScraper\scrapers\legalreference\parsers\pravo\loaders;

/**
 * @file
 * Selenium-обёртка над страницей документа Фонда правовых актов
 * (fond.pravo.gov.ru).
 *
 * Структура страницы:
 *   - строка редакции (вне iframe): span.dropdown-drop span.text
 *     формата «1. на DD.MM.YYYY, исходная/изменённая,
 *     актуальная/неактуальная». Читается до переключения в iframe.
 *   - текст документа (внутри iframe id^="iframe_id-"): div.WordSection1,
 *     абзацы <p class="MsoPlainText">. Один блок, без зон,
 *     без динамической подгрузки и без пагинации.
 *
 * После open() драйвер переключён в iframe. getDocumentText() читает
 * div.WordSection1. close() возвращает в основной документ.
 *
 * Ошибки:
 *   - open() возвращает null, если iframe не появился, строка
 *     редакции не найдена или переключение в iframe не удалось.
 *   - getDocumentText() возвращает null, если контейнер
 *     div.WordSection1 внутри iframe не найден. Пустая строка не
 *     возвращается: это маскировало бы проблему структуры и
 *     приводила бы к потере текста при статусе «актуален».
 *
 * Драйвер берётся через DriverHolder. Вспомогательные DomReader и
 * FrameSwitcher создаются в конструкторе с тем же DriverHolder.
 *
 * Общий класс для всех сценариев pravo.gov.ru.
 */

use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DomReader;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\FrameSwitcher;
use GispScraper\helpers\selenium\PageLoader;

/**
 * Класс PravoPage — Selenium-обёртка над страницей документа
 * pravo.gov.ru.
 */
final class PravoPage
{
    /**
     * CSS-селектор iframe с текстом документа.
     */
    private const IFRAME_SELECTOR = 'iframe[id^="iframe_id-"]';

    /**
     * CSS-селектор строки редакции (вне iframe).
     */
    private const REVISION_SPAN_SELECTOR = 'span.dropdown-drop span.text';

    /**
     * CSS-селектор контейнера с текстом документа (внутри iframe).
     */
    private const TEXT_CONTAINER_SELECTOR = 'div.WordSection1';

    /**
     * Держатель Selenium WebDriver.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Загрузчик страниц с ожиданием элементов.
     * @var PageLoader
     */
    private PageLoader $pageLoader;

    /**
     * Таймаут ожидания элементов (сек).
     * @var int
     */
    private int $waitTimeout;

    /**
     * Чтение DOM.
     * @var DomReader
     */
    private DomReader $domReader;

    /**
     * Переключение контекста в iframe и обратно.
     * @var FrameSwitcher
     */
    private FrameSwitcher $frameSwitcher;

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
        $this->domReader = new DomReader($driverHolder);
        $this->frameSwitcher = new FrameSwitcher($driverHolder);
    }

    /**
     * Открывает страницу и переключается в iframe с текстом.
     *
     * Читает строку редакции до переключения. После успешного вызова
     * драйвер находится внутри iframe, getDocumentText() читает
     * текст, close() возвращает в основной документ.
     *
     * @param string $url URL страницы документа.
     * @return string|null Строка редакции (trimmed) или null при
     *                     ошибке (iframe не появился, строка
     *                     редакции пуста, переключение в iframe
     *                     не удалось).
     */
    public function open(string $url): ?string
    {
        $html = $this->pageLoader->loadPage($url, self::IFRAME_SELECTOR, $this->waitTimeout);
        if ($html === null) {
            Logger::log("PravoPage: страница не загрузилась (url={$url})");
            return null;
        }

        $revisionText = (string)$this->domReader->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "return el ? el.textContent.trim() : '';",
            [self::REVISION_SPAN_SELECTOR]
        );

        if ($revisionText === '') {
            Logger::log("PravoPage: строка редакции не найдена (url={$url})");
            return null;
        }

        if (!$this->frameSwitcher->switchToFrame(self::IFRAME_SELECTOR)) {
            Logger::log("PravoPage: не удалось переключиться в iframe (url={$url})");
            return null;
        }

        return $revisionText;
    }

    /**
     * Читает текст документа из div.WordSection1 внутри iframe.
     *
     * Предполагает, что драйвер уже переключён в iframe методом open().
     *
     * @return string|null Текст документа (trimmed) или null, если
     *                     контейнер div.WordSection1 не найден.
     */
    public function getDocumentText(): ?string
    {
        $text = $this->domReader->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (!el) { return null; }" .
                "return (el.innerText || el.textContent || '').trim();",
            [self::TEXT_CONTAINER_SELECTOR]
        );

        if ($text === null) {
            Logger::log(
                "PravoPage: контейнер " . self::TEXT_CONTAINER_SELECTOR
                    . " не найден внутри iframe"
            );
            return null;
        }

        return (string)$text;
    }

    /**
     * Возвращает драйвер в основной документ.
     *
     * Вызывается после чтения текста. Ошибку переключения логирует,
     * не выбрасывает.
     */
    public function close(): void
    {
        $this->frameSwitcher->switchToDefault();
    }
}