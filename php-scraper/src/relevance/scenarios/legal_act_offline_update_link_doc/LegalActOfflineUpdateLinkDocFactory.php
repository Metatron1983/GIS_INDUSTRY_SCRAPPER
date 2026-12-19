<?php

namespace GispScraper\relevance\scenarios\legal_act_offline_update_link_doc;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\infrastructure\LegalSystemProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use GispScraper\relevance\scenarios\EtalonChoiceProvider;
use GispScraper\relevance\scenarios\FileValueProvider;
use GispScraper\relevance\scenarios\LegalSystemValueProvider;
use GispScraper\relevance\scenarios\PageValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Фабрика сценария legal_act_offline_update_Link_DOC.
 *
 * Собирает B′ + эталон + D: файл по GISP_url, эталон из правовой
 * системы по document_url или со страницы сайта по target_url,
 * сравнение.
 */
final class LegalActOfflineUpdateLinkDocFactory implements ScenarioFactoryInterface
{
    /**
     * Фабрика провайдеров B и B′.
     * @var FilesProviderFactory
     */
    private FilesProviderFactory $filesProviderFactory;

    /**
     * Фабрика провайдеров правовых систем.
     * @var LegalSystemProviderFactory
     */
    private LegalSystemProviderFactory $legalSystemProviderFactory;

    /**
     * Читатель текста из файлов.
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Извлекатель дат.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param FilesProviderFactory       $filesProviderFactory       Провайдеры B и B′.
     * @param LegalSystemProviderFactory $legalSystemProviderFactory Провайдеры C.
     * @param FileTextReader             $fileTextReader             Читатель текста.
     * @param DateExtractor              $dateExtractor              Извлекатель дат.
     */
    public function __construct(
        FilesProviderFactory $filesProviderFactory,
        LegalSystemProviderFactory $legalSystemProviderFactory,
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor
    ) {
        $this->filesProviderFactory = $filesProviderFactory;
        $this->legalSystemProviderFactory = $legalSystemProviderFactory;
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Создаёт парсер сценария.
     *
     * @param array $documentConfig Конфиг документа из JSON.
     * @return ParserInterface
     */
    public function create(array $documentConfig = []): ParserInterface
    {
        return new LegalActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    $this->dateExtractor
                ),
                new EtalonChoiceProvider(
                    new LegalSystemValueProvider($this->legalSystemProviderFactory->createDateProvider()),
                    new PageValueProvider($this->filesProviderFactory->createRemote())
                ),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }
}
