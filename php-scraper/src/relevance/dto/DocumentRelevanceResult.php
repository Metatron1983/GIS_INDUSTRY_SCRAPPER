<?php

namespace GispScraper\relevance\dto;

/**
 * @file
 * DTO для передачи результата проверки актуальности одного документа.
 *
 * Создаётся парсером (реализацией ParserInterface) после обработки
 * одного документа. Передаётся в RelevanceChecker, который затем
 * сохраняет данные через репозитории в таблицы document_relevance
 * и measure_texts.
 *
 * DTO не содержит бизнес-логики: только данные и их типизацию.
 * Все поля — readonly, чтобы после создания объект нельзя было
 * случайно изменить.
 */

/**
 * Класс DocumentRelevanceResult — результат проверки одного документа.
 *
 * Содержит все данные, необходимые для записи в document_relevance
 * (кроме служебных полей id и checked_at, которые проставляет БД),
 * и текст документа для последующей передачи в LLM (сохраняется
 * в measure_texts).
 */
final class DocumentRelevanceResult
{
    /**
     * Статус: документ актуален.
     */
    public const STATUS_ACTUAL = 'актуален';

    /**
     * Статус: документ не актуален (обнаружено расхождение дат).
     */
    public const STATUS_OUTDATED = 'не актуален';

    /**
     * Статус: при обработке документа произошла ошибка.
     */
    public const STATUS_ERROR = 'ошибка';

    /**
     * Конструктор.
     *
     * @param string      $measureId       ID меры в ГИСП.
     * @param string      $documentName    Название документа (из ГИСП).
     * @param string      $gispUrl         Ссылка на документ в ГИСП (из JSON).
     * @param string      $scenario        Имя сценария проверки актуальности.
     * @param string|null $dateFromGisp    Дата документа из ГИСП (или null, если не извлечена).
     * @param string|null $dateFromTarget  Дата документа из целевого источника (или null).
     * @param string      $status          Статус проверки (см. константы STATUS_*).
     * @param string|null $sourceUrl       Ссылка на актуальный документ (локальный путь или URL).
     * @param string|null $comment         Комментарий (причина ошибки, детали расхождения).
     * @param string|null $textContent     Текст документа для последующей передачи в LLM.
     */
    public function __construct(
        public readonly string $measureId,
        public readonly string $documentName,
        public readonly string $gispUrl,
        public readonly string $scenario,
        public readonly ?string $dateFromGisp,
        public readonly ?string $dateFromTarget,
        public readonly string $status,
        public readonly ?string $sourceUrl,
        public readonly ?string $comment,
        public readonly ?string $textContent,
    ) {
    }
}