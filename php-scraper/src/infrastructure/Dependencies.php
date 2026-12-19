<?php

namespace GispScraper\infrastructure;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\helpers\interfaces\DocumentValidatorInterface;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\FileNameSanitizer;
use GispScraper\helpers\selenium\DriverHolder;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\relevance\repositories\OtherSitesDocumentsRepository;
use GispScraper\scrapers\gisp\repositories\DocumentRepository;
use GuzzleHttp\Client;

/**
 * @file
 * Держатель зависимостей приложения.
 *
 * Один объект вместо длинного списка аргументов конструктора
 * ParserFactory: HTTP-клиент, скачивание, проверка файлов, чтение
 * текста, даты, оба Selenium (основной и гарантовский), репозитории,
 * пути и конфиги.
 *
 * Собирается один раз в bin/assemble.php и передаётся в фабрики.
 * Содержит только данные — никакой логики создания.
 */
final class Dependencies
{
    /**
     * Конструктор.
     *
     * @param Client                        $httpClient                  HTTP-клиент.
     * @param FileDownloader                $fileDownloader              Скачивание файлов.
     * @param DocumentValidatorInterface             $documentValidator           Проверка типа файла.
     * @param FileNameSanitizer             $fileNameSanitizer           Очистка имён файлов.
     * @param FileTextReader                $fileTextReader              Чтение текста.
     * @param DateExtractor                 $dateExtractor               Даты и версии.
     * @param DriverHolder                  $driverHolder                Основной Selenium.
     * @param PageLoader                    $pageLoader                  Основной загрузчик страниц.
     * @param DriverHolder                  $driverHolderGarant          Selenium для Гаранта.
     * @param PageLoader                    $pageLoaderGarant            Загрузчик для Гаранта.
     * @param DocumentRepository            $documentRepository          Репозиторий documents.
     * @param OtherSitesDocumentsRepository $otherSitesDocumentsRepository Репозиторий other_sites_documents.
     * @param string                        $documentsPath               Папка документов меры.
     * @param string                        $tempPath                    Временная папка.
     * @param int                           $folderPermissions           Права на папки.
     * @param array                         $config                      Полный конфиг приложения.
     */
    public function __construct(
        public readonly Client $httpClient,
        public readonly FileDownloader $fileDownloader,
        public readonly DocumentValidatorInterface $documentValidator,
        public readonly FileNameSanitizer $fileNameSanitizer,
        public readonly FileTextReaderInterface $fileTextReader,
        public readonly DateExtractor $dateExtractor,
        public readonly DriverHolder $driverHolder,
        public readonly PageLoader $pageLoader,
        public readonly DriverHolder $driverHolderGarant,
        public readonly PageLoader $pageLoaderGarant,
        public readonly DocumentRepository $documentRepository,
        public readonly OtherSitesDocumentsRepository $otherSitesDocumentsRepository,
        public readonly string $documentsPath,
        public readonly string $tempPath,
        public readonly int $folderPermissions,
        public readonly Config $config,
    ) {
    }

    /**
     * Конфиг правовой системы по имени (consultant, garant, kodeks, pravo).
     *
     * @param string $system Имя системы.
     * @return array
     */
    public function legalSystemConfig(string $system): array
    {
        $relevance = $this->config['relevance'] ?? [];

        return is_array($relevance[$system] ?? null) ? $relevance[$system] : [];
    }
}


