<?php

namespace GispScraper\relevance\scenarios\frp_online_update;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;

/**
 * @file
 * Фабрика сценария FRP_online_update.
 *
 * Собирает FRPOnlineUpdateParser: файл уже скачан модулем gisp,
 * парсеру нужны только чтение текста и извлечение дат.
 */
final class FrpOnlineUpdateFactory implements ScenarioFactoryInterface
{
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
     * @param FileTextReaderInterface $fileTextReader Читатель текста.
     * @param DateExtractor  $dateExtractor  Извлекатель дат.
     */
    public function __construct(
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor
    ) {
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
        return new FRPOnlineUpdateParser(
            $this->fileTextReader,
            $this->dateExtractor
        );
    }
}
