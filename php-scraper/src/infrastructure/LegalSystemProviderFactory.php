<?php

namespace GispScraper\infrastructure;

use GispScraper\relevance\interfaces\ParserInterface;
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
use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;
use GispScraper\scrapers\legalreference\services\LegalSystemDetector;

/**
 * @file
 * Фабрика провайдеров правовых систем (подмодель C) и online-парсеров.
 *
 * Собирает парсеры сценария legal_act_online_update для четырёх
 * систем и общий провайдер даты эталона LegalSystemDateProvider:
 *
 *   - Консультант, Кодекс, pravo.gov.ru — основной DriverHolder
 *     и основной PageLoader;
 *   - Гарант — отдельный driverHolderGarant и pageLoaderGarant
 *     со стратегией загрузки eager. Причина: на base.garant.ru висит
 *     реклама (moe.video, adfox, yandex), при normal браузер ждёт её
 *     загрузки и падает по таймауту.
 *
 * Каждая система получает свой конфиг из Dependencies::legalSystemConfig():
 * relevance['consultant'], relevance['garant'], relevance['kodeks'],
 * relevance['pravo']. Переиспользование конфига одной системы для
 * другой не допускается.
 *
 * Диспетчер сценариев (ParserFactory) больше не собирает парсеры
 * правовых систем сам — только просит их у этой фабрики.
 */
final class LegalSystemProviderFactory
{
    /**
     * Держатель зависимостей.
     * @var Dependencies
     */
    private Dependencies $deps;

    /**
     * Определитель правовой системы по домену URL.
     * @var LegalSystemDetector
     */
    private LegalSystemDetector $detector;

    /**
     * Конструктор.
     *
     * @param Dependencies $deps Держатель зависимостей.
     */
    public function __construct(Dependencies $deps)
    {
        $this->deps = $deps;
        $this->detector = new LegalSystemDetector();
    }

    /**
     * Определяет правовую систему по домену URL.
     *
     * @param string $url URL документа.
     * @return string|null consultant|garant|kodeks|pravo или null.
     */
    public function detect(string $url): ?string
    {
        return $this->detector->detect($url);
    }

    /**
     * Создаёт online-парсер по имени правовой системы.
     *
     * @param string $system Имя системы (consultant|garant|kodeks|pravo).
     * @return ParserInterface|null Парсер или null для неизвестной системы.
     */
    public function create(string $system): ?ParserInterface
    {
        return match ($system) {
            'consultant' => $this->createConsultant(),
            'garant'     => $this->createGarant(),
            'kodeks'     => $this->createKodeks(),
            'pravo'      => $this->createPravo(),
            default      => null,
        };
    }

    /**
     * Создаёт провайдер даты эталона (подмодель C).
     *
     * Провайдер получает все четыре online-парсера и сам выбирает
     * нужный по домену params.document_url через LegalSystemDetector.
     *
     * @return LegalSystemDateProvider
     */
    public function createDateProvider(): LegalSystemDateProvider
    {
        return new LegalSystemDateProvider(
            $this->detector,
            $this->createConsultant(),
            $this->createGarant(),
            $this->createKodeks(),
            $this->createPravo(),
        );
    }

    /**
     * Собирает ConsultantOnlineUpdateParser вместе со всеми его
     * зависимостями. Основной DriverHolder и основной PageLoader.
     *
     * @return ConsultantOnlineUpdateParser
     */
    public function createConsultant(): ConsultantOnlineUpdateParser
    {
        $config = $this->deps->legalSystemConfig('consultant');

        $page = new ConsultantPage(
            $this->deps->driverHolder,
            $this->deps->pageLoader,
            (int) $config['wait_timeout'],
        );

        $zoneReader = new ConsultantZoneReader(
            $this->deps->driverHolder,
            (int) $config['scroll_pause_ms'],
            (int) $config['wait_timeout'],
        );

        return new ConsultantOnlineUpdateParser(
            $page,
            new ConsultantTitleParser($this->deps->dateExtractor),
            new ConsultantStatusDetector(),
            $zoneReader,
        );
    }

    /**
     * Собирает GarantOnlineUpdateParser вместе со всеми его
     * зависимостями. Отдельный драйвер со стратегией eager.
     *
     * @return GarantOnlineUpdateParser
     */
    public function createGarant(): GarantOnlineUpdateParser
    {
        $config = $this->deps->legalSystemConfig('garant');

        $page = new GarantPage(
            $this->deps->driverHolderGarant,
            $this->deps->pageLoaderGarant,
            (int) $config['wait_timeout'],
            $this->deps->httpClient,
        );

        return new GarantOnlineUpdateParser(
            $page,
            new GarantTitleParser(),
            new GarantStatusDetector(),
            new GarantZoneReader(),
        );
    }

    /**
     * Собирает KodeksOnlineUpdateParser вместе со всеми его
     * зависимостями. Основной DriverHolder и основной PageLoader.
     *
     * @return KodeksOnlineUpdateParser
     */
    public function createKodeks(): KodeksOnlineUpdateParser
    {
        $config = $this->deps->legalSystemConfig('kodeks');

        $page = new KodeksPage(
            $this->deps->driverHolder,
            $this->deps->pageLoader,
            (int) $config['wait_timeout'],
        );

        $zoneReader = new KodeksZoneReader(
            $page,
            (int) $config['wait_attempts'],
            (int) $config['wait_pause_us'],
        );

        return new KodeksOnlineUpdateParser(
            $page,
            new KodeksTitleParser($this->deps->dateExtractor),
            new KodeksStatusDetector(),
            $zoneReader,
        );
    }

    /**
     * Собирает PravoOnlineUpdateParser вместе со всеми его
     * зависимостями. Основной DriverHolder и основной PageLoader,
     * отдельный конфиг relevance['pravo'].
     *
     * @return PravoOnlineUpdateParser
     */
    public function createPravo(): PravoOnlineUpdateParser
    {
        $config = $this->deps->legalSystemConfig('pravo');

        $page = new PravoPage(
            $this->deps->driverHolder,
            $this->deps->pageLoader,
            (int) $config['wait_timeout'],
        );

        return new PravoOnlineUpdateParser(
            $page,
            new PravoTitleParser($this->deps->dateExtractor),
            new PravoStatusDetector(),
        );
    }
}
