<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * Обработчик одного LLM-задания.
 *
 * На этапе 1 конкретная бизнес-логика сверки ещё не подключена;
 * интерфейс нужен, чтобы очередь, повторы и чекпоинты были готовы
 * к этапу 3 и проверялись юнит-тестами на фейковом обработчике.
 */
interface LlmJobHandlerInterface
{
    /**
     * Выполняет задание и возвращает данные для result_json.
     *
     * @param array<string, mixed> $job Строка llm_jobs.
     * @return array<string, mixed>
     */
    public function handle(array $job): array;
}
