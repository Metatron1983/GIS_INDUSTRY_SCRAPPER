<?php

namespace GispScraper\infrastructure;

use GispScraper\relevance\services\DirectFileDateProvider;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\RemoteFilesDateProvider;
use GispScraper\relevance\services\WebPageFetcher;
use GispScraper\scrapers\legalreference\downloaders\FileNamer as LegalFileNamer;

/**
 * @file
 * Фабрика провайдеров файлов и значений (подмодели B и B′).
 *
 * Собирает B (файлы со страницы) и B′ (файл по прямой ссылке) из
 * держателя зависимостей. Диспетчер сценариев больше не создаёт их
 * сам — только просит у фабрики.
 */
final class FilesProviderFactory
{
    /**
     * Держатель зависимостей.
     * @var Dependencies
     */
    private Dependencies $deps;

    /**
     * Конструктор.
     *
     * @param Dependencies $deps Держатель зависимостей.
     */
    public function __construct(Dependencies $deps)
    {
        $this->deps = $deps;
    }

    /**
     * Создаёт B′ — файл по прямой ссылке.
     *
     * @return DirectFileDateProvider
     */
    public function createDirect(): DirectFileDateProvider
    {
        return new DirectFileDateProvider(
            $this->deps->fileDownloader,
            $this->createFileDateResolver(),
            $this->deps->documentValidator,
            new LegalFileNamer($this->deps->fileNameSanitizer),
            $this->deps->documentRepository,
            $this->deps->otherSitesDocumentsRepository,
            $this->deps->documentsPath,
            $this->deps->tempPath,
            $this->deps->folderPermissions,
        );
    }

    /**
     * Создаёт B — файлы со страницы сайта.
     *
     * @return RemoteFilesDateProvider
     */
    public function createRemote(): RemoteFilesDateProvider
    {
        return new RemoteFilesDateProvider(
            new WebPageFetcher($this->deps->httpClient, $this->deps->pageLoader),
            new FileLinkCollector($this->deps->dateExtractor),
            $this->deps->fileDownloader,
            $this->createFileDateResolver(),
            new LegalFileNamer($this->deps->fileNameSanitizer),
            $this->deps->documentRepository,
            $this->deps->otherSitesDocumentsRepository,
            $this->deps->documentValidator,
            $this->deps->documentsPath,
            $this->deps->tempPath,
            $this->deps->folderPermissions,
        );
    }

    /**
     * Создаёт извлекатель значений из файлов.
     *
     * @return FileDateResolver
     */
    private function createFileDateResolver(): FileDateResolver
    {
        return new FileDateResolver(
            $this->deps->fileTextReader,
            $this->deps->dateExtractor,
            new DocumentValueResolver($this->deps->dateExtractor)
        );
    }
}
