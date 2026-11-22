<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Управление прокруткой произвольного контейнера на странице через
 * Selenium WebDriver.
 *
 * Класс знает только о DOM и о JavaScript. Не знает ни о правовых
 * системах, ни о структуре конкретных сайтов, ни о зонах, ни о
 * номерах абзацев. Все операции — универсальные: прокрутить контейнер
 * к позиции, на N пикселей вниз, в начало, в конец, получить текущее
 * состояние скролла.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * Scroller работает с актуальным драйвером, а не со старым мёртвым.
 */

/**
 * Класс Scroller — универсальные операции прокрутки контейнера.
 *
 * Работает с элементом, найденным по CSS-селектору. Если селектор не
 * передан явно — по умолчанию используется document.scrollingElement,
 * то есть стандартный скролл страницы.
 */
class Scroller
{
    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждой операции.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Конструктор.
     *
     * @param DriverHolder $driverHolder Держатель Selenium WebDriver.
     */
    public function __construct(DriverHolder $driverHolder)
    {
        $this->driverHolder = $driverHolder;
    }

    /**
     * Прокручивает контейнер к указанной позиции по вертикали.
     *
     * @param string $selector CSS-селектор контейнера.
     * @param int    $position Позиция scrollTop в пикселях.
     * @return void
     */
    public function scrollTo(string $selector, int $position): void
    {
        $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (el) { el.scrollTop = arguments[1]; }",
            [$selector, $position]
        );
    }

    /**
     * Прокручивает контейнер на указанное количество пикселей вниз.
     * Не выходит за нижнюю границу: останавливается у scrollHeight.
     *
     * @param string $selector CSS-селектор контейнера.
     * @param int    $offset   Смещение вниз в пикселях.
     * @return void
     */
    public function scrollBy(string $selector, int $offset): void
    {
        $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (el) {" .
                "  var maxTop = el.scrollHeight - el.clientHeight;" .
                "  el.scrollTop = Math.min(el.scrollTop + arguments[1], maxTop);" .
                "}",
            [$selector, $offset]
        );
    }

    /**
     * Прокручивает контейнер в самое начало.
     *
     * @param string $selector CSS-селектор контейнера.
     * @return void
     */
    public function scrollToTop(string $selector): void
    {
        $this->scrollTo($selector, 0);
    }

    /**
     * Прокручивает контейнер в самый низ.
     *
     * @param string $selector CSS-селектор контейнера.
     * @return void
     */
    public function scrollToBottom(string $selector): void
    {
        $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (el) { el.scrollTop = el.scrollHeight; }",
            [$selector]
        );
    }

    /**
     * Возвращает текущее состояние прокрутки контейнера.
     *
     * @param string $selector CSS-селектор контейнера.
     * @return array Массив [scrollTop, scrollHeight, clientHeight].
     *               Если контейнер не найден — [0, 0, 0].
     */
    public function getScrollState(string $selector): array
    {
        $result = $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (!el) { return [0, 0, 0]; }" .
                "return [el.scrollTop, el.scrollHeight, el.clientHeight];",
            [$selector]
        );

        return [
            (int)$result[0],
            (int)$result[1],
            (int)$result[2],
        ];
    }
}