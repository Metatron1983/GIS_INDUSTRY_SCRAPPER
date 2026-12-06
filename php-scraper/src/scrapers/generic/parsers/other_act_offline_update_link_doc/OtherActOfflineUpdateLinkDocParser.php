<?php

namespace GispScraper\scrapers\generic\parsers\other_act_offline_update_link_doc;

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\services\DirectFileDateProvider;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\RemoteFilesDateProvider;

/**
 * @file
 * Оркестратор сценария other_act_offline_update_Link_DOC.
 *
 * Сценарий: в карточке ГИСП документ оформлен прямой ссылкой на файл
 * (PDF, DOCX и т.п.) на внешнем сайте, не в хранилище ГИСП, не на ФРП
 * и не в правовой системе. Документ относится к категории «other_act»:
 * это не законодательный акт. Актуальность файла неизвестна.
 *
 * Парсер — тонкий оркестратор, комбинирующий готовые компоненты:
 *
 *   - DirectFileDateProvider (B′, resolveGispFile) — скачивает файл
 *     по GISP_url, извлекает дату, кладёт файл в папку меры и
 *     дописывает сведения в documents. Если дату извлечь не удалось,
 *     берётся params.current_doc_date;
 *   - RemoteFilesDateProvider (B, resolveFromOtherSite) — загружает
 *     целевую страницу (params.target_url, иначе сам GISP_url),
 *     собирает файлы по params.target_words, скачивает их, выбирает
 *     файл с максимальной датой, кладёт его в папку меры с префиксом
 *     current_ и регистрирует в other_sites_documents;
 *   - RelevanceResultBuilder (D) — сравнение дат и сборка DTO.
 *
 * Правовая система в этом сценарии не используется: эталон берётся
 * только со страницы внешнего сайта. Сравнение содержимого тоже не
 * выполняется: если дату не удалось получить с целевой страницы,
 * документ помечается ошибкой (09_СЦЕНАРИИ, сценарий 11, п. 5.8).
 *
 * Любая ошибка превращается в DTO со статусом STATUS_ERROR; наружу
 * исключения не выбрасываются (контракт ParserInterface).
 */
final class OtherActOfflineUpdateLinkDocParser implements ParserInterface
{
    /**
     * Приставка к имени файла, скачанного с целевой страницы.
     *
     * Файл кладётся в ту же папку меры, где уже лежит файл по GISP_url.
     * Без приставки имя совпало бы, и файл ГИСП-стороны был бы затёрт.
     */
    private const TARGET_FILE_PREFIX = 'current_';

    /**
     * Поставщик файла и даты по прямой ссылке (подмодель B′).
     * @var DirectFileDateProvider
     */
    private DirectFileDateProvider $directFileDateProvider;

    /**
     * Поставщик файла и даты с целевой страницы (подмодель B).
     * @var RemoteFilesDateProvider
     */
    private RemoteFilesDateProvider $remoteFilesDateProvider;

    /**
     * Извлекатель дат для разбора params.current_doc_date.
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Читатель текста из файлов (для передачи текста в LLM).
     * @var FileTextReader
     */
    private FileTextReader $fileTextReader;

    /**
     * Сборщик результата: сравнение дат и DTO.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Конструктор.
     *
     * @param DirectFileDateProvider  $directFileDateProvider  Поставщик файла и даты по прямой ссылке.
     * @param RemoteFilesDateProvider $remoteFilesDateProvider Поставщик файла и даты с целевой страницы.
     * @param DateExtractor           $dateExtractor           Извлекатель дат.
     * @param FileTextReader          $fileTextReader          Читатель текста из файлов.
     * @param RelevanceResultBuilder  $resultBuilder           Сборщик итогового DTO.
     */
    public function __construct(
        DirectFileDateProvider $directFileDateProvider,
        RemoteFilesDateProvider $remoteFilesDateProvider,
        DateExtractor $dateExtractor,
        FileTextReader $fileTextReader,
        RelevanceResultBuilder $resultBuilder
    ) {
        $this->directFileDateProvider = $directFileDateProvider;
        $this->remoteFilesDateProvider = $remoteFilesDateProvider;
        $this->dateExtractor = $dateExtractor;
        $this->fileTextReader = $fileTextReader;
        $this->resultBuilder = $resultBuilder;
    }

    /**
     * Обрабатывает один документ сценария other_act_offline_update_Link_DOC.
     *
     * Шаги:
     *   1. Скачать файл по GISP_url (B′) и получить дату; при неудаче —
     *      params.current_doc_date.
     *   2. Определить целевую страницу: params.target_url, иначе
     *      сам GISP_url.
     *   3. Скачать файлы со страницы (B), выбрать файл с максимальной
     *      датой; даты нет — ошибка.
     *   4. Сравнить две даты (D).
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
        $scenario = (string) ($documentConfig['scenario'] ?? 'other_act_offline_update_Link_DOC');
        $documentName = (string) ($cardDocument['document_name'] ?? '');
        $params = $documentConfig['params'] ?? [];

        // ШАГ 1. Файл по GISP_url и его дата (B′).
        $gispResult = $this->directFileDateProvider->resolveGispFile(
            $measureId,
            $documentConfig,
            $cardDocument,
            $gispUrl
        );

        if ($gispResult->errorComment !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $gispResult->errorComment
            );
        }

        $dateFromGisp = $gispResult->date;
        if ($dateFromGisp === null) {
            $dateFromGisp = $this->resolveCurrentDocDate($params['current_doc_date'] ?? null);
            if ($dateFromGisp !== null) {
                Logger::log(
                    "OtherActOfflineUpdateLinkDoc [{$measureId}]: дата файла по GISP_url "
                        . "взята из params.current_doc_date: {$dateFromGisp}"
                );
            }
        }

        if ($dateFromGisp === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата из файла по GISP_url не извлечена — сравнивать не с чем'
            );
        }

        // ШАГ 2. Целевая страница: params.target_url или сам GISP_url.
        $targetUrl = trim((string) ($params['target_url'] ?? ''));
        if ($targetUrl === '' || $targetUrl === 'GISP_url') {
            $targetUrl = $gispUrl;
        }

        if ($targetUrl === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Не задан params.target_url — страница с актуальной версией'
            );
        }

        // ШАГ 3. Файлы с целевой страницы и дата эталона (B).
        $fileNameBase = self::TARGET_FILE_PREFIX
            . ($documentName !== '' ? $documentName : 'document');

        $remoteResult = $this->remoteFilesDateProvider->resolveFromOtherSite(
            $measureId,
            $documentConfig,
            $cardDocument,
            $targetUrl,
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

        if ($remoteResult->date === null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Дата с целевой страницы не получена — сравнивать не с чем'
            );
        }

        // ШАГ 4. Сравнение двух значений (D). Если типы разные (дата и
        // номер редакции), пробуем сравнить редакции: они есть в обоих
        // файлах, просто у одной стороны дата оказалась «сильнее».
        $leftValue = $dateFromGisp;
        $rightValue = (string) $remoteResult->date;

        if (DocumentValueResolver::type($leftValue) !== DocumentValueResolver::type($rightValue)) {
            $leftEdition = $this->editionFromFile((string) $gispResult->filePath);
            $rightEdition = $this->editionFromFile((string) $remoteResult->filePath);

            if ($leftEdition !== null && $rightEdition !== null) {
                $leftValue = $leftEdition;
                $rightValue = $rightEdition;
            }
        }

        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $leftValue,
            $rightValue,
            $remoteResult->filePath,
            $this->readText((string) $remoteResult->filePath)
        );
    }

    /**
     * Извлекает номер редакции из файла (даже если дата в тексте есть).
     *
     * Нужен, когда у одной стороны значение — дата, у другой — номер
     * редакции: сравнивать можно только однотипное, поэтому из обоих
     * файлов берётся номер редакции.
     *
     * @param string $filePath Путь к файлу.
     * @return string|null Номер редакции или null.
     */
    private function editionFromFile(string $filePath): ?string
    {
        if ($filePath === '' || !is_file($filePath)) {
            return null;
        }

        $text = $this->fileTextReader->extract($filePath);
        $version = $this->dateExtractor->getVersion($text);

        if ($version === null || !DocumentValueResolver::isEditionLike($version)) {
            return null;
        }

        return rtrim(str_replace(',', '.', $version), '.');
    }

    /**
     * Разбирает значение params.current_doc_date.
     *
     * Значение считается не заданным, если оно отсутствует, равно
     * false, пустое или равно строке FALSE (регистр не важен). Заданная
     * дата нормализуется в формат Y-m-d.
     *
     * @param mixed $value Значение params.current_doc_date из JSON.
     * @return string|null Дата в формате Y-m-d или null.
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
                "OtherActOfflineUpdateLinkDoc: не удалось разобрать params.current_doc_date: '{$raw}'"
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
