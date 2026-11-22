<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Чтение DOM-дерева через Selenium WebDriver.
 *
 * Класс знает только о DOM и JavaScript. Не знает ни о правовых
 * системах, ни о структуре конкретных сайтов. Все операции —
 * универсальные: получить innerHTML элемента, получить атрибуты
 * всех элементов по селектору, выполнить произвольный JavaScript
 * в контексте текущего документа.
 *
 * Драйвер берётся через DriverHolder при каждом вызове. Это
 * гарантирует, что после recreate() (пересоздания сессии в Scraper)
 * DomReader работает с актуальным драйвером, а не со старым мёртвым.
 */

/**
 * Класс DomReader — универсальные операции чтения DOM.
 *
 * Работает в контексте текущего документа или текущего iframe
 * (если до вызова было выполнено переключение в iframe).
 */
class DomReader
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
     * Возвращает outerHTML текущего документа (document.documentElement).
     * Если был выполнен switchTo()->frame(), вернёт HTML содержимого
     * соответствующего iframe.
     *
     * @return string HTML-код документа.
     */
    public function getDocumentHtml(): string
    {
        return (string)$this->driverHolder->getDriver()->executeScript(
            "return document.documentElement.outerHTML;"
        );
    }

    /**
     * Возвращает innerHTML указанного элемента.
     *
     * @param string $selector CSS-селектор элемента.
     * @return string innerHTML или пустая строка, если элемент не найден.
     */
    public function getInnerHtml(string $selector): string
    {
        $result = $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (!el) { return ''; }" .
                "return el.innerHTML;",
            [$selector]
        );

        return (string)$result;
    }

    /**
     * Возвращает значение атрибута указанного элемента.
     *
     * @param string $selector CSS-селектор элемента.
     * @param string $attribute Имя атрибута.
     * @return string|null Значение атрибута или null, если элемент или
     *                     атрибут не найдены.
     */
    public function getAttribute(string $selector, string $attribute): ?string
    {
        $result = $this->driverHolder->getDriver()->executeScript(
            "var el = document.querySelector(arguments[0]);" .
                "if (!el) { return null; }" .
                "return el.getAttribute(arguments[1]);",
            [$selector, $attribute]
        );

        return $result === null ? null : (string)$result;
    }

        /**
     * Возвращает массив пар [значение атрибута, текст элемента] для
     * всех элементов, найденных по селектору.
     *
     * Используется для сбора однотипных элементов (например, абзацев
     * с атрибутом parnum): на вход селектор и имя атрибута, на выход
     * массив пар.
     *
     * @param string $selector  CSS-селектор элементов.
     * @param string $attribute Имя атрибута, значение которого нужно забрать.
     * @return array Массив пар [attributeValue => text].
     */
    public function collectByAttribute(string $selector, string $attribute): array
    {
        $result = $this->driverHolder->getDriver()->executeScript(
            "var out = [];" .
                "var els = document.querySelectorAll(arguments[0]);" .
                "for (var k = 0; k < els.length; k++) {" .
                "  var el = els[k];" .
                "  var attr = el.getAttribute(arguments[1]);" .
                "  var txt = (el.innerText || el.textContent || '').trim();" .
                "  out.push([attr, txt]);" .
                "}" .
                "return out;",
            [$selector, $attribute]
        );

        $pairs = [];
        if (is_array($result)) {
            foreach ($result as $pair) {
                $attr = isset($pair[0]) ? (string)$pair[0] : '';
                $txt = isset($pair[1]) ? (string)$pair[1] : '';
                if ($attr !== '' && $txt !== '') {
                    $pairs[$attr] = $txt;
                }
            }
        }

        return $pairs;
    }

    /**
     * Возвращает количество элементов, найденных по селектору.
     *
     * @param string $selector CSS-селектор элементов.
     * @return int Количество элементов.
     */
    public function count(string $selector): int
    {
        return (int)$this->driverHolder->getDriver()->executeScript(
            "return document.querySelectorAll(arguments[0]).length;",
            [$selector]
        );
    }

    /**
     * Выполняет произвольный JavaScript в контексте текущего документа.
     *
     * @param string $script Сценарий на JavaScript.
     * @param array  $args   Аргументы, доступные в сценарии через arguments[].
     * @return mixed Результат выполнения сценария.
     */
    public function executeScript(string $script, array $args = [])
    {
        return $this->driverHolder->getDriver()->executeScript($script, $args);
    }
}