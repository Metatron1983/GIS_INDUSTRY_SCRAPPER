<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Загрузка страниц через Selenium с ожиданием появления элементов.
 *
 * Класс знает только о Selenium WebDriver. Не знает ни о правовых
 * системах, ни о структуре конкретных сайтов. Отвечает за навигацию
 * по URL и ожидание появления указанного CSS-селектора. Эмуляция
 * человеческого поведения вынесена в отдельный класс HumanEmulator
 * и подключается опционально.
 *
 * Драйвер берётся через DriverHolder при каждой попытке загрузки.
 * Это гарантирует, что после recreate() (пересоздания сессии в
 * Scraper) PageLoader работает с актуальным драйвером.
 *
 * Если при загрузке поймана ошибка мёртвой сессии (invalid session,
 * session timed out, unable to find session), повторные попытки не
 * выполняются — сразу возвращается null. Пересоздание драйвера —
 * ответственность Scraper (единственного владельца DriverHolder).
 * Это сокращает время реакции: вместо трёх ретраев на мёртвом
 * драйвере (до 9 минут в зависимости от таймаута) Scraper получает
 * null и сразу делает recreate().
 */

use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use GispScraper\helpers\Logger;

/**
 * Класс PageLoader — загрузка страницы и ожидание элементов.
 *
 * Если при создании передан HumanEmulator, после успешной загрузки
 * страницы вызывается его метод emulate() для мимикрии под
 * реального пользователя.
 */
class PageLoader
{
    /**
     * Подстроки в сообщении WebDriverException, по которым
     * распознаётся мёртвая сессия. При совпадении повторные попытки
     * не выполняются — ошибка пробрасывается наверх через null,
     * Scraper делает recreate().
     */
    private const DEAD_SESSION_MARKERS = [
        'invalid session',
        'session timed out',
        'unable to find session',
    ];

    /**
     * Максимальное время ожидания автоматического прохождения challenge
     * (DDoS-Guard, Servicepipe).
     */
    private const CHALLENGE_WAIT_TIMEOUT = 30;

    /**
     * Держатель Selenium WebDriver. Актуальный драйвер берётся через
     * getDriver() при каждой попытке загрузки.
     * @var DriverHolder
     */
    private DriverHolder $driverHolder;

    /**
     * Таймаут ожидания элементов (сек).
     * @var int
     */
    private int $waitTimeout;

    /**
     * Количество повторных попыток при ошибке загрузки.
     * @var int
     */
    private int $retries;

    /**
     * Эмулятор человеческого поведения (опционально).
     * @var HumanEmulator|null
     */
    private ?HumanEmulator $humanEmulator;

    /**
     * Конструктор.
     *
     * @param DriverHolder       $driverHolder  Держатель Selenium WebDriver.
     * @param int                $waitTimeout   Таймаут ожидания элементов (сек).
     * @param int                $retries       Количество повторных попыток.
     * @param HumanEmulator|null $humanEmulator Эмулятор поведения (опционально).
     */
    public function __construct(
        DriverHolder $driverHolder,
        int $waitTimeout = 10,
        int $retries = 3,
        ?HumanEmulator $humanEmulator = null
    ) {
        $this->driverHolder = $driverHolder;
        $this->waitTimeout = $waitTimeout;
        $this->retries = $retries;
        $this->humanEmulator = $humanEmulator;
    }

    /**
     * Загружает страницу по URL и возвращает HTML.
     * Если указан $waitSelector, ждёт его появления до истечения $timeout.
     * При ошибке выполняет повторные попытки с экспоненциальной задержкой.
     *
     * Если поймана ошибка мёртвой сессии — повторные попытки не
     * выполняются, сразу возвращается null: пересоздание драйвера
     * делает Scraper.
     *
     * @param string      $url          Адрес страницы.
     * @param string|null $waitSelector CSS-селектор для ожидания (опционально).
     * @param int|null    $timeout      Таймаут для данного запроса
     *                                  (если null — используется waitTimeout из конструктора).
     * @return string|null HTML-код страницы или null при ошибке.
     */
    public function loadPage(string $url, ?string $waitSelector = null, ?int $timeout = null): ?string
    {
        $timeout = $timeout ?? $this->waitTimeout;

        for ($attempt = 1; $attempt <= $this->retries; $attempt++) {
            try {
                return $this->loadPageOnce($url, $waitSelector, $timeout);
            } catch (WebDriverException $e) {
                if ($this->isDeadSessionError($e)) {
                    Logger::log(
                        "PageLoader: мёртвая сессия при загрузке {$url}, "
                            . "ретраи пропущены: " . $e->getMessage()
                    );
                    return null;
                }

                if ($this->isDdosChallenge()) {
                    Logger::log(
                        "PageLoader: DDoS-Guard challenge при загрузке {$url}, "
                            . "пересоздание сессии вместо ретраев"
                    );
                    return null;
                }

                if ($this->isServicepipeChallenge()) {
                    Logger::log(
                        "PageLoader: Servicepipe challenge при загрузке {$url}, "
                            . "пересоздание сессии вместо ретраев"
                    );
                    return null;
                }

                Logger::log(
                    "PageLoader: ошибка загрузки {$url} (попытка {$attempt} из {$this->retries}): "
                        . $e->getMessage()
                );
                if ($attempt >= $this->retries) {
                    return null;
                }
                sleep(pow(2, $attempt)); // экспоненциальная задержка
            }
        }

        return null;
    }

    /**
     * Одна попытка загрузки страницы.
     * Выполняет переход, ожидание элементов, эмуляцию поведения.
     *
     * Драйвер берётся через DriverHolder один раз в начале попытки:
     * внутри попытки recreate() не происходит, поэтому держать
     * локальную ссылку безопасно и эффективнее, чем вызывать
     * getDriver() на каждую операцию.
     *
     * @param string      $url          Адрес страницы.
     * @param string|null $waitSelector CSS-селектор для ожидания.
     * @param int         $timeout      Таймаут ожидания селектора.
     * @return string HTML-код страницы.
     * @throws WebDriverException
     */
    private function loadPageOnce(string $url, ?string $waitSelector, int $timeout): string
    {
        $driver = $this->driverHolder->getDriver();

        // Переход по URL
        $driver->get($url);

        // Ожидание body с таймаутом из конфигурации
        $this->waitForElement($driver, WebDriverBy::tagName('body'), $this->waitTimeout);

        // DDoS-Guard может сам пропустить браузер после проверки;
        // ждём завершения challenge в этой же сессии, не пересоздавая её.
        if ($this->isDdosChallenge()) {
            Logger::log("PageLoader: ждём прохождения DDoS-Guard для {$url}");
            $this->waitForDdosChallengeToPass($driver);
        }

        if ($this->isServicepipeChallenge()) {
            Logger::log("PageLoader: ждём прохождения Servicepipe challenge для {$url}");
            $this->waitForServicepipeChallengeToPass($driver);
        }

        // Если задан селектор — ждём его
        if ($waitSelector) {
            $this->waitForElement($driver, WebDriverBy::cssSelector($waitSelector), $timeout);
        }

        // Эмуляция человеческого поведения, если эмулятор передан
        if ($this->humanEmulator !== null) {
            $this->humanEmulator->emulate();
        }

        return $driver->getPageSource();
    }

    /**
     * Ожидает появления элемента по локатору.
     *
     * Драйвер передаётся параметром, чтобы метод работал с тем
     * экземпляром, который актуален на момент вызова (после
     * recreate() в Scraper это уже новый драйвер).
     *
     * @param RemoteWebDriver $driver  Драйвер Selenium.
     * @param WebDriverBy     $locator Локатор элемента.
     * @param int             $timeout Таймаут ожидания в секундах.
     * @return void
     * @throws WebDriverException
     */
    private function waitForElement(RemoteWebDriver $driver, WebDriverBy $locator, int $timeout): void
    {
        $driver->wait($timeout)->until(
            WebDriverExpectedCondition::presenceOfElementLocated($locator)
        );
    }

    /**
     * Проверяет, является ли WebDriverException ошибкой мёртвой
     * сессии.
     *
     * Признак — совпадение подстроки из DEAD_SESSION_MARKERS в
     * тексте сообщения (без учёта регистра). Если да — PageLoader
     * не делает ретраев, возвращает null, Scraper выполняет
     * recreate().
     *
     * @param WebDriverException $e Исключение Selenium.
     * @return bool true — сессия мертва.
     */
    private function isDeadSessionError(WebDriverException $e): bool
    {
        $message = mb_strtolower($e->getMessage());
        foreach (self::DEAD_SESSION_MARKERS as $marker) {
            if (str_contains($message, $marker)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ждёт, пока DDoS-Guard challenge завершится в текущей сессии.
     *
     * @param RemoteWebDriver $driver  Драйвер.
     * @return void
     * @throws WebDriverException Если challenge не завершился за отведённое время.
     */
    private function waitForDdosChallengeToPass(RemoteWebDriver $driver): void
    {
        $deadline = microtime(true) + self::CHALLENGE_WAIT_TIMEOUT;
        while (microtime(true) < $deadline) {
            if (!$this->isDdosChallenge()) {
                Logger::log("PageLoader: DDoS-Guard пройден");
                return;
            }
            usleep(500000);
        }

        throw new WebDriverException(
            'DDoS-Guard challenge не завершился за ' . self::CHALLENGE_WAIT_TIMEOUT . ' сек.'
        );
    }

    /**
     * Проверяет, что текущая страница — challenge DDoS-Guard.
     *
     * @return bool
     */
    private function isDdosChallenge(): bool
    {
        $source = $this->readPageSource();
        if ($source === null) {
            return false;
        }

        return str_contains($source, 'Checking your browser before accessing')
            || str_contains($source, 'Проверка браузера перед переходом')
            || str_contains($source, '<title>DDOS-GUARD</title>');
    }

    /**
     * Проверяет, что текущая страница — challenge Servicepipe
     * (JS-challenge на gisp.gov.ru).
     *
     * @return bool
     */
    private function isServicepipeChallenge(): bool
    {
        $source = $this->readPageSource();
        if ($source === null) {
            return false;
        }

        return $this->isServicepipeSource($source);
    }

    /**
     * Содержит ли HTML признаки Servicepipe challenge.
     *
     * @param string $source HTML-код страницы.
     * @return bool
     */
    private function isServicepipeSource(string $source): bool
    {
        return str_contains($source, 'servicepipe.tech')
            || str_contains($source, 'js-challenge-loader')
            || str_contains($source, 'get_cookie_spsn');
    }

    /**
     * Ждёт, пока Servicepipe challenge завершится в текущей сессии.
     *
     * @param RemoteWebDriver $driver Драйвер.
     * @return void
     * @throws WebDriverException Если challenge не завершился за отведённое время.
     */
    private function waitForServicepipeChallengeToPass(RemoteWebDriver $driver): void
    {
        $deadline = microtime(true) + self::CHALLENGE_WAIT_TIMEOUT;
        while (microtime(true) < $deadline) {
            $source = $this->readPageSource();
            if ($source !== null && !$this->isServicepipeSource($source)) {
                Logger::log("PageLoader: Servicepipe challenge пройден");
                return;
            }
            usleep(500000);
        }

        throw new WebDriverException(
            'Servicepipe challenge не завершился за ' . self::CHALLENGE_WAIT_TIMEOUT . ' сек.'
        );
    }

    /**
     * Читает текущий HTML страницы, не бросая исключение при навигации.
     *
     * @return string|null HTML или null при ошибке чтения.
     */
    private function readPageSource(): ?string
    {
        try {
            return (string) $this->driverHolder->getDriver()->getPageSource();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
