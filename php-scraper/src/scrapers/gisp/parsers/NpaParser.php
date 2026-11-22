<?php

namespace GispScraper\scrapers\gisp\parsers;

/**
 * @file
 * Парсит раздел "НПА и другие документы" на детальной странице меры поддержки.
 * Извлекает ссылки, короткие названия и полные названия документов.
 * Парсер предполагает, что драйвер уже находится на странице карточки меры.
 *
 * Драйвер берётся через DriverHolder при каждом вызове.
 *
 * Особенность GISP: структура div.feedback__acts рендерится раньше,
 * чем заполняется содержимое (span с title и текстом). Поэтому
 * presenceOfElementLocated для <a> недостаточно — нужно ждать, пока
 * в span появится текст или title. Без этого getText() и
 * getAttribute('title') возвращают пустые строки, и shortName
 * падает в basename(href) — служебный идентификатор.
 */

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverWait;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\Exception\TimeoutException;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;

class NpaParser
{
    private DriverHolder $driverHolder;
    private string $baseUrl;
    private int $waitTimeout;

    public function __construct(DriverHolder $driverHolder, string $baseUrl, int $waitTimeout)
    {
        $this->driverHolder = $driverHolder;
        $this->baseUrl = $baseUrl;
        $this->waitTimeout = $waitTimeout;
    }

    public function parse(): array
    {
        $result = [
            'npa_section_exists' => false,
            'npa_links' => [],
        ];

        $driver = $this->driverHolder->getDriver();
        $wait = new WebDriverWait($driver, $this->waitTimeout);

        // 1. Ожидаем появления блока НПА
        try {
            $wait->until(
                WebDriverExpectedCondition::presenceOfElementLocated(
                    WebDriverBy::cssSelector('div.feedback__acts')
                )
            );
        } catch (TimeoutException $e) {
            return $result;
        }

        $result['npa_section_exists'] = true;

        // 2. Ожидаем появления хотя бы одной ссылки внутри блока
        try {
            $wait->until(
                WebDriverExpectedCondition::presenceOfElementLocated(
                    WebDriverBy::cssSelector('div.feedback__acts a[href]')
                )
            );
        } catch (TimeoutException $e) {
            Logger::log("Блок НПА найден, но ссылки не появились за {$this->waitTimeout} сек.");
            return $result;
        }

        // 2.1. Ожидаем непустого содержимого в span (GISP заполняет
        // его асинхронно, после отрисовки структуры). Без этого
        // getText() и getAttribute('title') вернут пустые строки.
        try {
            $wait->until(function () use ($driver) {
                $spans = $driver->findElements(
                    WebDriverBy::cssSelector('div.feedback__acts a[href] span')
                );
                foreach ($spans as $span) {
                    $text = trim((string)$span->getText());
                    $title = trim((string)$span->getAttribute('title'));
                    if ($text !== '' || $title !== '') {
                        return true;
                    }
                }
                return false;
            });
        } catch (TimeoutException $e) {
            Logger::log(
                "NpaParser: содержимое span не появилось за {$this->waitTimeout} сек, "
                . "использую fallback"
            );
        }

        // 3. Собираем ссылки
        try {
            $npaSection = $driver->findElement(WebDriverBy::cssSelector('div.feedback__acts'));
            $links = $npaSection->findElements(WebDriverBy::cssSelector('a[href]'));

            foreach ($links as $link) {
                $href = $link->getAttribute('href');
                $shortName = '';
                $fullTitle = '';

                try {
                    $span = $link->findElement(WebDriverBy::cssSelector('span'));
                    $fullTitle = trim((string)$span->getAttribute('title'));
                    $shortName = trim((string)$span->getText());
                } catch (\Exception $e) {
                    $fullTitle = trim((string)$link->getAttribute('title'));
                    $shortName = trim((string)$link->getText());
                }

                // Приоритет: непустой shortName, иначе непустой fullTitle.
                if ($shortName === '' && $fullTitle !== '') {
                    $shortName = $fullTitle;
                }
                if ($fullTitle === '' && $shortName !== '') {
                    $fullTitle = $shortName;
                }
                // Оба пусты — fallback на basename (крайний случай,
                // только когда в карточке вообще нет текста в ссылке).
                if ($shortName === '') {
                    $shortName = basename($href);
                    $fullTitle = $shortName;
                }

                $shortName = mb_substr($shortName, 0, 100);

                if ($href && strpos($href, 'http') !== 0) {
                    $href = $this->baseUrl . $href;
                }

                if ($href) {
                    $result['npa_links'][] = [
                        'url' => $href,
                        'text' => $shortName ?: basename($href),
                        'full_title' => $fullTitle ?: $shortName,
                    ];
                }
            }
        } catch (\Exception $e) {
            Logger::log("Ошибка при сборе ссылок НПА: " . $e->getMessage());
        }

        return $result;
    }
}