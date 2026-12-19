<?php

namespace GispScraper\relevance\services;

use GispScraper\helpers\Logger;
use GispScraper\helpers\UrlNormalizer;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use GispScraper\relevance\ScenarioMatcher;
use InvalidArgumentException;
use Throwable;

/**
 * @file
 * Обработка одного документа проверки актуальности.
 *
 * Решает, что делать с документом: пропустить untraceable_DOC,
 * отложить backlog_scenario_DOC или проверить обычный документ:
 * сверить с карточкой, получить парсер, сохранить результат и текст,
 * собрать ошибки.
 */
final class RelevanceDocumentProcessor
{
    /**
     * Имя сценария «неотслеживаемый документ».
     */
    private const SCENARIO_UNTRACEABLE = 'untraceable_DOC';

    /**
     * Имя сценария «отложенный документ».
     */
    private const SCENARIO_BACKLOG = 'backlog_scenario_DOC';

    /**
     * Матчер сценариев.
     * @var ScenarioMatcher
     */
    private ScenarioMatcher $scenarioMatcher;

    /**
     * Фабрика парсеров.
     * @var ParserFactoryInterface
     */
    private ParserFactoryInterface $parserFactory;

    /**
     * Репозиторий document_relevance.
     * @var DocumentRelevanceRepository
     */
    private DocumentRelevanceRepository $relevanceRepository;

    /**
     * Репозиторий measure_texts.
     * @var MeasureTextRepository
     */
    private MeasureTextRepository $textRepository;

    /**
     * Нормализатор URL.
     * @var UrlNormalizer
     */
    private UrlNormalizer $urlNormalizer;

    /**
     * Конструктор.
     *
     * @param ScenarioMatcher             $scenarioMatcher     Матчер сценариев.
     * @param ParserFactoryInterface      $parserFactory       Фабрика парсеров.
     * @param DocumentRelevanceRepository $relevanceRepository Репозиторий document_relevance.
     * @param MeasureTextRepository       $textRepository      Репозиторий measure_texts.
     * @param UrlNormalizer               $urlNormalizer       Нормализатор URL.
     */
    public function __construct(
        ScenarioMatcher $scenarioMatcher,
        ParserFactoryInterface $parserFactory,
        DocumentRelevanceRepository $relevanceRepository,
        MeasureTextRepository $textRepository,
        UrlNormalizer $urlNormalizer
    ) {
        $this->scenarioMatcher = $scenarioMatcher;
        $this->parserFactory = $parserFactory;
        $this->relevanceRepository = $relevanceRepository;
        $this->textRepository = $textRepository;
        $this->urlNormalizer = $urlNormalizer;
    }

    /**
     * Обрабатывает один документ из JSON.
     *
     * @param string $measureId               ID меры.
     * @param array  $documentConfig          Конфиг документа из JSON.
     * @param array  $normalizedCardDocuments Документы карточки ГИСП
     *                                        с нормализованными URL в качестве ключей.
     * @return array{
     *     skipped: bool,
     *     backlog?: bool,
     *     status: ?string,
     *     text: ?string,
     *     exceptions: string[]
     * }
     */
    public function process(string $measureId, array $documentConfig, array $normalizedCardDocuments): array
    {
        $scenario = $documentConfig['scenario'] ?? '';

        if ($scenario === self::SCENARIO_UNTRACEABLE) {
            return [
                'skipped' => true,
                'status' => null,
                'text' => null,
                'exceptions' => [],
            ];
        }

        if ($scenario === self::SCENARIO_BACKLOG) {
            return [
                'skipped' => false,
                'backlog' => true,
                'status' => null,
                'text' => null,
                'exceptions' => [],
            ];
        }

        return $this->processRegularDocument($measureId, $documentConfig, $normalizedCardDocuments);
    }

    /**
     * Обрабатывает обычный документ (не untraceable): сверяет с карточкой,
     * получает парсер, вызывает его, сохраняет результат в БД и текст
     * в measure_texts (если статус «актуален»).
     *
     * @param string $measureId               ID меры.
     * @param array  $documentConfig          Конфиг документа из JSON.
     * @param array  $normalizedCardDocuments Документы карточки ГИСП
     *                                        с нормализованными URL в качестве ключей.
     * @return array{
     *     skipped: bool,
     *     status: ?string,
     *     text: ?string,
     *     exceptions: string[]
     * }
     */
    private function processRegularDocument(string $measureId, array $documentConfig, array $normalizedCardDocuments): array
    {
        $gispUrl = $documentConfig['GISP_url'] ?? '';
        $scenario = $documentConfig['scenario'] ?? '';
        $normalizedGispUrl = $this->urlNormalizer->normalize($gispUrl);

        if ($normalizedGispUrl === '' || !isset($normalizedCardDocuments[$normalizedGispUrl])) {
            return [
                'skipped' => false,
                'status' => null,
                'text' => null,
                'exceptions' => ["Документ {$gispUrl} есть в JSON, но отсутствует в карточке ГИСП"],
            ];
        }

        $cardDocument = $normalizedCardDocuments[$normalizedGispUrl];

        $documentConfig['_region'] = $this->scenarioMatcher->getRegion($measureId) ?? '';

        try {
            $parser = $this->parserFactory->create($scenario, $documentConfig);
        } catch (InvalidArgumentException $e) {
            return [
                'skipped' => false,
                'status' => null,
                'text' => null,
                'exceptions' => ["Сценарий '{$scenario}' не поддерживается для документа {$gispUrl}"],
            ];
        }

        try {
            $result = $parser->parse($measureId, $documentConfig, $cardDocument);
        } catch (Throwable $e) {
            Logger::log(
                "RelevanceChecker: ошибка парсера для measure_id={$measureId}, "
                    . "url={$gispUrl}: " . $e->getMessage()
            );
            return [
                'skipped' => false,
                'status' => null,
                'text' => null,
                'exceptions' => ["Ошибка парсера для документа {$gispUrl}: " . $e->getMessage()],
            ];
        }

        try {
            $this->relevanceRepository->save($result);
            Logger::log(sprintf(
                'Relevance [%s] %s: document_relevance сохранён (scenario=%s, status=%s, date_from_target=%s)',
                $measureId,
                $result->documentName,
                $result->scenario,
                $result->status,
                $result->dateFromTarget ?? 'null'
            ));
        } catch (Throwable $e) {
            Logger::log(
                "RelevanceChecker: ошибка сохранения document_relevance "
                    . "для measure_id={$measureId}, url={$gispUrl}: " . $e->getMessage()
            );
            return [
                'skipped' => false,
                'status' => null,
                'text' => null,
                'exceptions' => ["Ошибка сохранения результата для документа {$gispUrl}"],
            ];
        }

        $text = null;
        $exceptions = [];
        if (
            $result->status === DocumentRelevanceResult::STATUS_ACTUAL
            && $result->textContent !== null
            && $result->textContent !== ''
        ) {
            try {
                $this->textRepository->save($measureId, $result->sourceUrl ?? $gispUrl, $result->textContent);
                $text = $result->textContent;
                Logger::log(sprintf(
                    'Relevance [%s] %s: measure_texts сохранён (text_len=%d)',
                    $measureId,
                    $result->documentName,
                    mb_strlen($result->textContent)
                ));
            } catch (Throwable $e) {
                Logger::log(
                    "RelevanceChecker: ошибка сохранения measure_texts "
                        . "для measure_id={$measureId}, url={$gispUrl}: " . $e->getMessage()
                );
                return [
                    'skipped' => false,
                    'status' => null,
                    'text' => null,
                    'exceptions' => ["Ошибка сохранения текста для документа {$gispUrl}"],
                ];
            }
        } elseif ($result->status === DocumentRelevanceResult::STATUS_ACTUAL) {
            $exceptions[] = sprintf(
                "Документ %s: статус «актуален», но текст не извлечён",
                $result->documentName
            );
            Logger::log(sprintf(
                'Relevance [%s] %s: статус «актуален», но текст не извлечён',
                $measureId,
                $result->documentName
            ));
        }

        return [
            'skipped' => false,
            'status' => $result->status,
            'text' => $text,
            'exceptions' => $exceptions,
        ];
    }
}
