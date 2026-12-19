<?php

namespace GispScraper\relevance\interfaces;

use GispScraper\relevance\dto\DocumentsContentComparisonResult;

/**
 * @file
 * Контракт сравнения содержимого двух документов.
 */
interface DocumentsContentComparatorInterface
{
    /**
     * Сравнивает содержимое двух файлов.
     *
     * @param string $gispFilePath      Файл из ГИСП.
     * @param string $otherSiteFilePath Файл с внешнего сайта.
     * @return DocumentsContentComparisonResult
     */
    public function compare(string $gispFilePath, string $otherSiteFilePath): DocumentsContentComparisonResult;
}
