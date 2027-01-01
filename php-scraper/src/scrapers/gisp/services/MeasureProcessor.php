<?php

namespace GispScraper\scrapers\gisp\services;

/**
 * @file
 * Содержит класс MeasureProcessor для обработки одной меры поддержки.
 * Координирует парсинг, сохранение, скачивание документов и извлечение дат.
 *
 * Перед скачиванием регистрирует в таблице documents запись по каждому
 * документу из npa_links — даже если файл не будет скачиваться. Это
 * делает documents полным реестром документов меры из карточки ГИСП,
 * а не только скачанных. Благодаря этому document_relevance_checker.php
 * при повторной проверке берёт document_name и full_title для всех
 * документов меры (включая legal_act_online_update и untraceable_DOC)
 * и не ломает уникальный ключ uniq_measure_document.
 *
 * Перед проверкой актуальности читает из таблицы documents путь к
 * скачанному файлу и извлечённую дату и передаёт их в relevance-модуль
 * через cardDocuments.
 *
 * Драйвер берётся через DriverHolder в начале process() один раз.
 * Внутри process() recreate() не происходит (пересоздание — только
 * в Scraper после возврата из process()), поэтому держать локальную
 * ссылку безопасно. Это гарантирует, что после recreate() в Scraper
 * следующий вызов process() получит актуальный драйвер.
 */

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use GispScraper\helpers\Logger;
use GispScraper\infrastructure\Config;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\scrapers\gisp\parsers\MeasureDetailParser;
use GispScraper\scrapers\gisp\parsers\TabParser;
use GispScraper\scrapers\gisp\parsers\NpaParser;
use GispScraper\scrapers\gisp\interfaces\DownloaderInterface;
use GispScraper\scrapers\gisp\interfaces\MeasureProcessorInterface;
use GispScraper\scrapers\gisp\interfaces\MeasureSaverInterface;
use GispScraper\scrapers\gisp\interfaces\DateExtractorServiceInterface;
use GispScraper\relevance\RelevanceChecker;
use GispScraper\relevance\ScenarioMatcher;
use GispScraper\relevance\repositories\LlmReadinessRepository;
use GispScraper\helpers\UrlNormalizer;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;

/**
 * Класс MeasureProcessor отвечает за полную обработку одной меры:
 * - навигация по страницам (карточка, вкладки),
 * - вызов парсеров для извлечения данных,
 * - сохранение данных в БД,
 * - регистрация в documents базовой записи по каждому документу
 *   из npa_links (полный реестр документов меры из карточки ГИСП),
 * - скачивание прикреплённых документов,
 * - извлечение и сохранение дат из документов,
 * - чтение из таблицы documents пути к скачанному файлу и
 *   извлечённой даты для передачи в relevance-модуль,
 * - запуск проверки актуальности документов.
 *
 * Реализует интерфейс MeasureProcessorInterface.
 */
class MeasureProcessor implements MeasureProcessorInterface
{
    private MeasureDetailParser $detailParser;
    private TabParser $tabParser;
    private NpaParser $npaParser;
    private MeasureSaverInterface $saver;
    private DownloaderInterface $downloader;
    private DateExtractorServiceInterface $dateExtractorService;
    private DriverHolder $driverHolder;
    private Config $config;
    private CardScenarioMatcher $cardScenarioMatcher;
    private ScenarioMatcher $scenarioMatcher;
    private DownloadableLinksFilter $downloadableLinksFilter;
    private MeasureRelevanceRunner $relevanceRunner;

    /**
     * Выполнять ли проверку актуальности после сбора.
     * false — режим сбора данных (bin/collect.php): relevance и LLM не запускаются.
     * @var bool
     */
    private bool $runRelevance;

    /**
     * Репозиторий документов. Используется для чтения file_path
     * и extracted_date из таблицы documents перед проверкой
     * актуальности (buildCardDocuments).
     * @var DocumentRepository
     */
    private DocumentRepository $documentRepository;

    /**
     * Список сценариев, для которых выполняется скачивание файла,
     * находится в DownloadableLinksFilter.
     */

    /**
     * Конструктор.
     *
     * @param MeasureDetailParser             $detailParser           Парсер детальной информации карточки.
     * @param TabParser                       $tabParser              Парсер вкладок.
     * @param NpaParser                       $npaParser              Парсер раздела НПА.
     * @param MeasureSaverInterface           $saver                  Сохранение мер и ошибок.
     * @param DownloaderInterface             $downloader             Скачивание документов.
     * @param DateExtractorServiceInterface   $dateExtractorService   Извлечение дат из документов.
     * @param RelevanceChecker                $relevanceChecker       Проверка актуальности.
     * @param ScenarioMatcher                 $scenarioMatcher        Читатель measure_scenarios.json: сопоставление URL со сценарием.
     * @param DriverHolder                    $driverHolder           Держатель Selenium WebDriver.
     * @param array                           $config                 Конфигурация проекта.
     * @param UrlNormalizer                   $urlNormalizer          Нормализатор URL для сверки карточки с JSON.
     * @param DocumentRepository              $documentRepository     Репозиторий documents: чтение file_path и extracted_date.
     * @param LlmReadinessRepository|null     $llmReadinessRepository Сохранение llmReady (null — не сохранять).
     * @param bool                            $runRelevance           Запускать ли relevance после сбора (false — только сбор).
     */
    public function __construct(
        MeasureDetailParser $detailParser,
        TabParser $tabParser,
        NpaParser $npaParser,
        MeasureSaverInterface $saver,
        DownloaderInterface $downloader,
        DateExtractorServiceInterface $dateExtractorService,
        RelevanceChecker $relevanceChecker,
        ScenarioMatcher $scenarioMatcher,
        DriverHolder $driverHolder,
        Config $config,
        UrlNormalizer $urlNormalizer,
        DocumentRepository $documentRepository,
        ?LlmReadinessRepository $llmReadinessRepository = null,
        bool $runRelevance = true
    ) {
        $this->detailParser = $detailParser;
        $this->tabParser = $tabParser;
        $this->npaParser = $npaParser;
        $this->saver = $saver;
        $this->downloader = $downloader;
        $this->dateExtractorService = $dateExtractorService;
        $this->driverHolder = $driverHolder;
        $this->config = $config;
        $this->documentRepository = $documentRepository;
        $this->scenarioMatcher = $scenarioMatcher;
        $this->cardScenarioMatcher = new CardScenarioMatcher(
            $scenarioMatcher,
            $urlNormalizer,
            $saver
        );
        $this->downloadableLinksFilter = new DownloadableLinksFilter();
        $this->runRelevance = $runRelevance;
        $this->relevanceRunner = new MeasureRelevanceRunner(
            $relevanceChecker,
            $saver,
            $llmReadinessRepository
        );
    }

    /**
     * Обрабатывает одну меру: парсит, сохраняет, скачивает документы, извлекает даты,
     * запускает проверку актуальности.
     * В случае любой ошибки логирует полный стек и пробрасывает исключение выше.
     *
     * Драйвер берётся через DriverHolder один раз в начале метода:
     * внутри process() recreate() не происходит, поэтому держать
     * локальную ссылку безопасно и эффективнее, чем вызывать
     * getDriver() на каждую операцию.
     *
     * @param string $measureId Идентификатор меры (числовой, например "12425367").
     * @return void
     * @throws \Exception При критических ошибках (например, если страница меры не загружается).
     */
    public function process(string $measureId): void
    {
        try {
            $driver = $this->driverHolder->getDriver();

            // 1. Переход на страницу карточки меры (общая информация)
            $baseMeasureUrl = $this->config['base_url'] . "/nmp/measure/{$measureId}";
            $driver->get($baseMeasureUrl);
            $driver->wait(10)->until(
                WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('main.main'))
            );

            // 2. Парсим детальную информацию (назначение + блок "Что вы можете получить")
            $purpose = $this->detailParser->parse();

            // 3. Получаем URL вкладок со страницы меры (текущая страница уже загружена)
            $tabUrls = $this->getTabUrls($driver);

            // 4. Парсим каждую найденную вкладку, переходя по её URL
            $requirements = 'вкладка отсутствует';
            $requiredDocs = 'вкладка отсутствует';
            $procedureSteps = 'вкладка отсутствует';

            foreach ($tabUrls as $type => $url) {
                // Переход на страницу вкладки
                $driver->get($url);
                $driver->wait(10)->until(
                    WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('main.main'))
                );

                $selector = $this->getSelectorForTabType($type);
                $text = $this->tabParser->parse($selector); // парсим текущую страницу

                if ($type === 'requirements') {
                    $requirements = $text;
                } elseif ($type === 'documents') {
                    $requiredDocs = $text;
                } elseif ($type === 'procedure') {
                    $procedureSteps = $text;
                }
            }

            // 5. Возвращаемся на карточку (для парсинга НПА)
            $driver->get($baseMeasureUrl);
            $driver->wait(10)->until(
                WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector('main.main'))
            );

            // 6. Парсим раздел НПА и другие документы (на текущей странице карточки)
            $npaData = $this->npaParser->parse();

            // 7. Сохраняем карточку меры в таблицу measures
            $data = [
                'id' => $measureId,
                'title' => "Мера {$measureId}",
                'url' => "/nmp/measure/{$measureId}",
                'purpose' => $purpose,
                'requirements' => $requirements,
                'required_docs' => $requiredDocs,
                'procedure_steps' => $procedureSteps,
                'npa_section_exists' => $npaData['npa_section_exists'] ? 1 : 0,
            ];
            $this->saver->saveMeasure($data);

            // 8. Если раздел НПА отсутствует, записываем соответствующую ошибку
            if (!$npaData['npa_section_exists']) {
                $this->saver->saveError(
                    $measureId,
                    'no_npa_section',
                    'Раздел "НПА и другие документы" отсутствует на странице'
                );
            }

            // 9. Если есть ссылки на документы, скачиваем их и извлекаем даты
            if (!empty($npaData['npa_links'])) {
                // 9.1. Регистрируем в documents базовую запись по каждому
                // документу из npa_links — даже если файл не будет
                // скачиваться. Это делает documents полным реестром
                // документов меры из карточки ГИСП. Благодаря этому
                // document_relevance_checker.php при повторной проверке
                // получает document_name и full_title для всех документов
                // меры (включая legal_act_online_update и untraceable_DOC)
                // и не ломает уникальный ключ uniq_measure_document.
                // DownloaderOrchestrator дополнит эти записи данными
                // о скачивании через ON DUPLICATE KEY UPDATE по
                // uniq_measure_gisp_url (measure_id, gisp_url).
                $this->registerCardDocuments($measureId, $npaData['npa_links']);

                // 9.2. Отбираем только те документы, чей сценарий предполагает
                // наличие файла. Заодно сверяем карточку с measure_scenarios.json
                // и регистрируем расхождения (card_only_document, json_only_document).
                $matchedLinks = $this->cardScenarioMatcher->match($measureId, $npaData['npa_links']);
                $downloadableLinks = $this->downloadableLinksFilter->filter($matchedLinks);

                if (!empty($downloadableLinks)) {
                    $this->downloader->downloadDocuments($measureId, $downloadableLinks);
                    $this->dateExtractorService->extractAndSaveDate($measureId);
                }

                // 10. Проверка актуальности документов.
                // buildCardDocuments читает из documents путь к скачанному
                // файлу и извлечённую дату, чтобы relevance-модуль не
                // скачивал файл из ГИСП повторно.
                if ($this->runRelevance) {
                    $cardDocuments = $this->buildCardDocuments($measureId, $npaData['npa_links']);
                    $this->relevanceRunner->run($measureId, $cardDocuments);
                }
            } else {
                if ($this->runRelevance) {
                    $hasJsonOnly = false;
                    foreach ($this->scenarioMatcher->getDocuments($measureId) as $jsonDocument) {
                        if (($jsonDocument['json_only'] ?? false) === true) {
                            $hasJsonOnly = true;
                            break;
                        }
                    }

                    if ($hasJsonOnly) {
                        $this->relevanceRunner->run($measureId, []);
                    } else {
                        // Случай: у меры нет документов для проверки (пустой список)
                        $errorText = 'У меры отсутствуют документы для проверки (пустой список)';
                        Logger::log("Мера {$measureId}: {$errorText}");
                        $this->saver->saveError($measureId, 'no_documents_for_relevance', $errorText);
                    }
                }
            }
        } catch (\Exception $e) {
            // Логируем полную информацию об ошибке с стеком вызовов
            Logger::log("Ошибка при обработке меры {$measureId}: " . $e->getMessage() . "\n" . $e->getTraceAsString());
            // Пробрасываем исключение дальше, чтобы runTestMode мог его перехватить и сохранить ошибку
            throw $e;
        }
    }

    /**
     * Сохраняет ошибку, связанную с мерой, в базу данных.
     * Обёртка над MeasureSaver::saveError.
     */
    public function saveError(string $measureId, string $errorType, string $errorText): void
    {
        $this->saver->saveError($measureId, $errorType, $errorText);
    }

    /**
     * Получает URL вкладок (требования, документы, порядок получения) из текущей загруженной страницы меры.
     * Предполагает, что страница карточки уже загружена. Не выполняет переходов.
     *
     * Драйвер передаётся параметром, чтобы метод работал с тем
     * экземпляром, который актуален на момент вызова (после
     * recreate() в Scraper это уже новый драйвер).
     *
     * @param RemoteWebDriver $driver Актуальный драйвер Selenium.
     * @return array Ассоциативный массив с ключами 'requirements', 'documents', 'procedure'.
     */
    private function getTabUrls(RemoteWebDriver $driver): array
    {
        $tabUrls = [];
        try {
            $tabsList = $driver->findElement(WebDriverBy::cssSelector('ul.tabs__list'));
            $tabItems = $tabsList->findElements(WebDriverBy::cssSelector('li'));
            foreach ($tabItems as $li) {
                try {
                    $link = $li->findElement(WebDriverBy::cssSelector('a.tabs__link'));
                    $href = $link->getAttribute('href');
                    if (strpos($href, 'http') !== 0) {
                        $href = $this->config['base_url'] . $href;
                    }
                    if (strpos($href, '/requirement') !== false) {
                        $tabUrls['requirements'] = $href;
                    } elseif (strpos($href, '/stage') !== false) {
                        $tabUrls['procedure'] = $href;
                    } elseif (strpos($href, '/document') !== false) {
                        $tabUrls['documents'] = $href;
                    }
                } catch (\Exception $e) {
                    continue;
                }
            }
        } catch (\Exception $e) {
            Logger::log("Вкладки не найдены на странице: " . $e->getMessage());
        }
        return $tabUrls;
    }

    /**
     * Возвращает CSS-селектор для контента вкладки по её типу.
     */
    private function getSelectorForTabType(string $type): string
    {
        return match ($type) {
            'requirements' => 'div.info__wrapper',
            'documents'    => 'div.info__wrapper',
            'procedure'    => 'div.info__wrapper',
            default        => 'div.info__wrapper',
        };
    }

    /**
     * Регистрирует в таблице documents базовую запись по каждому
     * документу из npa_links — даже если файл не будет скачиваться.
     *
     * Делает documents полным реестром документов меры из карточки
     * ГИСП, а не только скачанных. Благодаря этому
     * document_relevance_checker.php при повторной проверке берёт
     * document_name и full_title для всех документов меры (включая
     * legal_act_online_update и untraceable_DOC) и не ломает
     * уникальный ключ uniq_measure_document.
     *
     * Поля document_type, file_path, file_hash, saved_filename,
     * extracted_date, download_error записываются как пустые или null.
     * При скачивании DownloaderOrchestrator дополнит запись через
     * DocumentRepository::save() с ON DUPLICATE KEY UPDATE по
     * uniq_measure_gisp_url (measure_id, gisp_url). Повторный прогон
     * не создаёт дубль, а обновляет существующую строку.
     *
     * @param string $measureId ID меры.
     * @param array  $npaLinks  Список ссылок из NpaParser
     *                          ([['url' => ..., 'text' => ..., 'full_title' => ...], ...]).
     * @return void
     */
    private function registerCardDocuments(string $measureId, array $npaLinks): void
    {
        foreach ($npaLinks as $link) {
            $url = (string)($link['url'] ?? '');
            if ($url === '') {
                continue;
            }

            $this->documentRepository->save(
                $measureId,
                (string)($link['text'] ?? ''),
                '',
                null,
                null,
                (string)($link['full_title'] ?? ''),
                null,
                $url,
                null,
            );
        }
    }

    /**
     * Преобразует список НПА-ссылок из NpaParser в формат, ожидаемый
     * RelevanceChecker::check().
     *
     * NpaParser отдаёт список: [['url' => ..., 'text' => ..., 'full_title' => ...], ...]
     * RelevanceChecker ожидает: [url => ['document_name' => ..., 'full_title' => ..., 'file_path' => ..., 'extracted_date' => ...], ...]
     *
     * Поля 'file_path' и 'extracted_date' берутся из таблицы documents
     * через DocumentRepository::findByMeasureId(). Они нужны relevance-модулю,
     * чтобы не скачивать файл из ГИСП повторно и не извлекать дату заново:
     * файл уже скачан, дата уже извлечена при первичном сборе.
     *
     * Если документа нет в таблице documents (не скачивался), 'file_path'
     * и 'extracted_date' будут null. Парсер relevance сам решает, как
     * поступить в этом случае.
     *
     * @param string $measureId ID меры в ГИСП.
     * @param array  $npaLinks  Список ссылок из NpaParser.
     * @return array Ассоциативный массив документов карточки.
     */
    private function buildCardDocuments(string $measureId, array $npaLinks): array
    {
        $storedDocuments = $this->documentRepository->findByMeasureId($measureId);

        $cardDocuments = [];
        foreach ($npaLinks as $link) {
            $url = $link['url'] ?? '';
            if ($url === '') {
                continue;
            }

            $stored = $storedDocuments[$url] ?? [];

            $cardDocuments[$url] = [
                'document_name' => $link['text'] ?? ($stored['document_name'] ?? ''),
                'full_title' => $link['full_title'] ?? ($stored['full_title'] ?? ''),
                'file_path' => $stored['file_path'] ?? null,
                'extracted_date' => $stored['extracted_date'] ?? null,
            ];
        }
        return $cardDocuments;
    }
}
