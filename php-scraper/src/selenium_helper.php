<?php
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;

function getSeleniumDriver() {
    return RemoteWebDriver::create('http://selenium:4444', DesiredCapabilities::chrome());
}

function getPageHtmlWithSelenium($url, $waitSelector = null, $timeout = 30) {
    try {
        $driver = getSeleniumDriver();
        $driver->get($url);
        // Ждём, пока появится хотя бы тег body (страница загрузилась)
        $driver->wait(10)->until(
            WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::tagName('body'))
        );
        if ($waitSelector) {
            $driver->wait($timeout)->until(
                WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector($waitSelector))
            );
        }
        usleep(2000000);
        $html = $driver->getPageSource();
        $driver->quit();
        return $html;
    } catch (Exception $e) {
        error_log("Selenium error: " . $e->getMessage());
        // Сохраняем HTML для отладки
        $html = $driver->getPageSource();
        file_put_contents('/var/www/storage/debug_selenium.html', $html);
        error_log("Selenium: Debug HTML saved to /var/www/storage/debug_selenium.html");
        return null;
    }
}

function fetchHtml($url, $useSelenium = false, $waitSelector = null) {
    if ($useSelenium) {
        return getPageHtmlWithSelenium($url, $waitSelector);
    }
    $client = new \GuzzleHttp\Client(['timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    try {
        return (string) $client->get($url)->getBody();
    } catch (Exception $e) {
        error_log("Guzzle error: " . $e->getMessage());
        return null;
    }
}