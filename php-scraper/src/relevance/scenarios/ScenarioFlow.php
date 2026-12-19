<?php

namespace GispScraper\relevance\scenarios;

use GispScraper\core\DateExtractor;
use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\RelevanceResultBuilder;

/**
 * @file
 * Общий поток сценария проверки актуальности.
 *
 * Один раз написанный порядок шагов, одинаковый для всех сценариев:
 * получить значение источника, получить значение эталона, сравнить,
 * собрать результат. Сценарий передаёт двух поставщиков значений и
 * сборщик результата; сам поток не знает ни про ГИСП, ни про
 * правовые системы, ни про сайты.
 *
 * Если типы значений разные (у одной стороны дата, у другой номер
 * редакции), поток пробует сравнить редакции: они могут быть в обоих
 * файлах, просто одна сторона отдала дату. Для этого нужен
 * DateExtractor; без него сравнение вернёт «сравнить нечем».
 *
 * Ошибка любой стороны превращается в результат со статусом
 * «ошибка»; наружу исключения не выбрасываются.
 */
final class ScenarioFlow
{
    /**
     * Поставщик значения источника (файл ГИСП).
     * @var ValueProviderInterface
     */
    private ValueProviderInterface $sourceProvider;

    /**
     * Поставщик значения эталона (правовая система или сайт).
     * @var ValueProviderInterface
     */
    private ValueProviderInterface $targetProvider;

    /**
     * Сборщик итогового результата.
     * @var RelevanceResultBuilder
     */
    private RelevanceResultBuilder $resultBuilder;

    /**
     * Читатель текста эталонного файла для LLM.
     * @var FileTextReader
     */
    private FileTextReaderInterface $fileTextReader;

    /**
     * Извлекатель дат и версий для сравнения редакций.
     * @var DateExtractor|null
     */
    private ?DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param ValueProviderInterface $sourceProvider Поставщик значения источника.
     * @param ValueProviderInterface $targetProvider Поставщик значения эталона.
     * @param RelevanceResultBuilder $resultBuilder  Сборщик результата.
     * @param FileTextReader         $fileTextReader Читатель текста.
     * @param DateExtractor|null     $dateExtractor  Извлекатель дат для сравнения редакций.
     */
    public function __construct(
        ValueProviderInterface $sourceProvider,
        ValueProviderInterface $targetProvider,
        RelevanceResultBuilder $resultBuilder,
        FileTextReaderInterface $fileTextReader,
        ?DateExtractor $dateExtractor = null
    ) {
        $this->sourceProvider = $sourceProvider;
        $this->targetProvider = $targetProvider;
        $this->resultBuilder = $resultBuilder;
        $this->fileTextReader = $fileTextReader;
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Выполняет проверку документа.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return DocumentRelevanceResult Результат проверки.
     */
    public function run(string $measureId, array $documentConfig, array $cardDocument): DocumentRelevanceResult
    {
        $scenario = (string) ($documentConfig['scenario'] ?? '');
        $gispUrl = (string) ($documentConfig['GISP_url'] ?? '');
        $documentName = (string) ($cardDocument['document_name'] ?? '');

        $source = $this->sourceProvider->provide($measureId, $documentConfig, $cardDocument);
        if (($source['error'] ?? null) !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                (string) $source['error']
            );
        }

        $target = $this->targetProvider->provide($measureId, $documentConfig, $cardDocument);
        if (($target['error'] ?? null) !== null) {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                (string) $target['error']
            );
        }

        $left = (string) ($source['value'] ?? '');
        $right = (string) ($target['value'] ?? '');

        if ($left === '' || $right === '') {
            return $this->resultBuilder->buildError(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                'Значение документа не определено — сравнивать нечем'
            );
        }

        if (
            $this->dateExtractor !== null
            && DocumentValueResolver::type($left) !== DocumentValueResolver::type($right)
        ) {
            $leftEdition = $this->editionFromFile((string) ($source['file_path'] ?? ''));
            $rightEdition = $this->editionFromFile((string) ($target['file_path'] ?? ''));

            if ($leftEdition !== null && $rightEdition !== null) {
                $left = $leftEdition;
                $right = $rightEdition;
            }
        }

        $text = $target['text'] ?? null;
        if ($text === null || $text === '') {
            $text = $this->readText((string) ($target['file_path'] ?? ''));
        }

        // Статус правовой системы сильнее сравнения: «утратил силу»,
        // «отменён», «недействующая редакция» — «не актуален», даты при
        // этом всё равно попадают в комментарий.
        if ((string) ($target['status'] ?? '') === DocumentRelevanceResult::STATUS_OUTDATED) {
            return $this->resultBuilder->buildWithStatus(
                $measureId,
                $documentName,
                $gispUrl,
                $scenario,
                $left,
                $right,
                DocumentRelevanceResult::STATUS_OUTDATED,
                (string) ($target['comment'] ?? 'Документ не действует'),
                $target['source_url'] ?? null,
                $text
            );
        }

        return $this->resultBuilder->build(
            $measureId,
            $documentName,
            $gispUrl,
            $scenario,
            $left,
            $right,
            $target['source_url'] ?? null,
            $text
        );
    }

    /**
     * Извлекает номер редакции из файла.
     *
     * @param string $filePath Путь к файлу.
     * @return string|null Номер редакции или null.
     */
    private function editionFromFile(string $filePath): ?string
    {
        if ($this->dateExtractor === null || $filePath === '' || !is_file($filePath)) {
            return null;
        }

        $version = $this->dateExtractor->getVersion($this->fileTextReader->extract($filePath));

        if ($version === null || !DocumentValueResolver::isEditionLike($version)) {
            return null;
        }

        return rtrim(str_replace(',', '.', $version), '.');
    }

    /**
     * Читает текст файла, если он есть.
     *
     * @param string $filePath Путь к файлу.
     * @return string|null Текст или null.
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
