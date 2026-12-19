<?php

namespace GispScraper\relevance\scenarios\frp_offline_update_gisp;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use GispScraper\relevance\scenarios\CardValueProvider;
use GispScraper\relevance\scenarios\DirectSiteValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Фабрика сценария FRP_offline_update_GISP.
 *
 * Собирает A + B′ + D: дата из файла ГИСП, дата из файла по прямой
 * ссылке official_url, сравнение.
 */
final class FrpOfflineUpdateGispFactory implements ScenarioFactoryInterface
{
    /**
     * Фабрика провайдеров B и B′.
     * @var FilesProviderFactory
     */
    private FilesProviderFactory $filesProviderFactory;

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
     * @param FilesProviderFactory $filesProviderFactory Провайдеры B и B′.
     * @param FileTextReader       $fileTextReader       Читатель текста.
     * @param DateExtractor        $dateExtractor        Извлекатель дат.
     */
    public function __construct(
        FilesProviderFactory $filesProviderFactory,
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor
    ) {
        $this->filesProviderFactory = $filesProviderFactory;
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
        return new FRPOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->dateExtractor),
                new DirectSiteValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    'official_url',
                    'frp_'
                ),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }
}
