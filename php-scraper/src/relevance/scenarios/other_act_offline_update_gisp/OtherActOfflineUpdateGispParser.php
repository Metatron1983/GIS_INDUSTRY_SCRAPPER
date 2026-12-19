<?php

namespace GispScraper\relevance\scenarios\other_act_offline_update_gisp;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\DocumentsContentComparatorInterface;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\ExtractedDateProvider;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\RemoteFilesDateProvider;

/**
 * @file
 * Оркестратор сценария other_act_offline_update_GISP.
 *
 * Сценарий: документ размещён в хранилище ГИСП, его актуальность
 * неизвестна, а официальная копия (первоисточник) — на сайте
 * ведомства, фонда или иной организации. В params обязательна ссылка
 * на страницу первоисточника (official_url).
 *
 * Парсер — тонкий оркестратор, собирающий готовые компоненты:
 *
 *   - ExtractedDateProvider (A) — дата файла ГИСП: файл скачан
 *     модулем gisp, дата извлечена DateExtractorService и лежит
 *     в cardDocument['extracted_date'];
 *   - RemoteFilesDateProvider в режиме resolveFromOtherSite() (B) —
 *     скачивает файл с сайта первоисточника, выбирает самый свежий,
 *     кладёт его в папку меры и регистрирует в other_sites_documents;
 *     таблицу documents не трогает;
 *   - DocumentsContentComparator — сравнение содержимого, когда дат
 *     для сравнения не хватает;
 *   - RelevanceResultBuilder (D) — сборка итогового DTO: по датам
 *     или по совпадению содержимого.
 *
 * Порядок работы:
 *   1. Взять дату из файла ГИСП (A).
 *   2. Если она не извлечена — взять params.current_doc_date, если он
 *      задан и не равен false. Подстановка живёт в оркестраторе:
 *      ExtractedDateProvider остаётся простым поставщиком значения.
 *   3. Получить файл с сайта первоисточника (B). Если страница не
 *      загрузилась, ссылки не найдены или файлы не скачались — ошибка.
 *   4. Если обе даты известны — сравнить даты (D).
 *   5. Иначе — сравнить содержимое файла ГИСП и файла с сайта:
 *      оба с текстовым слоем — точное сравнение текста, хотя бы один
 *      скан — порог схожести девяносто процентов.
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 *
 * @todo Приведение к ScenarioFlow (сравнение даты или содержимого) —
 *       отдельный шаг. Сейчас оркестратор собирает подмодели напрямую
 *       и выбивается из слоя сценариев.
 */
final class OtherActOfflineUpdateGispParser implements ParserInterface
{
    /**
     * Приставка к имени файла с сайта первоисточника.
     *
     * Файл кладётся в ту же папку меры, где уже лежит файл ГИСП.
     * Без приставки имя совпало бы (оба имени строятся из названия
     * документа карточки), и файл ГИСП был бы затёрт.
     */
    private const OFFICIAL_FILE_PREFIX = 'official_';

    /**
     * Поставщик даты из уже скачанного файла (cardDocument).
     * @var ExtractedDateProvider
     */
    private ExtractedDateProvider $extractedDateProvider;

    /**
     * Поставщик даты и файла с сайта первоисточника.
     * @var RemoteFilesDateProvider
     */
    private RemoteFilesDateProvider $remoteFilesDateProvider;

    /**
     * Сравнение содержимого документов.
     * @var DocumentsContentComparator
     */
    private DocumentsContentComparatorInterface $contentComparator;

    /**
     * Сборщик результата: сравнение дат или содержимого + DTO.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Читатель текста из файлов (для передачи текста в LLM).
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Извлекатель дат (нормализация current_doc_date).
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param ExtractedDateProvider     $extractedDateProvider     Поставщик даты файла ГИСП.
     * @param RemoteFilesDateProvider   $remoteFilesDateProvider   Поставщик файла и даты с сайта.
     * @param DocumentsContentComparatorInterface $contentComparator        Сравнение содержимого.
     * @param RelevanceResultBuilder    $resultBuilder             Сборщик итогового DTO.
     * @param FileTextReader            $fileTextReader            Читатель текста из файлов.
     * @param DateExtractor             $dateExtractor             Извлекатель дат.
     */
    public function __construct(
        ExtractedDateProvider $extractedDateProvider,
        RemoteFilesDateProvider $remoteFilesDateProvider,
        DocumentsContentComparatorInterface $contentComparator,
        RelevanceResultBuilder $resultBuilder,
        FileTextReaderInterface $fileTextReader,
        DateExtractor $dateExtractor
    ) {
        $this->extractedDateProvider = $extractedDateProvider;
        $this->remoteFilesDateProvider = $remoteFilesDateProvider;
        $this->contentComparator = $contentComparator;
        $this->resultBuilder = $resultBuilder;
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Обрабатывает один документ сценария other_act_offline_update_GISP.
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
        $scenario = (string) ($documentConfig['scenario'] ?? 'other_act_offline_update_GISP');
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $params = $documentConfig['params'] ?? [];

        // ШАГ 1. Дата файла ГИСП (A).
        $dateFromGisp = $this->extractedDateProvider->resolve($cardDocument);

        // ШАГ 2. Подстановка current_doc_date, если дата файла ГИСП
        // не извлечена. Живёт в оркестраторе: A остаётся простым
        // поставщиком значения из cardDocument.
        if ($dateFromGisp === null) {
            $dateFromGisp = $this->resolveCurrentDocDate($params['current_doc_date'] ?? null);
            if ($dateFromGisp !== null) {
                Logger::log(
                    "OtherActOfflineUpdateGisp [{$measureId}]: дата файла ГИСП взята "
                        . "из params.current_doc_date: {$dateFromGisp}"
                );
            }
        }

        // ШАГ 3. Файл с сайта первоисточника (B).
        $officialUrl = (string) ($params['official_url'] ?? '');
        if ($officialUrl === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан params.official_url — ссылка на страницу первоисточника'
            );
        }

        $fileNameBase = self::OFFICIAL_FILE_PREFIX
            . ($documentName !== '' ? $documentName : 'document');

        $remoteResult = $this->remoteFilesDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $officialUrl,
            $fileNameBase
        );

        if ($remoteResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $remoteResult->errorComment
            );
        }

        // ШАГ 4. Обе даты известны — сравниваем даты (D).
        if ($dateFromGisp !== null && $remoteResult->date !== null) {
            return $this->resultBuilder->build(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $dateFromGisp,
                $remoteResult->date,
                $remoteResult->sourceUrl,
                $this->readText((string) $remoteResult->filePath)
            );
        }

        // ШАГ 5. Дат не хватает — сравниваем содержимое документов.
        $gispFilePath = (string) ($cardDocument['file_path'] ?? '');
        if ($gispFilePath === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Файл документа ГИСП не скачан — сравнивать содержимое не с чем'
            );
        }

        $otherSiteFilePath = (string) ($remoteResult->filePath ?? '');
        if ($otherSiteFilePath === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Файл с сайта первоисточника не скачан — сравнивать содержимое не с чем'
            );
        }

        $comparison = $this->contentComparator->compare($gispFilePath, $otherSiteFilePath);
        if ($comparison->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $comparison->errorComment
            );
        }

        return $this->resultBuilder->buildByContent(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $dateFromGisp,
            $remoteResult->date,
            $comparison->matched,
            $comparison->similarity,
            $comparison->mode,
            $remoteResult->sourceUrl,
            $comparison->otherSiteText
        );
    }

    /**
     * Разбирает значение params.current_doc_date.
     *
     * Значение считается не заданным, если оно отсутствует, равно
     * false, пустое или равно строке FALSE (регистр не важен) — так
     * описано в сценарии. Заданная дата нормализуется в формат
     * Y-m-d: в JSON даты пишутся как дд.мм.гггг.
     *
     * @param mixed $value Значение params.current_doc_date из JSON.
     * @return string|null Дата в формате Y-m-d или null, если не задана либо не разобрана.
     */
    private function resolveCurrentDocDate(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || strtoupper($raw) === 'FALSE') {
            return null;
        }

        $date = $this->dateExtractor->extractFromText($raw);
        if ($date === null) {
            Logger::log(
                "OtherActOfflineUpdateGisp: не удалось разобрать params.current_doc_date: '{$raw}'"
            );
        }

        return $date;
    }

    /**
     * Читает текст файла для последующей передачи в LLM.
     *
     * Ошибка чтения не прерывает проверку: текст — данные для
     * следующего этапа, а не причина менять статус документа.
     *
     * @param string $filePath Путь к файлу.
     * @return string|null Текст файла или null, если файла нет или текст пуст.
     */
    private function readText(string $filePath): ?string
    {
        if ($filePath === '' || !is_file($filePath)) {
            return null;
        }

        $text = $this->fileTextReader->extract($filePath);

        return $text === '' ? null : $text;
    }
}
