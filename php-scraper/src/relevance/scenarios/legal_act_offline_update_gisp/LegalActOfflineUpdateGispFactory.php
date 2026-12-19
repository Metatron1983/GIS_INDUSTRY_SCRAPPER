<?php

namespace GispScraper\relevance\scenarios\legal_act_offline_update_gisp;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\infrastructure\LegalSystemProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use GispScraper\relevance\scenarios\CardValueProvider;
use GispScraper\relevance\scenarios\LegalSystemValueProvider;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Фабрика сценария legal_act_offline_update_GISP.
 *
 * Собирает A + C + D: дата из файла ГИСП, дата из правовой системы
 * по params.document_url, сравнение.
 */
final class LegalActOfflineUpdateGispFactory implements ScenarioFactoryInterface
{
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
     * @param LegalSystemProviderFactory $legalSystemProviderFactory Провайдеры C.
     * @param FileTextReader             $fileTextReader             Читатель текста.
     * @param DateExtractor              $dateExtractor              Извлекатель дат.
     */
    public function __construct(
        LegalSystemProviderFactory $legalSystemProviderFactory,
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor
    ) {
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
        return new LegalActOfflineUpdateGispParser(
            new ScenarioFlow(
                new CardValueProvider($this->dateExtractor),
                new LegalSystemValueProvider($this->legalSystemProviderFactory->createDateProvider()),
                new RelevanceResultBuilder(),
                $this->fileTextReader,
                $this->dateExtractor,
            )
        );
    }
}
