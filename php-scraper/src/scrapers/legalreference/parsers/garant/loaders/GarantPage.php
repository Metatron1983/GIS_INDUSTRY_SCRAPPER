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

use GispScraper\helpers\HtmlNormalizer;
use GispScraper\helpers\Logger;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\scrapers\legalreference\helpers\UrlHelper;
use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;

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
     * HTTP-клиент для последующих страниц после получения cookies.
     * @var Client
     */
    private Client $httpClient;

    /**
     * Cookies Selenium-сессии для HTTP-переходов.
     * @var string[]
     */
    private array $cookies = [];

    /**
     * User-Agent Selenium-сессии.
     * @var string
     */
    private string $userAgent = '';

    /**
     * URL текущей страницы.
     * @var string
     */
    private string $currentUrl = '';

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
     * @param Client       $httpClient   HTTP-клиент для последующих страниц.
     */
    public function __construct(
        DriverHolder $driverHolder,
        PageLoader $pageLoader,
        int $waitTimeout,
        Client $httpClient
    ) {
        $this->driverHolder = $driverHolder;
        $this->pageLoader = $pageLoader;
        $this->waitTimeout = $waitTimeout;
        $this->httpClient = $httpClient;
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
        $this->currentUrl = $url;
        $this->isFirst = true;
        $this->rememberSession();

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

        $html = $this->fetchViaHttp($href);
        if ($html === null) {
            $html = $this->fetchViaBrowser($href);
        }
        if ($html === null) {
            // Если HTTP и fetch в браузере не сработали, возвращаемся к Selenium.
            Logger::log("GarantPage: HTTP-переход не сработал для {$href}, новая Selenium-сессия");
            if (!$this->driverHolder->recreate()) {
                Logger::log("GarantPage: не удалось пересоздать сессию для {$href}");
                return null;
            }

            $html = $this->pageLoader->loadPage(
                $href,
                self::CONTENT_SELECTOR,
                $this->waitTimeout
            );
        }

        if ($html === null) {
            Logger::log("GarantPage: не удалось перейти на {$href}");
            return null;
        }

        $this->currentHtml = $html;
        $this->currentUrl = $href;
        $this->isFirst = false;
        $this->rememberSession();

        return $this->currentHtml;
    }

    /**
     * Запоминает cookies и User-Agent текущей Selenium-сессии.
     *
     * @return void
     */
    private function rememberSession(): void
    {
        $this->cookies = [];
        try {
            $driver = $this->driverHolder->getDriver();
            $this->userAgent = (string) $driver->executeScript('return navigator.userAgent');
            foreach ($driver->manage()->getCookies() as $cookie) {
                $this->cookies[] = $cookie->getName() . '=' . $cookie->getValue();
            }
        } catch (\Throwable $e) {
            Logger::log("GarantPage: не удалось забрать cookies Selenium: " . $e->getMessage());
        }
    }

    /**
     * Загружает следующую страницу fetch-запросом из браузера.
     *
     * Использует cookies и сетевой стек Chrome, обходя 403, которые
     * получает Guzzle после DDoS-Guard.
     *
     * @param string $url URL страницы.
     * @return string|null HTML в UTF-8 или null при ошибке.
     */
    private function fetchViaBrowser(string $url): ?string
    {
        try {
            $driver = $this->driverHolder->getDriver();
            $driver->manage()->timeouts()->setScriptTimeout(30);

            $script = <<<'JS'
                const done = arguments[arguments.length - 1];
                fetch(arguments[0], {
                    credentials: 'include',
                    headers: {
                        'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                        'Accept-Language': 'ru-RU,ru;q=0.9,en;q=0.8'
                    }
                }).then(async (response) => {
                    done({ status: response.status, body: await response.text() });
                }).catch((error) => {
                    done({ status: 0, error: String(error) });
                });
JS;
            $result = $driver->executeAsyncScript($script, [$url]);
            if (!is_array($result) || (int) ($result['status'] ?? 0) !== 200) {
                Logger::log(
                    "GarantPage: browser fetch не сработал для {$url}, статус "
                    . (is_array($result) ? (int) ($result['status'] ?? 0) : 0)
                );
                return null;
            }

            $html = (string) ($result['body'] ?? '');
            if ($html === ''
                || str_contains($html, 'DDOS-GUARD')
                || str_contains($html, 'Checking your browser')
                || str_contains($html, 'Проверка браузера')
                || !str_contains($html, 'id="doc_content"')
            ) {
                return null;
            }

            Logger::log("GarantPage: страница загружена через browser fetch: {$url}");
            return $html;
        } catch (\Throwable $e) {
            Logger::log("GarantPage: browser fetch ошибка для {$url}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Загружает следующую страницу через HTTP с cookies Selenium.
     *
     * @param string $url URL страницы.
     * @return string|null HTML в UTF-8 или null при ошибке.
     */
    private function fetchViaHttp(string $url): ?string
    {
        if ($this->cookies === []) {
            return null;
        }

        try {
            $response = $this->httpClient->get($url, [
                'http_errors' => false,
                'timeout' => 30,
                'headers' => [
                    'User-Agent' => $this->userAgent !== '' ? $this->userAgent : 'Mozilla/5.0',
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'ru-RU,ru;q=0.9,en;q=0.8',
                    'Referer' => $this->currentUrl,
                    'Cookie' => implode('; ', $this->cookies),
                ],
            ]);

            if ($response->getStatusCode() !== 200) {
                Logger::log(
                    "GarantPage: HTTP-статус {$response->getStatusCode()} для {$url}"
                );
                return null;
            }

            $html = (string) $response->getBody();
            $charsetSource = $response->getHeaderLine('Content-Type') . ' ' . $html;
            if (preg_match('/charset\s*=\s*["\']?(windows-1251|cp1251)/i', $charsetSource, $matches)) {
                $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1251');
            }

            if (str_contains($html, 'DDOS-GUARD')
                || str_contains($html, 'Checking your browser')
                || str_contains($html, 'Проверка браузера')
                || !str_contains($html, 'id="doc_content"')
            ) {
                return null;
            }

            return $html;
        } catch (\Throwable $e) {
            Logger::log(
                "GarantPage: HTTP-ошибка для {$url}: " . $e->getMessage()
            );
            return null;
        }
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
        if ($this->currentHtml === '') {
            return null;
        }

        try {
            $crawler = new Crawler(
                HtmlNormalizer::prepareForDomParser($this->currentHtml)
            );
            $nodes = $crawler->filter($selector);
            if ($nodes->count() === 0) {
                return null;
            }

            $href = (string) $nodes->first()->attr('href');
        } catch (\Throwable $e) {
            return null;
        }

        if ($href === '') {
            return null;
        }

        return UrlHelper::toAbsoluteUrl($href, $this->currentUrl);
    }
}