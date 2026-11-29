<?php

namespace GispScraper\relevance;

use GispScraper\helpers\Logger;
use GispScraper\helpers\UrlNormalizer;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\dto\RelevanceCheckResult;
use GispScraper\relevance\interfaces\ParserFactoryInterface;
use GispScraper\relevance\repositories\DocumentRelevanceRepository;
use GispScraper\relevance\repositories\MeasureTextRepository;
use InvalidArgumentException;
use Throwable;

/**
 * @file
 * Оркестратор проверки актуальности документов одной меры.
 *
 * Получает ID меры и массив документов из карточки ГИСП, запрашивает
 * у ScenarioMatcher список документов из measure_scenarios.json,
 * сверяет эти два списка, для каждого документа подбирает парсер
 * через ParserFactoryInterface, вызывает его, сохраняет результаты
 * через репозитории и возвращает агрегированный итог.
 *
 * Класс не знает о конкретных реализациях парсеров — работает только
 * с интерфейсами. Не пишет SQL — использует репозитории. Не принимает
 * решения о записи ошибок в measure_errors — это делает MeasureProcessor.
 *
 * Нормализация URL вынесена в UrlNormalizer (helpers/).
 *
 * Каждый шаг алгоритма вынесен в отдельный приватный метод.
 *
 * Если парсер вернул статус «актуален», но текст не извлечён
 * (textContent = null или пустая строка), в exceptions добавляется
 * запись. Статус документа в document_relevance остаётся «актуален»
 * (дата из правовой системы уже извлечена), measure_texts не пишется,
 * в measure_errors попадает запись relevance_exception с причиной.
 */

/**
 * Класс RelevanceChecker — оркестратор проверки актуальности.
 */
final class RelevanceChecker
{
    /**
     * Имя сценария «неотслеживаемый документ». Документы с этим
     * сценарием пропускаются без обработки и без записи в БД.
     */
    private const SCENARIO_UNTRACEABLE = 'untraceable_DOC';

    /**
     * Имя сценария «отложенный документ». Документы с этим сценарием
     * пока не поддержаны скрапером: они пропускаются без обработки
     * и без записи в БД, но учитываются отдельным счётчиком
     * (documentsBacklog), а не как неотслеживаемые. Описание каждого
     * такого случая ведётся в РЕЕСТР_НЕОБРАБАТЫВАЕМЫХ_СЦЕНАРИЕВ.md.
     *
     * Наличие хотя бы одного отложенного документа запрещает запуск
     * LLM по мере: документ не проверен.
     */
    private const SCENARIO_BACKLOG = 'backlog_scenario_DOC';

    /**
     * Матчер сценариев. Читает measure_scenarios.json и отдаёт
     * документы по measure_id.
     * @var ScenarioMatcher
     */
    private ScenarioMatcher $scenarioMatcher;

    /**
     * Фабрика парсеров. По имени сценария возвращает парсер.
     * @var ParserFactoryInterface
     */
    private ParserFactoryInterface $parserFactory;

    /**
     * Репозиторий для записи результатов в document_relevance.
     * @var DocumentRelevanceRepository
     */
    private DocumentRelevanceRepository $relevanceRepository;

    /**
     * Репозиторий для записи текстов в measure_texts.
     * @var MeasureTextRepository
     */
    private MeasureTextRepository $textRepository;

    /**
     * Нормализатор URL. Приводит URL карточки ГИСП и JSON
     * к единому виду для корректного сравнения.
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
        UrlNormalizer $urlNormalizer,
    ) {
        $this->scenarioMatcher = $scenarioMatcher;
        $this->parserFactory = $parserFactory;
        $this->relevanceRepository = $relevanceRepository;
        $this->textRepository = $textRepository;
        $this->urlNormalizer = $urlNormalizer;
    }

    /**
     * Выполняет проверку актуальности всех документов одной меры.
     *
     * @param string $measureId     ID меры в ГИСП.
     * @param array  $cardDocuments Документы из карточки ГИСП.
     *                              Формат: [gisp_url => ['document_name' => ..., 'full_title' => ...], ...].
     * @return RelevanceCheckResult Итог проверки актуальности.
     */
    public function check(string $measureId, array $cardDocuments): RelevanceCheckResult
    {
        // ШАГ 1. Загрузка документов из JSON
        $jsonDocuments = $this->loadJsonDocuments($measureId);

        // ШАГ 2. Краевые случаи: JSON пуст или все untraceable_DOC
        $edgeCase = $this->handleEdgeCases($measureId, $jsonDocuments);
        if ($edgeCase !== null) {
            return $edgeCase;
        }

        // Нормализуем карточку один раз: [normalizedUrl => data]
        $normalizedCardDocuments = $this->urlNormalizer->buildMap($cardDocuments);

        // ШАГ 3. Обратная сверка: документы карточки, отсутствующие в JSON
        $exceptions = $this->findCardOnlyDocuments($normalizedCardDocuments, $jsonDocuments);

        // ШАГ 4. Обработка документов из JSON
        $processResult = $this->processAllDocuments(
            $measureId,
            $jsonDocuments,
            $normalizedCardDocuments,
            $exceptions,
        );

        // ШАГ 5. Сборка итогового DTO
        return $this->buildResult(
            $measureId,
            count($jsonDocuments),
            $processResult['aggregates'],
            $exceptions,
            $processResult['texts'],
        );
    }

    /**
     * Загружает документы из measure_scenarios.json через ScenarioMatcher.
     *
     * @param string $measureId ID меры в ГИСП.
     * @return array Список документов или пустой массив, если мера не найдена.
     */
    private function loadJsonDocuments(string $measureId): array
    {
        return $this->scenarioMatcher->getDocuments($measureId);
    }

    /**
     * Диспетчер краевых случаев. Проверяет два сценария:
     *   - JSON пуст (мера не найдена в measure_scenarios.json);
     *   - все документы в JSON имеют сценарий untraceable_DOC.
     *
     * Если один из них сработал — возвращает готовый RelevanceCheckResult.
     * Если нет — возвращает null, и оркестратор идёт дальше.
     *
     * @param string $measureId     ID меры.
     * @param array  $jsonDocuments Документы из JSON.
     * @return RelevanceCheckResult|null
     */
    private function handleEdgeCases(string $measureId, array $jsonDocuments): ?RelevanceCheckResult
    {
        if ($this->isJsonEmpty($jsonDocuments)) {
            return $this->buildEmptyJsonResult($measureId);
        }

        if ($this->isAllUntraceable($jsonDocuments)) {
            return $this->buildAllUntraceableResult($measureId, $jsonDocuments);
        }

        return null;
    }

    /**
     * Проверяет, пуст ли список документов из JSON.
     *
     * @param array $jsonDocuments Документы из JSON.
     * @return bool true — список пуст.
     */
    private function isJsonEmpty(array $jsonDocuments): bool
    {
        return empty($jsonDocuments);
    }

    /**
     * Проверяет, все ли документы в JSON имеют сценарий untraceable_DOC.
     *
     * @param array $jsonDocuments Документы из JSON.
     * @return bool true — все документы untraceable.
     */
    private function isAllUntraceable(array $jsonDocuments): bool
    {
        foreach ($jsonDocuments as $doc) {
            if (($doc['scenario'] ?? '') !== self::SCENARIO_UNTRACEABLE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Строит RelevanceCheckResult для случая «JSON пуст».
     *
     * Исключение не добавляется: ошибка measure_not_in_scenarios уже
     * зарегистрирована в MeasureProcessor::filterDownloadableLinks().
     * Дублирование запрещено. Если метод вызывается напрямую (минуя
     * MeasureProcessor), вызывающий код сам решает, как реагировать
     * на documentsTotal = 0.
     *
     * @param string $measureId ID меры.
     * @return RelevanceCheckResult
     */
    private function buildEmptyJsonResult(string $measureId): RelevanceCheckResult
    {
        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: 0,
            documentsChecked: 0,
            documentsActual: 0,
            documentsOutdated: 0,
            documentsErrors: 0,
            documentsSkipped: 0,
            documentsBacklog: 0,
            exceptions: [],
            llmReady: false,
            texts: [],
        );
    }

    /**
     * Строит RelevanceCheckResult для случая «все документы untraceable_DOC».
     *
     * @param string $measureId     ID меры.
     * @param array  $jsonDocuments Документы из JSON.
     * @return RelevanceCheckResult
     */
    private function buildAllUntraceableResult(string $measureId, array $jsonDocuments): RelevanceCheckResult
    {
        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: count($jsonDocuments),
            documentsChecked: 0,
            documentsActual: 0,
            documentsOutdated: 0,
            documentsErrors: 0,
            documentsSkipped: count($jsonDocuments),
            documentsBacklog: 0,
            exceptions: ['У меры отсутствуют документы для проверки (все untraceable_DOC)'],
            llmReady: false,
            texts: [],
        );
    }

    /**
     * Находит документы, которые есть в карточке ГИСП, но отсутствуют
     * в measure_scenarios.json. Возвращает массив строк-исключений.
     *
     * @param array $normalizedCardDocuments Документы из карточки ГИСП
     *                                       с нормализованными URL в качестве ключей.
     * @param array $jsonDocuments           Документы из JSON.
     * @return string[] Список исключений (может быть пустым).
     */
    private function findCardOnlyDocuments(array $normalizedCardDocuments, array $jsonDocuments): array
    {
        $exceptions = [];

        $jsonUrls = [];
        foreach ($jsonDocuments as $doc) {
            $key = $this->urlNormalizer->normalize($doc['GISP_url'] ?? '');
            if ($key !== '') {
                $jsonUrls[$key] = true;
            }
        }

        foreach ($normalizedCardDocuments as $normalizedUrl => $cardDoc) {
            if (!isset($jsonUrls[$normalizedUrl])) {
                $exceptions[] = "Документ {$normalizedUrl} есть в карточке ГИСП, но отсутствует в measure_scenarios.json";
            }
        }

        return $exceptions;
    }

    /**
     * Обрабатывает все документы из JSON и агрегирует результаты.
     *
     * Исключения, возникшие при обработке отдельных документов,
     * добавляются в переданный по ссылке массив $exceptions.
     *
     * @param string   $measureId               ID меры.
     * @param array    $jsonDocuments           Документы из JSON.
     * @param array    $normalizedCardDocuments Документы из карточки ГИСП
     *                                          с нормализованными URL в качестве ключей.
     * @param string[] $exceptions              Массив исключений (передаётся по ссылке).
     * @return array{
     *     aggregates: array{checked: int, actual: int, outdated: int, errors: int, skipped: int, backlog: int},
     *     texts: array<string, string>
     * }
     */
    private function processAllDocuments(
        string $measureId,
        array $jsonDocuments,
        array $normalizedCardDocuments,
        array &$exceptions,
    ): array {
        $aggregates = [
            'checked' => 0,
            'actual' => 0,
            'outdated' => 0,
            'errors' => 0,
            'skipped' => 0,
            'backlog' => 0,
        ];
        $texts = [];

        foreach ($jsonDocuments as $documentConfig) {
            $result = $this->processDocument($measureId, $documentConfig, $normalizedCardDocuments);
            $exceptions = array_merge($exceptions, $result['exceptions']);

            if ($result['backlog'] ?? false) {
                $aggregates['backlog']++;
                continue;
            }

            if ($result['skipped']) {
                $aggregates['skipped']++;
                continue;
            }

            if ($result['status'] === null) {
                $aggregates['errors']++;
                continue;
            }

            $aggregates['checked']++;

            switch ($result['status']) {
                case DocumentRelevanceResult::STATUS_ACTUAL:
                    $aggregates['actual']++;
                    if ($result['text'] !== null) {
                        $texts[$documentConfig['GISP_url']] = $result['text'];
                    }
                    break;

                case DocumentRelevanceResult::STATUS_OUTDATED:
                    $aggregates['outdated']++;
                    break;

                default:
                    $aggregates['errors']++;
                    break;
            }
        }

        return [
            'aggregates' => $aggregates,
            'texts' => $texts,
        ];
    }

    /**
     * Обрабатывает один документ из JSON.
     *
     * Если сценарий — untraceable_DOC, возвращает skipped=true и
     * остальные поля пустыми. Если сценарий — backlog_scenario_DOC,
     * возвращает backlog=true: документ отложен до разбора, не
     * проверяется и не считается ошибкой. Иначе делегирует работу
     * processRegularDocument().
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
    private function processDocument(string $measureId, array $documentConfig, array $normalizedCardDocuments): array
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
     * Любая ошибка на любом из шагов превращается в исключение в массиве
     * exceptions и status = null (что означает статус «ошибка» в агрегате).
     *
     * Если статус «актуален», но текст не извлечён (textContent = null
     * или пустая строка) — в exceptions добавляется запись. Статус в
     * document_relevance остаётся «актуален» (дата из правовой системы
     * уже извлечена), measure_texts не пишется, в measure_errors
     * попадает запись relevance_exception с причиной.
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

        // Прямая сверка: есть ли документ в карточке (по нормализованному ключу)
        if ($normalizedGispUrl === '' || !isset($normalizedCardDocuments[$normalizedGispUrl])) {
            return [
                'skipped' => false,
                'status' => null,
                'text' => null,
                'exceptions' => ["Документ {$gispUrl} есть в JSON, но отсутствует в карточке ГИСП"],
            ];
        }

        $cardDocument = $normalizedCardDocuments[$normalizedGispUrl];

        // Добавляем регион в конфиг документа — он нужен
        // региональным парсерам (RegionalParserRegistry).
        // Ключ '_region' служебный: в measure_scenarios.json его нет.
        $documentConfig['_region'] = $this->scenarioMatcher->getRegion($measureId) ?? '';

        // Получаем парсер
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

        // Вызываем парсер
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

        // Сохраняем результат в document_relevance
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

        // Если статус — «актуален», сохраняем текст в measure_texts.
        // Если текст пустой — фиксируем в exceptions, но статус
        // в document_relevance оставляем «актуален».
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
            // Статус «актуален», но текст не извлечён (textContent = null
            // или пустая строка). В document_relevance уже сохранён
            // статус «актуален» — его не трогаем. В measure_texts
            // ничего не пишем. В exceptions добавляем запись —
            // MeasureProcessor сохранит её в measure_errors.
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

    /**
     * Собирает итоговый DTO RelevanceCheckResult из агрегированных
     * данных и вычисляет флаг llmReady.
     *
     * llmReady = true только если:
     *   - проверен хотя бы один документ (checked > 0);
     *   - нет ошибок (errors = 0);
     *   - нет неактуальных документов (outdated = 0);
     *   - нет отложенных до разбора документов (backlog = 0);
     *   - нет исключений (exceptions пуст).
     *
     * Если llmReady = false, массив texts обнуляется.
     *
     * @param string   $measureId      ID меры.
     * @param int      $documentsTotal Всего документов в JSON.
     * @param array    $aggregates     Агрегированные счётчики.
     * @param string[] $exceptions     Все исключения по мере.
     * @param array    $texts          Тексты для LLM (ключ — URL).
     * @return RelevanceCheckResult
     */
    private function buildResult(
        string $measureId,
        int $documentsTotal,
        array $aggregates,
        array $exceptions,
        array $texts,
    ): RelevanceCheckResult {
        $llmReady = $aggregates['checked'] > 0
            && $aggregates['errors'] === 0
            && $aggregates['outdated'] === 0
            && $aggregates['backlog'] === 0
            && empty($exceptions);

        return new RelevanceCheckResult(
            measureId: $measureId,
            documentsTotal: $documentsTotal,
            documentsChecked: $aggregates['checked'],
            documentsActual: $aggregates['actual'],
            documentsOutdated: $aggregates['outdated'],
            documentsErrors: $aggregates['errors'],
            documentsSkipped: $aggregates['skipped'],
            documentsBacklog: $aggregates['backlog'],
            exceptions: $exceptions,
            llmReady: $llmReady,
            texts: $llmReady ? $texts : [],
        );
    }
}