<?php

namespace GispScraper\relevance\scenarios\other_act_offline_update_link_doc;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use GispScraper\relevance\scenarios\FileValueProvider;
use GispScraper\relevance\scenarios\PageValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Фабрика сценария other_act_offline_update_Link_DOC.
 *
 * Собирает B′ + B + D: файл по GISP_url, файл с целевой страницы,
 * сравнение значений.
 */
final class OtherActOfflineUpdateLinkDocFactory implements ScenarioFactoryInterface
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
        return new OtherActOfflineUpdateLinkDocParser(
            new ScenarioFlow(
                new FileValueProvider(
                    $this->filesProviderFactory->createDirect(),
                    $this->dateExtractor
                ),
                new PageValueProvider($this->filesProviderFactory->createRemote()),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }
}
