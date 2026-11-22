<?php

namespace GispScraper\scrapers\legalreference\parsers\consultant\loaders;

/**
 * @file
 * Selenium-обёртка над страницей документа КонсультантПлюс.
 *
 * Отвечает за всё, что связано с браузером: загрузку страницы, ожидание
 * появления iframe с текстом документа, чтение метаданных из внешнего
 * HTML (title и атрибуты блока div.fullText), переключение контекста
 * в iframe и обратно.
 *
 * После успешного open() драйвер переключён в iframe document_inner.
 * После close() — возвращён в основной документ. Вызывающий код обязан
 * вызвать close() после работы с зонами.
 *
 * Драйвер берётся через DriverHolder. Вспомогательные DomReader и
 * FrameSwitcher создаются в конструкторе с тем же DriverHolder — они
 * тоже переводятся на него и получают актуальный драйвер при каждой
 * операции. Это гарантирует, что после recreate() в Scraper они
 * работают с новым драйвером, а не со старым мёртвым.
 *
 * Общий класс для всех сценариев Консультанта: загрузка страницы,
 * структура iframe и метаданные одинаковы.
 */

use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DomReader;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\FrameSwitcher;
use GispScraper\helpers\selenium\PageLoader;

/**
 * Класс ConsultantPage — Selenium-обёртка над страницей Консультанта.
 */
final class ConsultantPage
{
    /**
     * CSS-селектор iframe с текстом документа.
     */
    private const IFRAME_SELECTOR = 'iframe[src*="document_inner"]';

    /**
     * CSS-селектор блока с признаками статуса редакции.
     */
    private const FULL_TEXT_SELECTOR = 'div.fullText';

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
     * Таймаут ожидания появления iframe (сек).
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
     * @param int          $waitTimeout  Таймаут ожидания iframe (сек).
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
     * Открывает страницу документа и переключается в iframe с текстом.
     *
     * Возвращает метаданные, прочитанные из внешнего HTML до
     * переключения: заголовок окна (для извлечения даты редакции) и
     * два атрибута блока div.fullText (для определения статуса
     * редакции). После успешного вызова драйвер находится внутри
     * iframe document_inner.
     *
     * Если загрузка страницы или переключение в iframe не удались —
     * возвращает null, драйвер остаётся в основном документе.
     *
     * @param string $url URL страницы документа.
     * @return array|null Массив с ключами:
     *                    'title'            — значение <title>;
     *                    'fullTextTitle'    — атрибут title блока fullText;
     *                    'fullTextDataTitle' — атрибут data-title блока fullText.
     *                    Или null при ошибке.
     */
    public function open(string $url): ?array
    {
        $this->pageLoader->loadPage($url, self::IFRAME_SELECTOR, $this->waitTimeout);

        // document.title читается из внешнего документа — он там.
        $title = (string)$this->domReader->executeScript('return document.title;');

        // Переключаемся в iframe с текстом документа.
        // Плашка статуса редакции (div.fullText) и сам текст лежат
        // внутри iframe, поэтому читаем атрибуты после переключения.
        if (!$this->frameSwitcher->switchToFrame(self::IFRAME_SELECTOR)) {
            Logger::log(
                "ConsultantPage: не удалось переключиться в iframe с текстом документа (url={$url})"
            );
            return null;
        }

        $fullTextTitle = $this->domReader->getAttribute(self::FULL_TEXT_SELECTOR, 'title');
        $fullTextDataTitle = $this->domReader->getAttribute(self::FULL_TEXT_SELECTOR, 'data-title');

        return [
            'title' => $title,
            'fullTextTitle' => $fullTextTitle,
            'fullTextDataTitle' => $fullTextDataTitle,
        ];
    }

    /**
     * Возвращает драйвер в основной документ.
     *
     * Вызывается после работы с зонами внутри iframe. Ошибку
     * переключения логирует, но не выбрасывает — вызывающий код уже
     * получил данные и должен вернуть результат.
     */
    public function close(): void
    {
        $this->frameSwitcher->switchToDefault();
    }
}