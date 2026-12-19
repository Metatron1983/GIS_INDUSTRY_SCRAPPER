<?php

namespace GispScraper\relevance\scenarios\other_act_offline_update_gisp;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\infrastructure\FilesProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use GispScraper\relevance\services\DocumentsContentComparator;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Фабрика сценария other_act_offline_update_GISP.
 *
 * Собирает A + B (режим resolveFromOtherSite) + сравнение содержимого
 * + D. Оркестратор сам решает, сравнивать даты или содержимое.
 */
final class OtherActOfflineUpdateGispFactory implements ScenarioFactoryInterface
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
        return new OtherActOfflineUpdateGispParser(
            new ExtractedDateProvider(),
            $this->filesProviderFactory->createRemote(),
            new DocumentsContentComparator($this->fileTextReader),
            new RelevanceResultBuilder(),
            $this->fileTextReader,
            $this->dateExtractor,
        );
    }
}
