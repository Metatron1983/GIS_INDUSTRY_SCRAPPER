<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_link;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\RemoteFilesDateProvider;
use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_Link.
 *
 * Сценарий: НПА размещён на внешнем сайте (не в ГИСП, не в правовой
 * системе). GISP_url — страница с документом, params.document_url —
 * прямая ссылка на редакцию в правовой системе.
 *
 * Парсер — тонкий оркестратор, комбинирующий три общих компонента:
 *
 *   - RemoteFilesDateProvider — дата первичного источника: загружает
 *     страницу, собирает ссылки на файлы, скачивает, извлекает даты,
 *     выбирает максимальную, сохраняет в storage/documents/<measure_id>/
 *     и регистрирует в documents;
 *   - LegalSystemDateProvider — дата эталона из правовой системы
 *     по params.document_url (сам определяет систему: Консультант,
 *     Гарант, Кодекс, pravo);
 *   - RelevanceResultBuilder — сравнение двух дат и сборка DTO.
 *
 * Та же модель, что у LegalActOfflineUpdateGispParser (A + C + D).
 * Разница только в источнике даты первичного источника: у GISP —
 * ExtractedDateProvider (файл уже скачан gisp-модулем), у Link —
 * RemoteFilesDateProvider (файл скачивает сам парсер).
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 */
final class LegalActOfflineUpdateLinkParser implements ParserInterface
{
    /**
     * Поставщик даты из файлов на внешнем сайте.
     * @var RemoteFilesDateProvider
     */
    private RemoteFilesDateProvider $remoteFilesDateProvider;

    /**
     * Поставщик даты эталона из правовой системы.
     * @var LegalSystemDateProvider
     */
    private LegalSystemDateProvider $legalSystemDateProvider;

    /**
     * Сборщик результата: сравнение дат + DTO.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Конструктор.
     *
     * @param RemoteFilesDateProvider $remoteFilesDateProvider Поставщик даты первичного источника.
     * @param LegalSystemDateProvider $legalSystemDateProvider Поставщик даты эталона из правовой системы.
     * @param RelevanceResultBuilder  $resultBuilder           Сборщик итогового DTO.
     */
    public function __construct(
        RemoteFilesDateProvider $remoteFilesDateProvider,
        LegalSystemDateProvider $legalSystemDateProvider,
        RelevanceResultBuilder $resultBuilder
    ) {
        $this->remoteFilesDateProvider = $remoteFilesDateProvider;
        $this->legalSystemDateProvider = $legalSystemDateProvider;
        $this->resultBuilder = $resultBuilder;
    }

    /**
     * Обрабатывает один документ сценария legal_act_offline_update_Link.
     *
     * Шаги:
     *   1. Получить дату первичного источника с внешнего сайта
     *      (скачивание + выбор максимальной даты + запись в documents).
     *   2. Если дата не получена — ошибка.
     *   3. Получить дату эталона из правовой системы по params.document_url.
     *   4. Если дата эталона не получена — ошибка.
     *   5. Сравнить две даты и собрать DTO.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП
     *                               (ключи: document_name, full_title,
     *                               file_path, extracted_date).
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function parse(
        string $measureId,
        array $documentConfig,
        array $cardDocument
    ): DocumentRelevanceResult {
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        $scenario = (string) ($documentConfig['scenario'] ?? 'legal_act_offline_update_Link');
        $documentName = (string) ($cardDocument['document_name'] ?? '');

        // Адрес страницы со ссылками на файлы: params.target_url, если
        // он задан и не равен 'GISP_url', иначе сам GISP_url. Это
        // правило сценария, поэтому живёт в оркестраторе; подмодель B
        // получает готовый адрес и про имена параметров JSON не знает.
        $targetUrl = (string) ($documentConfig['params']['target_url'] ?? '');
        if ($targetUrl === '' || $targetUrl === 'GISP_url') {
            $targetUrl = $gispUrl;
        }

        // ШАГ 1. Дата первичного источника с внешнего сайта
        $remoteResult = $this->remoteFilesDateProvider->resolve(
            $measureId,
            $documentConfig,
            $cardDocument,
            $targetUrl
        );

        // ШАГ 2. Проверка ошибки
        if ($remoteResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $remoteResult->errorComment
            );
        }

        $dateFromGisp = $remoteResult->date;
        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата с внешнего сайта не получена'
            );
        }

        // ШАГ 3. Дата эталона из правовой системы
        $legalResult = $this->legalSystemDateProvider->resolve(
            $measureId,
            $documentConfig,
            $cardDocument
        );

        // ШАГ 4. Проверка ошибки получения эталона
        if ($legalResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $legalResult->errorComment
            );
        }

        // ШАГ 5. Статус детектора правовой системы сильнее дат:
        // утрата силы или отмена — итог «не актуален». Даты при этом
        // всё равно передаются в сборщик: он допишет их сравнение
        // в комментарий.
        if ($legalResult->status === DocumentRelevanceResult::STATUS_OUTDATED) {
            return $this->resultBuilder->buildWithStatus(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $dateFromGisp,
                $legalResult->date,
                DocumentRelevanceResult::STATUS_OUTDATED,
                $legalResult->comment ?? 'Документ не действует',
                $legalResult->sourceUrl,
                $legalResult->textContent
            );
        }

        // ШАГ 6. Дата эталона обязательна для сравнения.
        if ($legalResult->date === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата эталона из правовой системы не извлечена'
            );
        }

        // ШАГ 7. Сравнение и сборка DTO.
        // sourceUrl — URL правовой системы (эталон), как в сценарии 6.
        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $dateFromGisp,
            $legalResult->date,
            $legalResult->sourceUrl,
            $legalResult->textContent
        );
    }
}
