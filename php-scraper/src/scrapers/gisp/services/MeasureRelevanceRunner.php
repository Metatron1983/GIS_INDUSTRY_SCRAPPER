<?php

namespace GispScraper\scrapers\gisp\services;

use GispScraper\helpers\Logger;
use GispScraper\relevance\dto\RelevanceCheckResult;
use GispScraper\relevance\RelevanceChecker;
use GispScraper\relevance\repositories\LlmReadinessRepository;
use GispScraper\scrapers\gisp\interfaces\MeasureSaverInterface;
use Throwable;

/**
 * @file
 * Запуск проверки актуальности меры и сохранение её результата.
 *
 * Отделяет от MeasureProcessor вызов RelevanceChecker, логирование
 * сводки и запись исключений в measure_errors.
 */
final class MeasureRelevanceRunner
{
    /**
     * Проверка актуальности.
     * @var RelevanceChecker
     */
    private RelevanceChecker $relevanceChecker;

    /**
     * Сохранение ошибок.
     * @var MeasureSaverInterface
     */
    private MeasureSaverInterface $saver;

    /**
     * Сохранение признака llmReady (может отсутствовать в сборе без relevance).
     * @var LlmReadinessRepository|null
     */
    private ?LlmReadinessRepository $llmReadinessRepository;

    /**
     * Конструктор.
     *
     * @param RelevanceChecker            $relevanceChecker        Проверка актуальности.
     * @param MeasureSaverInterface       $saver                   Сохранение ошибок.
     * @param LlmReadinessRepository|null $llmReadinessRepository  Сохранение llmReady.
     */
    public function __construct(
        RelevanceChecker $relevanceChecker,
        MeasureSaverInterface $saver,
        ?LlmReadinessRepository $llmReadinessRepository = null,
    ) {
        $this->relevanceChecker = $relevanceChecker;
        $this->saver = $saver;
        $this->llmReadinessRepository = $llmReadinessRepository;
    }

    /**
     * Запускает проверку актуальности и обрабатывает результат.
     *
     * @param string $measureId     ID меры.
     * @param array  $cardDocuments Документы карточки.
     * @return void
     */
    public function run(string $measureId, array $cardDocuments): void
    {
        try {
            $result = $this->relevanceChecker->check($measureId, $cardDocuments);
        } catch (Throwable $e) {
            Logger::log(
                "Ошибка проверки актуальности для меры {$measureId}: "
                    . $e->getMessage() . "\n" . $e->getTraceAsString()
            );
            $this->saver->saveError(
                $measureId,
                'relevance_check_crashed',
                'Критическая ошибка модуля проверки актуальности: ' . $e->getMessage()
            );
            return;
        }

        if ($this->llmReadinessRepository !== null) {
            try {
                $this->llmReadinessRepository->save($result);
            } catch (Throwable $e) {
                Logger::log(
                    "Не удалось сохранить llmReady для меры {$measureId}: " . $e->getMessage()
                );
            }
        }

        $this->logRelevanceSummary($measureId, $result);
        $this->saveRelevanceExceptions($measureId, $result);
    }

    /**
     * Логирует краткую сводку.
     *
     * @param string               $measureId ID меры.
     * @param RelevanceCheckResult $result    Результат.
     * @return void
     */
    private function logRelevanceSummary(string $measureId, RelevanceCheckResult $result): void
    {
        Logger::log(sprintf(
            'Relevance [%s]: total=%d, checked=%d, actual=%d, outdated=%d, errors=%d, skipped=%d, backlog=%d, llmReady=%s, exceptions=%d',
            $measureId,
            $result->documentsTotal,
            $result->documentsChecked,
            $result->documentsActual,
            $result->documentsOutdated,
            $result->documentsErrors,
            $result->documentsSkipped,
            $result->documentsBacklog,
            $result->llmReady ? 'true' : 'false',
            count($result->exceptions)
        ));
    }

    /**
     * Сохраняет исключения в measure_errors.
     *
     * @param string               $measureId ID меры.
     * @param RelevanceCheckResult $result    Результат.
     * @return void
     */
    private function saveRelevanceExceptions(string $measureId, RelevanceCheckResult $result): void
    {
        foreach ($result->exceptions as $exceptionText) {
            $this->saver->saveError($measureId, 'relevance_exception', $exceptionText);
        }
    }
}
