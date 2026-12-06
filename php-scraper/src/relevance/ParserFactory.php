<?php

namespace GispScraper\relevance;

/**
 * @file
 * Фабрика парсеров проверки актуальности.
 *
 * По имени сценария возвращает соответствующий парсер, реализующий
 * ParserInterface. Если сценарий не поддерживается (парсер для него
 * ещё не реализован), фабрика выбрасывает InvalidArgumentException
 * с понятным сообщением.
 *
 * На текущем этапе реализованы восемь сценариев:
 *   - FRP_online_update;
 *   - FRP_offline_update_GISP (композиция A + B′ + D:
 *     ExtractedDateProvider, DirectFileDateProvider в режиме
 *     resolveFromOtherSite(), RelevanceResultBuilder);
 *   - legal_act_online_update (Консультант, Гарант, Кодекс,
 *     pravo.gov.ru — выбор по домену URL через LegalSystemDetector);
 *   - legal_act_offline_update_GISP (композиция A + C + D:
 *     ExtractedDateProvider, LegalSystemDateProvider,
 *     RelevanceResultBuilder);
 *   - legal_act_offline_update_Link (композиция B + C + D:
 *     RemoteFilesDateProvider, LegalSystemDateProvider,
 *     RelevanceResultBuilder);
 *   - legal_act_offline_update_Link_DOC (композиция B′ + эталон + D:
 *     DirectFileDateProvider; эталон — LegalSystemDateProvider, если
 *     заполнен params.document_url, иначе RemoteFilesDateProvider в
 *     режиме resolveFromOtherSite(); RelevanceResultBuilder);
 *   - other_act_offline_update_GISP (композиция A + B + сравнение
 *     содержимого + D: ExtractedDateProvider, RemoteFilesDateProvider
 *     в режиме resolveFromOtherSite(), DocumentsContentComparator,
 *     RelevanceResultBuilder);
 *   - other_act_offline_update_Link_DOC (композиция B′ + B + D:
 *     DirectFileDateProvider, RemoteFilesDateProvider в режиме
 *     resolveFromOtherSite(), RelevanceResultBuilder).
 *
 * Остальные сценарии, заявленные в measure_scenarios.json:
 *   - если для пары (регион, сценарий) зарегистрирован региональный
 *     парсер в RegionalParserRegistry — используется он;
 *   - иначе выбрасывается InvalidArgumentException.
 *
 * Региональные парсеры добавляются по мере реализации этапа 2.
 *
 * Фабрика хранит общие зависимости парсеров и собирает цепочки
 * внутренних сервисов на месте. Класс раздут — рефакторинг на
 * компоненты отложен до реализации всех 12 сценариев (07_ТУДУ 7.4).
 *
 * Драйверы передаются через DriverHolder. Потребители внутри
 * фабрики (страницы правовых систем) принимают DriverHolder и
 * получают актуальный драйвер через getDriver() при каждой
 * операции.
 *
 * Каждая правовая система получает отдельный конфиг
 * (relevance['consultant'], relevance['garant'],
 * relevance['kodeks'], relevance['pravo']). Переиспользование
 * конфига одной системы для другой не допускается — это было
 * архитектурным костылём, устранено.
 */

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileNameSanitizer;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\relevance\scenarios\CardValueProvider;
use GispScraper\relevance\scenarios\DirectSiteValueProvider;
use GispScraper\relevance\scenarios\EtalonChoiceProvider;
use GispScraper\relevance\scenarios\FileValueProvider;
use GispScraper\relevance\scenarios\LegalSystemValueProvider;
use GispScraper\relevance\scenarios\PageSourceValueProvider;
use GispScraper\relevance\scenarios\PageValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\DirectFileDateProvider;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\DocumentsContentComparator;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\RemoteFilesDateProvider;
use GispScraper\relevance\services\WebPageFetcher;
use GispScraper\scrapers\frp\parsers\FRPOfflineUpdateGispParser;
use GispScraper\scrapers\frp\parsers\FRPOnlineUpdateParser;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;

use GispScraper\scrapers\legalreference\downloaders\FileNamer as LegalFileNamer;
use GispScraper\scrapers\legalreference\parsers\consultant\ConsultantOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\consultant\ConsultantStatusDetector;
use GispScraper\scrapers\legalreference\parsers\consultant\ConsultantTitleParser;
use GispScraper\scrapers\legalreference\parsers\consultant\ConsultantZoneReader;
use GispScraper\scrapers\legalreference\parsers\consultant\loaders\ConsultantPage;

use GispScraper\scrapers\legalreference\parsers\garant\GarantOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\garant\GarantStatusDetector;
use GispScraper\scrapers\legalreference\parsers\garant\GarantTitleParser;
use GispScraper\scrapers\legalreference\parsers\garant\GarantZoneReader;
use GispScraper\scrapers\legalreference\parsers\garant\loaders\GarantPage;

use GispScraper\scrapers\legalreference\parsers\kodeks\KodeksOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\kodeks\KodeksStatusDetector;
use GispScraper\scrapers\legalreference\parsers\kodeks\KodeksTitleParser;
use GispScraper\scrapers\legalreference\parsers\kodeks\KodeksZoneReader;
use GispScraper\scrapers\legalreference\parsers\kodeks\loaders\KodeksPage;

use GispScraper\scrapers\legalreference\parsers\pravo\PravoOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\pravo\PravoStatusDetector;
use GispScraper\scrapers\legalreference\parsers\pravo\PravoTitleParser;
use GispScraper\scrapers\legalreference\parsers\pravo\loaders\PravoPage;

use GispScraper\scrapers\legalreference\parsers\offline_update_gisp\LegalActOfflineUpdateGispParser;
use GispScraper\scrapers\legalreference\parsers\offline_update_link\LegalActOfflineUpdateLinkParser;
use GispScraper\scrapers\legalreference\parsers\offline_update_link_doc\LegalActOfflineUpdateLinkDocParser;
use GispScraper\scrapers\generic\parsers\other_act_offline_update_gisp\OtherActOfflineUpdateGispParser;
use GispScraper\scrapers\generic\parsers\other_act_offline_update_link_doc\OtherActOfflineUpdateLinkDocParser;

use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;
use GispScraper\scrapers\legalreference\services\LegalSystemDetector;
use GuzzleHttp\Client;
use InvalidArgumentException;

/**
 * Класс ParserFactory — сборка парсеров по имени сценария.
 */
final class ParserFactory implements ParserFactoryInterface
{
    private Client $httpClient;
    private FileTextReader $fileTextReader;
    private DateExtractor $dateExtractor;
    private DocumentValidator $documentValidator;
    private FileNameSanitizer $fileNameSanitizer;
    private string $tempPath;
    private int $folderPermissions;
    private DriverHolder $driverHolder;
    private PageLoader $pageLoader;
    private DriverHolder $driverHolderGarant;
    private PageLoader $pageLoaderGarant;
    private array $consultantConfig;
    private array $garantConfig;
    private array $kodeksConfig;
    private array $pravoConfig;
    private LegalSystemDetector $legalSystemDetector;
    private RegionalParserRegistry $regionalParserRegistry;
    private FileDownloader $fileDownloader;
    private DocumentRepository $documentRepository;
    private string $documentsPath;
    private OtherSitesDocumentsRepository $otherSitesDocumentsRepository;

    public function __construct(
        Client $httpClient,
        FileTextReader $fileTextReader,
        DateExtractor $dateExtractor,
        DocumentValidator $documentValidator,
        FileNameSanitizer $fileNameSanitizer,
        string $tempPath,
        int $folderPermissions,
        DriverHolder $driverHolder,
        PageLoader $pageLoader,
        array $consultantConfig,
        array $garantConfig,
        array $kodeksConfig,
        array $pravoConfig,
        LegalSystemDetector $legalSystemDetector,
        DriverHolder $driverHolderGarant,
        PageLoader $pageLoaderGarant,
        RegionalParserRegistry $regionalParserRegistry,
        FileDownloader $fileDownloader,
        DocumentRepository $documentRepository,
        string $documentsPath,
        OtherSitesDocumentsRepository $otherSitesDocumentsRepository
    ) {
        $this->httpClient = $httpClient;
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
        $this->documentValidator = $documentValidator;
        $this->fileNameSanitizer = $fileNameSanitizer;
        $this->tempPath = $tempPath;
        $this->folderPermissions = $folderPermissions;
        $this->driverHolder = $driverHolder;
        $this->pageLoader = $pageLoader;
        $this->consultantConfig = $consultantConfig;
        $this->garantConfig = $garantConfig;
        $this->kodeksConfig = $kodeksConfig;
        $this->pravoConfig = $pravoConfig;
        $this->legalSystemDetector = $legalSystemDetector;
        $this->driverHolderGarant = $driverHolderGarant;
        $this->pageLoaderGarant = $pageLoaderGarant;
        $this->regionalParserRegistry = $regionalParserRegistry;
        $this->fileDownloader = $fileDownloader;
        $this->documentRepository = $documentRepository;
        $this->documentsPath = $documentsPath;
        $this->otherSitesDocumentsRepository = $otherSitesDocumentsRepository;
    }

    /**
     * Создаёт парсер по имени сценария проверки актуальности.
     *
     * @param string $scenario       Имя сценария.
     * @param array  $documentConfig Конфиг документа из measure_scenarios.json.
     * @return ParserInterface
     * @throws InvalidArgumentException Если сценарий не поддерживается.
     */
    public function create(string $scenario, array $documentConfig = []): ParserInterface
    {
        return match ($scenario) {
            'FRP_online_update' => $this->createFrpOnlineUpdateParser(),
            'FRP_offline_update_GISP' => $this->createFrpOfflineUpdateGispParser(),
            'legal_act_online_update' => $this->createLegalActOnlineUpdateParser($documentConfig),
            'legal_act_offline_update_GISP' => $this->createLegalActOfflineUpdateGispParser(),
            'legal_act_offline_update_Link' => $this->createLegalActOfflineUpdateLinkParser(),
            'legal_act_offline_update_Link_DOC' => $this->createLegalActOfflineUpdateLinkDocParser(),
            'other_act_offline_update_GISP' => $this->createOtherActOfflineUpdateGispParser(),
            'other_act_offline_update_Link_DOC' => $this->createOtherActOfflineUpdateLinkDocParser(),
            default => $this->createRegionalOrThrow($scenario, $documentConfig),
        };
    }

    /**
     * Собирает FRPOnlineUpdateParser.
     *
     * @return FRPOnlineUpdateParser
     */
    private function createFrpOnlineUpdateParser(): FRPOnlineUpdateParser
    {
        return new FRPOnlineUpdateParser(
            $this->fileTextReader,
            $this->dateExtractor,
        );
    }

    /**
     * Собирает FRPOfflineUpdateGispParser.
     *
     * Композиция A + B′ + D:
     *   - ExtractedDateProvider — дата файла ГИСП из cardDocument;
     *   - DirectFileDateProvider в режиме resolveFromOtherSite() —
     *     файл по прямой ссылке params.official_url и его дата,
     *     запись в other_sites_documents;
     *   - RelevanceResultBuilder — сравнение двух дат и DTO.
     *
     * @return FRPOfflineUpdateGispParser
     */
    private function createFrpOfflineUpdateGispParser(): FRPOfflineUpdateGispParser
    {
        return new FRPOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->dateExtractor),
                new DirectSiteValueProvider($this->createDirectFileDateProvider(), 'official_url', 'frp_'),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }

    /**
     * Определяет правовую систему по URL документа и собирает
     * соответствующий парсер сценария legal_act_online_update.
     *
     * URL берётся из documentConfig['params']['document_url'], если
     * задан, иначе из documentConfig['GISP_url']. Система
     * определяется через LegalSystemDetector (consultant, garant,
     * kodeks, pravo).
     *
     * @param array $documentConfig Конфиг документа из measure_scenarios.json.
     * @return ParserInterface
     * @throws InvalidArgumentException Если система не распознана.
     */
    private function createLegalActOnlineUpdateParser(array $documentConfig): ParserInterface
    {
        $url = (string)($documentConfig['params']['document_url'] ?? '');
        if ($url === '') {
            $url = (string)($documentConfig['GISP_url'] ?? '');
        }

        $system = $this->legalSystemDetector->detect($url);

        return match ($system) {
            'consultant' => $this->createConsultantParser(),
            'garant'     => $this->createGarantParser(),
            'kodeks'     => $this->createKodeksParser(),
            'pravo'      => $this->createPravoParser(),

            default => throw new InvalidArgumentException(
                "Не удалось определить правовую систему по URL '{$url}' "
                    . "для сценария legal_act_online_update."
            ),
        };
    }

    /**
     * Собирает LegalActOfflineUpdateGispParser.
     *
     * Композиция A + C + D:
     *   - ExtractedDateProvider — дата первичного источника из
     *     cardDocument['extracted_date'];
     *   - LegalSystemDateProvider — дата эталона из правовой системы
     *     по params.document_url;
     *   - RelevanceResultBuilder — сравнение двух дат и DTO.
     *
     * @return LegalActOfflineUpdateGispParser
     */
    private function createLegalActOfflineUpdateGispParser(): LegalActOfflineUpdateGispParser
    {
        return new LegalActOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->dateExtractor),
                new LegalSystemValueProvider($this->createLegalSystemDateProvider()),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }

    /**
     * Собирает LegalActOfflineUpdateLinkParser.
     *
     * Композиция B + C + D:
     *   - RemoteFilesDateProvider — дата первичного источника:
     *     скачивает файлы с внешнего сайта, выбирает максимальную
     *     дату, сохраняет в storage/documents/<measure_id>/ и
     *     регистрирует в documents;
     *   - LegalSystemDateProvider — дата эталона из правовой системы
     *     по params.document_url;
     *   - RelevanceResultBuilder — сравнение двух дат и DTO.
     *
     * @return LegalActOfflineUpdateLinkParser
     */
    private function createLegalActOfflineUpdateLinkParser(): LegalActOfflineUpdateLinkParser
    {
        return new LegalActOfflineUpdateLinkParser(
            new ScenarioFlow(
                new PageSourceValueProvider($this->createRemoteFilesDateProvider()),
                new LegalSystemValueProvider($this->createLegalSystemDateProvider()),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }

    /**
     * Собирает LegalActOfflineUpdateLinkDocParser.
     *
     * Композиция B′ + эталон + D:
     *   - DirectFileDateProvider — файл по GISP_url и его дата;
     *   - LegalSystemDateProvider — эталон из правовой системы, если
     *     params.document_url заполнен (дата, статус, текст);
     *   - RemoteFilesDateProvider в режиме resolveFromOtherSite() —
     *     файлы с целевой страницы, если document_url пуст;
     *   - RelevanceResultBuilder — сравнение дат и DTO.
     *
     * @return LegalActOfflineUpdateLinkDocParser
     */
    private function createLegalActOfflineUpdateLinkDocParser(): LegalActOfflineUpdateLinkDocParser
    {
        return new LegalActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider($this->createDirectFileDateProvider(), $this->dateExtractor),
                new EtalonChoiceProvider(
                    new LegalSystemValueProvider($this->createLegalSystemDateProvider()),
                    new PageValueProvider($this->createRemoteFilesDateProvider())
                ),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }

    /**
     * Собирает OtherActOfflineUpdateGispParser.
     *
     * Композиция A + B + сравнение содержимого + D:
     *   - ExtractedDateProvider — дата файла ГИСП из cardDocument;
     *   - RemoteFilesDateProvider в режиме resolveFromOtherSite() —
     *     файл и дата с сайта первоисточника, запись в
     *     other_sites_documents;
     *   - DocumentsContentComparator — сравнение содержимого, когда
     *     дат для сравнения не хватает;
     *   - RelevanceResultBuilder — итоговый DTO.
     *
     * @return OtherActOfflineUpdateGispParser
     */
    private function createOtherActOfflineUpdateGispParser(): OtherActOfflineUpdateGispParser
    {
        return new OtherActOfflineUpdateGispParser(
            new ExtractedDateProvider(),
            $this->createRemoteFilesDateProvider(),
            new DocumentsContentComparator($this->fileTextReader),
            new RelevanceResultBuilder(),
            $this->fileTextReader,
            $this->dateExtractor,
        );
    }

    /**
     * Собирает OtherActOfflineUpdateLinkDocParser.
     *
     * Композиция B′ + B + D:
     *   - DirectFileDateProvider — файл по GISP_url и его дата;
     *   - RemoteFilesDateProvider в режиме resolveFromOtherSite() —
     *     файлы с целевой страницы (params.target_url, иначе сам
     *     GISP_url), выбор файла с максимальной датой;
     *   - RelevanceResultBuilder — сравнение дат и DTO.
     *
     * Правовая система не используется: эталон — только страница
     * внешнего сайта.
     *
     * @return OtherActOfflineUpdateLinkDocParser
     */
    private function createOtherActOfflineUpdateLinkDocParser(): OtherActOfflineUpdateLinkDocParser
    {
        return new OtherActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider($this->createDirectFileDateProvider(), $this->dateExtractor),
                new PageValueProvider($this->createRemoteFilesDateProvider()),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }

    /**
     * Собирает RemoteFilesDateProvider (подмодель B).
     *
     * @return RemoteFilesDateProvider
     */
    private function createRemoteFilesDateProvider(): RemoteFilesDateProvider
    {
        return new RemoteFilesDateProvider(
            new WebPageFetcher($this->httpClient, $this->pageLoader),
            new FileLinkCollector($this->dateExtractor),
            $this->fileDownloader,
            new FileDateResolver($this->fileTextReader, $this->dateExtractor, new DocumentValueResolver($this->dateExtractor)),
            new LegalFileNamer($this->fileNameSanitizer),
            $this->documentRepository,
            $this->otherSitesDocumentsRepository,
            $this->documentValidator,
            $this->documentsPath,
            $this->tempPath,
            $this->folderPermissions,
        );
    }

    /**
     * Собирает DirectFileDateProvider (подмодель B′).
     *
     * B′ скачивает файл по прямой ссылке без загрузки страницы и
     * сбора ссылок: resolveGispFile() — файл по GISP_url для
     * сценариев *_Link_DOC, resolveFromOtherSite() — файл на сайте
     * первоисточника (FRP_offline_update_GISP).
     *
     * @return DirectFileDateProvider
     */
    private function createDirectFileDateProvider(): DirectFileDateProvider
    {
        return new DirectFileDateProvider(
            $this->fileDownloader,
            new FileDateResolver($this->fileTextReader, $this->dateExtractor, new DocumentValueResolver($this->dateExtractor)),
            $this->documentValidator,
            new LegalFileNamer($this->fileNameSanitizer),
            $this->documentRepository,
            $this->otherSitesDocumentsRepository,
            $this->documentsPath,
            $this->tempPath,
            $this->folderPermissions,
        );
    }

    /**
     * Собирает LegalSystemDateProvider (подмодель C).
     *
     * Используется двумя offline_update-сценариями (GISP и Link) —
     * один и тот же компонент, разные источники даты первичного
     * источника.
     *
     * @return LegalSystemDateProvider
     */
    private function createLegalSystemDateProvider(): LegalSystemDateProvider
    {
        return new LegalSystemDateProvider(
            $this->legalSystemDetector,
            $this->createConsultantParser(),
            $this->createGarantParser(),
            $this->createKodeksParser(),
            $this->createPravoParser(),
        );
    }

    /**
     * Собирает ConsultantOnlineUpdateParser вместе со всеми его
     * зависимостями.
     *
     * @return ConsultantOnlineUpdateParser
     */
    private function createConsultantParser(): ConsultantOnlineUpdateParser
    {
        $page = new ConsultantPage(
            $this->driverHolder,
            $this->pageLoader,
            (int)$this->consultantConfig['wait_timeout'],
        );

        $titleParser = new ConsultantTitleParser($this->dateExtractor);
        $statusDetector = new ConsultantStatusDetector();

        $zoneReader = new ConsultantZoneReader(
            $this->driverHolder,
            (int)$this->consultantConfig['scroll_pause_ms'],
            (int)$this->consultantConfig['wait_timeout'],
        );

        return new ConsultantOnlineUpdateParser(
            $page,
            $titleParser,
            $statusDetector,
            $zoneReader,
        );
    }

    /**
     * Собирает GarantOnlineUpdateParser вместе со всеми его
     * зависимостями.
     *
     * @return GarantOnlineUpdateParser
     */
    private function createGarantParser(): GarantOnlineUpdateParser
    {
        $page = new GarantPage(
            $this->driverHolderGarant,
            $this->pageLoaderGarant,
            (int)$this->garantConfig['wait_timeout'],
        );

        $titleParser = new GarantTitleParser();
        $statusDetector = new GarantStatusDetector();
        $zoneReader = new GarantZoneReader();

        return new GarantOnlineUpdateParser(
            $page,
            $titleParser,
            $statusDetector,
            $zoneReader,
        );
    }

    /**
     * Собирает KodeksOnlineUpdateParser вместе со всеми его
     * зависимостями.
     *
     * @return KodeksOnlineUpdateParser
     */
    private function createKodeksParser(): KodeksOnlineUpdateParser
    {
        $page = new KodeksPage(
            $this->driverHolder,
            $this->pageLoader,
            (int)$this->kodeksConfig['wait_timeout'],
        );

        $titleParser = new KodeksTitleParser($this->dateExtractor);
        $statusDetector = new KodeksStatusDetector();

        $zoneReader = new KodeksZoneReader(
            $page,
            (int)$this->kodeksConfig['wait_attempts'],
            (int)$this->kodeksConfig['wait_pause_us'],
        );

        return new KodeksOnlineUpdateParser(
            $page,
            $titleParser,
            $statusDetector,
            $zoneReader,
        );
    }

    /**
     * Собирает PravoOnlineUpdateParser вместе со всеми его
     * зависимостями.
     *
     * Использует основной DriverHolder и основной PageLoader.
     * Таймаут ожидания берётся из отдельного конфига
     * relevance['pravo']['wait_timeout']. Переиспользование
     * конфига Консультанта для pravo не допускается — это было
     * архитектурным костылём, устранено.
     *
     * @return PravoOnlineUpdateParser
     */
    private function createPravoParser(): PravoOnlineUpdateParser
    {
        $page = new PravoPage(
            $this->driverHolder,
            $this->pageLoader,
            (int)$this->pravoConfig['wait_timeout'],
        );

        $titleParser = new PravoTitleParser($this->dateExtractor);
        $statusDetector = new PravoStatusDetector();

        return new PravoOnlineUpdateParser(
            $page,
            $titleParser,
            $statusDetector,
        );
    }

    /**
     * Пытается создать региональный парсер.
     *
     * @param string $scenario       Имя сценария.
     * @param array  $documentConfig Конфиг документа.
     * @return ParserInterface
     * @throws InvalidArgumentException Если парсер не найден.
     */
    private function createRegionalOrThrow(string $scenario, array $documentConfig): ParserInterface
    {
        $region = (string)($documentConfig['_region'] ?? '');

        if ($region !== '') {
            $regionalParser = $this->regionalParserRegistry->getParser(
                $region,
                $scenario,
                $this->buildRegionalDependencies()
            );
            if ($regionalParser !== null) {
                return $regionalParser;
            }
        }

        throw new InvalidArgumentException(
            "Сценарий '{$scenario}' не поддерживается. "
                . "Парсер для него ещё не реализован."
        );
    }

    /**
     * Собирает массив зависимостей для региональных парсеров.
     *
     * @return array
     */
    private function buildRegionalDependencies(): array
    {
        return [
            'httpClient' => $this->httpClient,
            'fileTextReader' => $this->fileTextReader,
            'dateExtractor' => $this->dateExtractor,
            'documentValidator' => $this->documentValidator,
            'fileNameSanitizer' => $this->fileNameSanitizer,
            'tempPath' => $this->tempPath,
            'folderPermissions' => $this->folderPermissions,
            'driverHolder' => $this->driverHolder,
            'pageLoader' => $this->pageLoader,
            'driverHolderGarant' => $this->driverHolderGarant,
            'pageLoaderGarant' => $this->pageLoaderGarant,
        ];
    }
}
