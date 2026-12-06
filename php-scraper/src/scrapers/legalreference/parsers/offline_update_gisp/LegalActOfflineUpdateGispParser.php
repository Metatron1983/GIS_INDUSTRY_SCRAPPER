<?php

namespace GispScraper\scrapers\legalreference\parsers\offline_update_gisp;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\scrapers\legalreference\services\LegalSystemDateProvider;

/**
 * @file
 * Оркестратор сценария legal_act_offline_update_GISP.
 *
 * Сценарий: НПА размещён в хранилище ГИСП, актуальность неизвестна.
 * Файл скачан в модуле scrapers/gisp (DownloaderOrchestrator),
 * дата извлечена DateExtractorService и сохранена в
 * documents.extracted_date. Путь и дата передаются в парсер через
 * $cardDocument (поля file_path и extracted_date).
 *
 * Парсер — тонкий оркестратор, комбинирующий три общих компонента:
 *
 *   - ExtractedDateProvider       — поставщик даты первичного
 *                                   источника (уже извлечена из
 *                                   скачанного файла, лежит в
 *                                   cardDocument['extracted_date']);
 *   - LegalSystemDateProvider     — поставщик даты эталона из
 *                                   правовой системы по
 *                                   params.document_url (сам
 *                                   определяет систему: Консультант,
 *                                   Гарант, Кодекс, pravo);
 *   - RelevanceResultBuilder      — сравнение двух дат и сборка DTO.
 *
 * Та же модель используется другими offline_update-сценариями:
 * меняется только источник даты первичного источника. Для
 * legal_act_offline_update_GISP это ExtractedDateProvider; для
 * legal_act_offline_update_Link — будущий провайдер, который сам
 * скачивает файлы с внешнего сайта и выбирает максимальную дату.
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 */
final class LegalActOfflineUpdateGispParser implements ParserInterface
{
    /**
     * Поставщик даты из уже скачанного файла (cardDocument).
     * @var ExtractedDateProvider
     */
    private ExtractedDateProvider $extractedDateProvider;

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
     * @param ExtractedDateProvider   $extractedDateProvider   Поставщик даты первичного источника.
     * @param LegalSystemDateProvider $legalSystemDateProvider Поставщик даты эталона из правовой системы.
     * @param RelevanceResultBuilder  $resultBuilder           Сборщик итогового DTO.
     */
    public function __construct(
        ExtractedDateProvider $extractedDateProvider,
        LegalSystemDateProvider $legalSystemDateProvider,
        RelevanceResultBuilder $resultBuilder
    ) {
        $this->extractedDateProvider = $extractedDateProvider;
        $this->legalSystemDateProvider = $legalSystemDateProvider;
        $this->resultBuilder = $resultBuilder;
    }

    /**
     * Обрабатывает один документ сценария legal_act_offline_update_GISP.
     *
     * Шаги:
     *   1. Получить дату первичного источника из cardDocument['extracted_date'].
     *   2. Если дата не извлечена — ошибка.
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
        $scenario = (string) ($documentConfig['scenario'] ?? 'legal_act_offline_update_GISP');
        $documentName = (string) ($cardDocument['document_name'] ?? '');

        // ШАГ 1. Дата первичного источника (из уже скачанного файла)
        $dateFromGisp = $this->extractedDateProvider->resolve($cardDocument);

        // ШАГ 2. Проверка
        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из ГИСП не извлечена (documents.extracted_date пуст)'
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
