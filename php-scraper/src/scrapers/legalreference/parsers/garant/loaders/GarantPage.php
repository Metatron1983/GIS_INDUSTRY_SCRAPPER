<?php

namespace GispScraper\scrapers\legalreference\parsers\garant\loaders;

/**
 * @file
 * Selenium-обёртка над страницей документа Гаранта.
 *
 * Отвечает за всё, что связано с браузером: загрузку первой страницы
 * документа, переход по ссылке «вперёд» (в оглавлении или в
 * навигационной таблице статьи), запоминание текущего HTML, проверку
 * полного доступа к тексту.
 *
 * В отличие от Консультанта у Гаранта нет iframe и нет динамической
 * подгрузки — весь текст лежит в HTML сразу, но документ разбит на
 * множество страниц (оглавление, главы, статьи), между которыми нужно
 * последовательно переходить. Поэтому класс хранит текущий HTML и
 * предоставляет метод next() для шага вперёд.
 *
 * Драйвер берётся через DriverHolder при каждой операции. Это
 * гарантирует, что после recreate() в Scraper GarantPage работает
 * с актуальным драйвером, а не со старым мёртвым.
 *
 * Общий класс для всех сценариев Гаранта: загрузка страницы,
 * навигация и проверка доступа одинаковы.
 */

use Facebook\WebDriver\WebDriverBy;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\scrapers\legalreference\helpers\UrlHelper;

/**
 * Класс GarantPage — Selenium-обёртка над страницей Гаранта.
 */
final class GarantPage
{
    /**
     * CSS-селектор блока с текстом страницы.
     */
    private const CONTENT_SELECTOR = '#doc_content';

    /**
     * CSS-селектор ссылки «вперёд» в навигационной таблице статьи.
     */
    private const NAV_NEXT_LINK_SELECTOR =
    'table.nav_bottom tr:first-child td:last-child a';

    /**
     * CSS-селектор первой ссылки в оглавлении.
     */
    private const FIRST_TOC_LINK_SELECTOR = 'ul#ul_num1 > li:first-child > a';

    /**
     * Подстрока, по которой распознаётся ограниченный доступ к тексту.
     */
    private const PAYWALL_MARKER = 'class="transient"';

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
     * Таймаут ожидания появления блока текста (сек).
     * @var int
     */
    private int $waitTimeout;

    /**
     * HTML текущей загруженной страницы.
     * @var string
     */
    private string $currentHtml = '';

    /**
     * Признак того, что текущая страница — первая (оглавление).
     * @var bool
     */
    private bool $isFirst = true;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder Держатель Selenium WebDriver.
     * @param PageLoader   $pageLoader   Загрузчик страниц.
     * @param int          $waitTimeout  Таймаут ожидания блока текста (сек).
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
     * Открывает первую страницу документа.
     *
     * Возвращает HTML первой страницы или null при ошибке загрузки.
     * После успешного вызова метод getCurrentHtml() возвращает этот
     * же HTML, а next() выполняет переход по первой ссылке оглавления.
     *
     * @param string $url URL страницы документа.
     * @return string|null HTML первой страницы или null при ошибке.
     */
    public function open(string $url): ?string
    {
        $html = $this->pageLoader->loadPage(
            $url,
            self::CONTENT_SELECTOR,
            $this->waitTimeout
        );

        if ($html === null) {
            // Первая страница тоже может получить ручную проверку
            // DDoS-Guard; в новой сессии проверка обычно проходит
            // автоматически.
            Logger::log("GarantPage: повтор открытия {$url} в новой Selenium-сессии");
            if ($this->driverHolder->recreate()) {
                $html = $this->pageLoader->loadPage(
                    $url,
                    self::CONTENT_SELECTOR,
                    $this->waitTimeout
                );
            }
        }

        if ($html === null) {
            Logger::log("GarantPage: не удалось открыть {$url}");
            return null;
        }

        $this->currentHtml = $html;
        $this->isFirst = true;

        return $this->currentHtml;
    }

    /**
     * Переходит на следующую страницу документа.
     *
     * На первой странице (оглавлении) переходит по первой ссылке
     * оглавления — это первая глава. На остальных страницах — по
     * ссылке «вперёд» в навигационной таблице. Если ссылки вперёд
     * нет — возвращает null, что означает конец документа.
     *
     * @return string|null HTML следующей страницы или null, если
     *                     документ закончился / произошла ошибка.
     */
    public function next(): ?string
    {
        $href = $this->findNextHref();
        if ($href === null) {
            return null;
        }

        // DDoS-Guard пропускает первую страницу в новой сессии, но
        // следующая навигация в той же сессии требует ручную проверку.
        // Поэтому следующую страницу открываем в новой Selenium-сессии.
        Logger::log("GarantPage: новая Selenium-сессия для перехода на {$href}");
        if (!$this->driverHolder->recreate()) {
            Logger::log("GarantPage: не удалось пересоздать сессию для {$href}");
            return null;
        }

        $html = $this->pageLoader->loadPage(
            $href,
            self::CONTENT_SELECTOR,
            $this->waitTimeout
        );

        if ($html === null) {
            Logger::log("GarantPage: не удалось перейти на {$href}");
            return null;
        }

        $this->currentHtml = $html;
        $this->isFirst = false;

        return $this->currentHtml;
    }

    /**
     * Возвращает HTML текущей страницы.
     *
     * @return string HTML текущей страницы или пустая строка, если
     *                страница ещё не загружена.
     */
    public function getCurrentHtml(): string
    {
        return $this->currentHtml;
    }

    /**
     * Проверяет, что документ открыт полностью.
     *
     * Если в HTML присутствует блок с классом transient — значит
     * Гарант отдал усечённую версию и предлагает получить доступ
     * через отдельную кнопку. В этом случае ссылку в JSON нужно
     * заменить, а документ отметить как непроверенный.
     *
     * @return bool true, если текст доступен полностью.
     */
    public function isFullAccess(): bool
    {
        return mb_stripos($this->currentHtml, self::PAYWALL_MARKER) === false;
    }

    /**
     * Закрывает страницу: сбрасывает накопленный HTML.
     *
     * У Гаранта нет iframe, поэтому переключение контекста не нужно.
     * Метод сохранён ради единообразия с ConsultantPage и вызывает
     * сброс внутреннего состояния.
     */
    public function close(): void
    {
        $this->currentHtml = '';
    }

    /**
     * Находит ссылку для перехода вперёд.
     *
     * На первой странице — первая ссылка оглавления. На остальных —
     * ссылка «вперёд» в навигационной таблице. Если ссылок нет —
     * возвращает null.
     *
     * @return string|null Абсолютный URL для перехода или null.
     */
    private function findNextHref(): ?string
    {
        if ($this->isFirst) {
            $href = $this->extractHref(self::FIRST_TOC_LINK_SELECTOR);
            if ($href !== null) {
                return $href;
            }
        }

        return $this->extractHref(self::NAV_NEXT_LINK_SELECTOR);
    }

    /**
     * Извлекает href первого элемента по селектору и приводит его
     * к абсолютному URL.
     *
     * Гарант в оглавлении и в nav_bottom отдаёт ссылки
     * относительными (/<doc_id>/<hash>/). driver->get() такие не
     * принимает. Склеиваем с текущим URL драйвера через UrlHelper.
     *
     * @param string $selector CSS-селектор.
     * @return string|null Абсолютный URL или null, если элемент не
     *                     найден или у него нет href.
     */
    private function extractHref(string $selector): ?string
    {
        $driver = $this->driverHolder->getDriver();

        try {
            $elements = $driver->findElements(
                WebDriverBy::cssSelector($selector)
            );
        } catch (\Throwable $e) {
            return null;
        }

        if (empty($elements)) {
            return null;
        }

        $href = (string)$elements[0]->getAttribute('href');
        if ($href === '') {
            return null;
        }

        $currentUrl = (string)$driver->getCurrentURL();

        return UrlHelper::toAbsoluteUrl($href, $currentUrl);
    }
}