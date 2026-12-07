<?php

namespace GispScraper\relevance;

use GispScraper\infrastructure\Dependencies;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\infrastructure\LegalSystemProviderFactory;
use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\scenarios\CardValueProvider;
use GispScraper\relevance\scenarios\DirectSiteValueProvider;
use GispScraper\relevance\scenarios\EtalonChoiceProvider;
use GispScraper\relevance\scenarios\FileValueProvider;
use GispScraper\relevance\scenarios\LegalSystemValueProvider;
use GispScraper\relevance\scenarios\PageSourceValueProvider;
use GispScraper\relevance\scenarios\PageValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\DocumentsContentComparator;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\scenarios\frp_offline_update_gisp\FRPOfflineUpdateGispParser;
use GispScraper\relevance\scenarios\legal_act_offline_update_gisp\LegalActOfflineUpdateGispParser;
use GispScraper\relevance\scenarios\legal_act_offline_update_link\LegalActOfflineUpdateLinkParser;
use GispScraper\relevance\scenarios\legal_act_offline_update_link_doc\LegalActOfflineUpdateLinkDocParser;
use GispScraper\relevance\scenarios\other_act_offline_update_gisp\OtherActOfflineUpdateGispParser;
use GispScraper\relevance\scenarios\other_act_offline_update_link_doc\OtherActOfflineUpdateLinkDocParser;
use GispScraper\scrapers\frp\parsers\FRPOnlineUpdateParser;
use InvalidArgumentException;

/**
 * @file
 * Диспетчер сценариев проверки актуальности.
 *
 * По имени сценария возвращает соответствующий парсер, реализующий
 * ParserInterface. Если сценарий не поддерживается (парсер для него
 * ещё не реализован), диспетчер выбрасывает InvalidArgumentException
 * с понятным сообщением.
 *
 * Реализованы восемь сценариев:
 *   - FRP_online_update;
 *   - FRP_offline_update_GISP (A + B′ + D);
 *   - legal_act_online_update (Консультант, Гарант, Кодекс,
 *     pravo.gov.ru — выбор по домену URL);
 *   - legal_act_offline_update_GISP (A + C + D);
 *   - legal_act_offline_update_Link (B + C + D);
 *   - legal_act_offline_update_Link_DOC (B′ + эталон + D);
 *   - other_act_offline_update_GISP (A + B + сравнение содержимого + D);
 *   - other_act_offline_update_Link_DOC (B′ + B + D).
 *
 * Сценарии-оркестраторы собираются из общего ScenarioFlow и
 * поставщиков значений. Готовые провайдеры подмоделей B/B′ и C
 * диспетчер получает у фабрик:
 *   - FilesProviderFactory — B (файлы со страницы) и B′ (файл
 *     по прямой ссылке);
 *   - LegalSystemProviderFactory — online-парсеры правовых систем
 *     и провайдер даты эталона.
 *
 * Общие зависимости (конфиг, оба Selenium, репозитории, пути,
 * HTTP-клиент, чтение файлов и даты) собраны в Dependencies.
 *
 * Остальные сценарии, заявленные в measure_scenarios.json:
 *   - если для пары (регион, сценарий) зарегистрирован региональный
 *     парсер в RegionalParserRegistry — используется он;
 *   - иначе выбрасывается InvalidArgumentException.
 */
final class ParserFactory implements ParserFactoryInterface
{
    /**
     * Держатель общих зависимостей.
     * @var Dependencies
     */
    private Dependencies $deps;

    /**
     * Фабрика провайдеров B и B′.
     * @var FilesProviderFactory
     */
    private FilesProviderFactory $filesProviderFactory;

    /**
     * Фабрика провайдеров правовых систем (C) и online-парсеров.
     * @var LegalSystemProviderFactory
     */
    private LegalSystemProviderFactory $legalSystemProviderFactory;

    /**
     * Реестр региональных парсеров.
     * @var RegionalParserRegistry
     */
    private RegionalParserRegistry $regionalParserRegistry;

    /**
     * Конструктор.
     *
     * @param Dependencies                $deps                      Общие зависимости.
     * @param FilesProviderFactory        $filesProviderFactory      Провайдеры B и B′.
     * @param LegalSystemProviderFactory  $legalSystemProviderFactory Провайдеры C.
     * @param RegionalParserRegistry      $regionalParserRegistry    Реестр региональных парсеров.
     */
    public function __construct(
        Dependencies $deps,
        FilesProviderFactory $filesProviderFactory,
        LegalSystemProviderFactory $legalSystemProviderFactory,
        RegionalParserRegistry $regionalParserRegistry
    ) {
        $this->deps = $deps;
        $this->filesProviderFactory = $filesProviderFactory;
        $this->legalSystemProviderFactory = $legalSystemProviderFactory;
        $this->regionalParserRegistry = $regionalParserRegistry;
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
     * Файл уже скачан модулем gisp, парсер читает его с диска.
     *
     * @return FRPOnlineUpdateParser
     */
    private function createFrpOnlineUpdateParser(): FRPOnlineUpdateParser
    {
        return new FRPOnlineUpdateParser(
            $this->deps->fileTextReader,
            $this->deps->dateExtractor,
        );
    }

    /**
     * Собирает FRPOfflineUpdateGispParser (A + B′ + D).
     *
     * @return FRPOfflineUpdateGispParser
     */
    private function createFrpOfflineUpdateGispParser(): FRPOfflineUpdateGispParser
    {
        return new FRPOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->deps->dateExtractor),
                new DirectSiteValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    'official_url',
                    'frp_'
                ),
                new RelevanceResultBuilder(),
                $this->deps->fileTextReader,
                $this->deps->dateExtractor,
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
        $url = (string) ($documentConfig['params']['document_url'] ?? '');
        if ($url === '') {
            $url = (string) ($documentConfig['GISP_url'] ?? '');
        }

        $system = $this->legalSystemProviderFactory->detect($url);
        $parser = $system !== null
            ? $this->legalSystemProviderFactory->create($system)
            : null;

        if ($parser === null) {
            throw new InvalidArgumentException(
                "Не удалось определить правовую систему по URL '{$url}' "
                    . "для сценария legal_act_online_update."
            );
        }

        return $parser;
    }

    /**
     * Собирает LegalActOfflineUpdateGispParser (A + C + D).
     *
     * @return LegalActOfflineUpdateGispParser
     */
    private function createLegalActOfflineUpdateGispParser(): LegalActOfflineUpdateGispParser
    {
        return new LegalActOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->deps->dateExtractor),
                new LegalSystemValueProvider($this->legalSystemProviderFactory->createDateProvider()),
                new RelevanceResultBuilder(),
                $this->deps->fileTextReader,
                $this->deps->dateExtractor,
            )
        );
    }

    /**
     * Собирает LegalActOfflineUpdateLinkParser (B + C + D).
     *
     * @return LegalActOfflineUpdateLinkParser
     */
    private function createLegalActOfflineUpdateLinkParser(): LegalActOfflineUpdateLinkParser
    {
        return new LegalActOfflineUpdateLinkParser(
            new ScenarioFlow(
                new PageSourceValueProvider($this->filesProviderFactory->createRemote()),
                new LegalSystemValueProvider($this->legalSystemProviderFactory->createDateProvider()),
                new RelevanceResultBuilder(),
                $this->deps->fileTextReader,
                $this->deps->dateExtractor,
            )
        );
    }

    /**
     * Собирает LegalActOfflineUpdateLinkDocParser (B′ + эталон + D).
     *
     * Эталон — правовая система по params.document_url, иначе
     * страница сайта по params.target_url.
     *
     * @return LegalActOfflineUpdateLinkDocParser
     */
    private function createLegalActOfflineUpdateLinkDocParser(): LegalActOfflineUpdateLinkDocParser
    {
        return new LegalActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    $this->deps->dateExtractor
                ),
                new EtalonChoiceProvider(
                    new LegalSystemValueProvider($this->legalSystemProviderFactory->createDateProvider()),
                    new PageValueProvider($this->filesProviderFactory->createRemote())
                ),
                new RelevanceResultBuilder(),
                $this->deps->fileTextReader,
                $this->deps->dateExtractor,
            )
        );
    }

    /**
     * Собирает OtherActOfflineUpdateGispParser
     * (A + B + сравнение содержимого + D).
     *
     * @return OtherActOfflineUpdateGispParser
     */
    private function createOtherActOfflineUpdateGispParser(): OtherActOfflineUpdateGispParser
    {
        return new OtherActOfflineUpdateGispParser(
            new ExtractedDateProvider(),
            $this->filesProviderFactory->createRemote(),
            new DocumentsContentComparator($this->deps->fileTextReader),
            new RelevanceResultBuilder(),
            $this->deps->fileTextReader,
            $this->deps->dateExtractor,
        );
    }

    /**
     * Собирает OtherActOfflineUpdateLinkDocParser (B′ + B + D).
     *
     * @return OtherActOfflineUpdateLinkDocParser
     */
    private function createOtherActOfflineUpdateLinkDocParser(): OtherActOfflineUpdateLinkDocParser
    {
        return new OtherActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    $this->deps->dateExtractor
                ),
                new PageValueProvider($this->filesProviderFactory->createRemote()),
                new RelevanceResultBuilder(),
                $this->deps->fileTextReader,
                $this->deps->dateExtractor,
            )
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
        $region = (string) ($documentConfig['_region'] ?? '');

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
            'httpClient' => $this->deps->httpClient,
            'fileTextReader' => $this->deps->fileTextReader,
            'dateExtractor' => $this->deps->dateExtractor,
            'documentValidator' => $this->deps->documentValidator,
            'fileNameSanitizer' => $this->deps->fileNameSanitizer,
            'tempPath' => $this->deps->tempPath,
            'folderPermissions' => $this->deps->folderPermissions,
            'driverHolder' => $this->deps->driverHolder,
            'pageLoader' => $this->deps->pageLoader,
            'driverHolderGarant' => $this->deps->driverHolderGarant,
            'pageLoaderGarant' => $this->deps->pageLoaderGarant,
        ];
    }
}
