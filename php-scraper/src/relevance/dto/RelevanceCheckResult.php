<?php

namespace GispScraper\relevance\dto;

/**
 * @file
 * DTO для передачи итогового результата проверки актуальности одной меры.
 *
 * Создаётся RelevanceChecker после обработки всех документов меры.
 * Возвращается в MeasureProcessor, который использует этот результат
 * для принятия решения о запуске LLM и для формирования отчётов.
 *
 * DTO не содержит бизнес-логики: только данные и их типизацию.
 * Все поля — readonly, чтобы после создания объект нельзя было
 * случайно изменить.
 */

/**
 * Класс RelevanceCheckResult — итог проверки актуальности одной меры.
 *
 * Содержит агрегированные счётчики по документам, список исключений,
 * флаг готовности к запуску LLM и тексты для LLM (если флаг установлен).
 */
final class RelevanceCheckResult
{
    /**
     * Конструктор.
     *
     * @param string   $measureId          ID меры в ГИСП.
     * @param int      $documentsTotal     Всего документов в JSON для этой меры.
     * @param int      $documentsChecked   Проверено (без учёта untraceable_DOC и исключений).
     * @param int      $documentsActual    Документов со статусом «актуален».
     * @param int      $documentsOutdated  Документов со статусом «не актуален».
     * @param int      $documentsErrors    Документов со статусом «ошибка».
     * @param int      $documentsSkipped   Документов со сценарием untraceable_DOC (пропущены).
     * @param int      $documentsBacklog   Документов со сценарием backlog_scenario_DOC (отложены до разбора).
     * @param string[] $exceptions         Тексты исключений (мера не в JSON, ссылка не найдена и т.д.).
     * @param bool     $llmReady           true, если все проверенные документы актуальны и можно запускать LLM.
     * @param array<string, string> $texts Тексты для LLM: [document_url => text_content].
     */
    public function __construct(
        public readonly string $measureId,
        public readonly int $documentsTotal,
        public readonly int $documentsChecked,
        public readonly int $documentsActual,
        public readonly int $documentsOutdated,
        public readonly int $documentsErrors,
        public readonly int $documentsSkipped,
        public readonly int $documentsBacklog,
        public readonly array $exceptions,
        public readonly bool $llmReady,
        public readonly array $texts,
    ) {
    }
}