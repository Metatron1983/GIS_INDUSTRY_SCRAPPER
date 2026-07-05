<?php
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;

function parseMeasureList($html, $baseUrl) {
    $crawler = new \Symfony\Component\DomCrawler\Crawler($html);
    $items = [];
    $crawler->filter('a[href*="/nmp/measure/"]')->each(function ($node) use (&$items) {
        $href = $node->attr('href');
        if ($href && strpos($href, '/nmp/measure/') !== false) {
            preg_match('/\/nmp\/measure\/(\d+)/', $href, $matches);
            $id = $matches[1] ?? null;
            if ($id) {
                $items[] = [
                    'id' => $id,
                    'title' => trim($node->text()) ?: "Мера {$id}",
                    'url' => $href,
                ];
            }
        }
    });
    $unique = [];
    $seen = [];
    foreach ($items as $item) {
        if (!in_array($item['id'], $seen)) {
            $seen[] = $item['id'];
            $unique[] = $item;
        }
    }
    return ['count' => count($unique), 'items' => $unique];
}

function parseMeasureDetailWithSelenium($driver, $measureId, $baseUrl) {
    $baseMeasureUrl = "{$baseUrl}/nmp/measure/{$measureId}";
    
    $driver->get($baseMeasureUrl);
    $driver->wait(10)->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('main.main')));
    
    $data = [
        'purpose' => '',
        'requirements' => '',
        'required_docs' => '',
        'procedure_steps' => '',
        'npa_links' => [],
        'npa_section_exists' => false,
    ];
    
        // Назначение — исправленный селектор (XPath) с явным ожиданием
    try {
        $driver->wait(10)->until(
            WebDriverExpectedCondition::presenceOfElementLocated(
                WebDriverBy::xpath("//h2[contains(text(),'Назначение')]/following-sibling::div[1]")
            )
        );
        $purposeEl = $driver->findElement(
            WebDriverBy::xpath("//h2[contains(text(),'Назначение')]/following-sibling::div[1]")
        );
        $data['purpose'] = $purposeEl->getText();
    } catch (Exception $e) {}
    
    // Требования (отдельный URL) - ДОБАВЛЕНО
    try {
        $driver->get("{$baseUrl}/nmp/measure/{$measureId}/requirement");
        $driver->wait(10)->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('div.info__wrapper')));
        $data['requirements'] = $driver->findElement(WebDriverBy::cssSelector('div.info__wrapper'))->getText();
    } catch (Exception $e) {}
    
    // Порядок получения (отдельный URL) - ДОБАВЛЕНО
    try {
        $driver->get("{$baseUrl}/nmp/measure/{$measureId}/stage");
        $driver->wait(10)->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('ul.info__list-stages')));
        $data['procedure_steps'] = $driver->findElement(WebDriverBy::cssSelector('ul.info__list-stages'))->getText();
    } catch (Exception $e) {}
    
    // Необходимые документы (отдельный URL) - ДОБАВЛЕНО
    try {
        $driver->get("{$baseUrl}/nmp/measure/{$measureId}/document");
        $driver->wait(10)->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('ul.info__list-docs')));
        $data['required_docs'] = $driver->findElement(WebDriverBy::cssSelector('ul.info__list-docs'))->getText();
    } catch (Exception $e) {}
    
    // Возврат на основную страницу для НПА
    $driver->get($baseMeasureUrl);
    $driver->wait(10)->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('main.main')));
    try {
         // Явно ждём появления блока НПА
        $driver->wait(10)->until(
            WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('div.feedback__acts'))
        );
        $npaSection = $driver->findElement(WebDriverBy::cssSelector('div.feedback__acts'));
        $data['npa_section_exists'] = true;
        $links = $npaSection->findElements(WebDriverBy::cssSelector('a[href]'));
        foreach ($links as $link) {
            $href = $link->getAttribute('href');
            $text = $link->getText();
            if ($href) {
                $data['npa_links'][] = ['url' => $href, 'text' => $text ?: basename($href)];
            }
        }
    } catch (Exception $e) {
        $data['npa_section_exists'] = false;
        $data['npa_links'] = [];
    }
    
    return $data;
}