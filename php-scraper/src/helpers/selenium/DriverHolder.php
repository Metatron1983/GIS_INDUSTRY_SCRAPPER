<?php

namespace GispScraper\helpers\selenium;

/**
 * @file
 * Обёртка над Selenium WebDriver с поддержкой пересоздания сессии.
 *
 * Selenium Grid убивает сессию по таймауту бездействия. Во время
 * ретраев Гаранта основной драйвер простаивает, и к моменту
 * следующей меры сессия уже мертва. Без пересоздания прогон
 * останавливается — меры после первой упавшей не обрабатываются.
 *
 * DriverHolder хранит текущий RemoteWebDriver и DriverFactory.
 * При ошибке сессии Scraper вызывает recreate() — драйвер
 * пересоздаётся, прогон продолжается с текущей меры.
 *
 * Единственный владелец DriverHolder — Scraper. PageLoader,
 * HumanEmulator и прочие потребители не пересоздают драйвер
 * самостоятельно: они обращаются к getDriver() и работают с тем
 * экземпляром, который в данный момент актуален.
 */

use Facebook\WebDriver\Remote\RemoteWebDriver;
use GispScraper\helpers\Logger;

/**
 * Класс DriverHolder — держит RemoteWebDriver и умеет его
 * пересоздавать через DriverFactory.
 *
 * Все классы, работающие с Selenium, принимают DriverHolder, а не
 * RemoteWebDriver, и получают актуальный драйвер через getDriver().
 * Благодаря этому при пересоздании сессии потребители не хранят
 * ссылку на мёртвый драйвер.
 */
final class DriverHolder
{
    /**
     * Текущий экземпляр Selenium WebDriver.
     * @var RemoteWebDriver
     */
    private RemoteWebDriver $driver;

    /**
     * Фабрика для создания нового драйвера при пересоздании.
     * @var DriverFactory
     */
    private DriverFactory $driverFactory;

    /**
     * Конструктор.
     *
     * @param RemoteWebDriver $driver        Первоначальный экземпляр
     *                                       Selenium WebDriver.
     * @param DriverFactory   $driverFactory Фабрика для пересоздания.
     */
    public function __construct(RemoteWebDriver $driver, DriverFactory $driverFactory)
    {
        $this->driver = $driver;
        $this->driverFactory = $driverFactory;
    }

    /**
     * Возвращает актуальный экземпляр Selenium WebDriver.
     *
     * После recreate() возвращает уже новый драйвер. Потребители
     * должны вызывать getDriver() при каждой операции, а не
     * кэшировать результат в конструкторе — иначе они продолжат
     * работать со старым драйвером.
     *
     * @return RemoteWebDriver
     */
    public function getDriver(): RemoteWebDriver
    {
        return $this->driver;
    }

    /**
     * Пересоздаёт драйвер: защищённый quit(), короткая пауза,
     * создание нового драйвера через DriverFactory.
     *
     * Новый драйвер создаётся с ротацией (браузер, User-Agent,
     * размер окна, язык, стратегия загрузки) — это часть
     * антипарсерной стратегии и нормальное поведение. Если при
     * отладке нужно зафиксировать параметры, ротация временно
     * отключается в .env (SELENIUM_*_ROTATION=false) — на работу
     * recreate() это не влияет.
     *
     * При пересоздании потребители не должны продолжать
     * использовать старый RemoteWebDriver: они получают новый
     * экземпляр через getDriver() при следующем вызове.
     *
     * @return bool true — драйвер пересоздан и готов к работе,
     *              false — DriverFactory::create() вернул null,
     *              прогон должен быть прерван.
     */
    public function recreate(): bool
    {
        Logger::log("DriverHolder: пересоздание Selenium-сессии");

        $this->quit();

        // Пауза 1 секунда — дать Grid время освободить слот после
        // quit(), чтобы новый create() не упал на отсутствии
        // свободных узлов.
        sleep(1);

        $newDriver = $this->driverFactory->create();
        if ($newDriver === null) {
            Logger::log(
                "DriverHolder: DriverFactory::create() вернул null после recreate()"
            );
            return false;
        }

        $this->driver = $newDriver;
        Logger::log("DriverHolder: сессия пересоздана");

        return true;
    }

    /**
     * Безопасно завершает текущую сессию Selenium.
     *
     * Если сессия уже мертва (таймаут бездействия, падение ноды),
     * quit() бросает исключение. Это не должно ронять прогон
     * фаталом: ошибку логируем и продолжаем.
     *
     * @return void
     */
    public function quit(): void
    {
        try {
            $this->driver->quit();
        } catch (\Throwable $e) {
            Logger::log(
                "DriverHolder: quit() пропущен (сессия уже мертва): "
                    . $e->getMessage()
            );
        }
    }
}