<?php

namespace GispScraper\relevance\dto;

/**
 * @file
 * DTO результата получения даты из файлов, скачанных с внешнего
 * сайта.
 *
 * Возвращается провайдером RemoteFilesDateProvider после того, как
 * он загрузил страницу, собрал ссылки на файлы, скачал их,
 * извлёк даты и выбрал файл с максимальной датой, положил его в
 * storage/documents/<measure_id>/ и зарегистрировал в таблице
 * documents.
 *
 * Возвращается также подмоделью B′ (DirectFileDateProvider), которая
 * обходится без страницы: скачивает файл по прямой ссылке. Режим
 * resolveGispFile() пишет сведения в documents, resolveFromOtherSite() —
 * в other_sites_documents.
 *
 * Содержит либо дату и сопутствующие данные (filePath, savedFilename,
 * sourceUrl), либо только текст ошибки (errorComment непустой,
 * остальные null).
 *
 * Не содержит бизнес-логики: только данные. Используется
 * оркестраторами offline_update-сценариев через композицию — тем же
 * способом, что и LegalSystemDateResult для правовой системы.
 */

/**
 * Класс RemoteFilesDateResult — результат получения даты из файлов
 * с внешнего сайта.
 */
final class RemoteFilesDateResult
{
    /**
     * Конструктор.
     *
     * @param string|null $date          Дата выбранного файла в формате Y-m-d или null.
     * @param string|null $filePath      Путь к сохранённому файлу в storage/documents/<measure_id>/ или null.
     * @param string|null $savedFilename Человекочитаемое имя файла в папке меры или null.
     * @param string|null $sourceUrl     URL, с которого скачан выбранный файл, или null.
     * @param string|null $errorComment  Причина ошибки, если дата не получена; null при успехе.
     */
    public function __construct(
        public readonly ?string $date,
        public readonly ?string $filePath,
        public readonly ?string $savedFilename,
        public readonly ?string $sourceUrl,
        public readonly ?string $errorComment,
    ) {}
}
