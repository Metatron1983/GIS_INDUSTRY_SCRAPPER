<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * Контракт хранилища LLM-заданий (очередь с чекпоинтами).
 *
 * Задание — единица работы по мере: measure_id + task + input_hash.
 * Статусы: pending → in_progress → done | error.
 */
interface LlmJobRepositoryInterface
{
    /**
     * Возвращает зависшие in_progress в pending.
     *
     * @param string $task Имя задачи.
     * @return int Количество возвращённых заданий.
     */
    public function recoverInProgress(string $task): int;

    /**
     * Атомарно забирает следующее pending-задание и переводит его
     * в in_progress, увеличивая attempts.
     *
     * @param string $task Имя задачи.
     * @return array<string, mixed>|null
     */
    public function claimNext(string $task): ?array;

    /**
     * Отмечает задание выполненным.
     *
     * @param int $id
     * @param array<string, mixed> $result Результат обработки (сохраняется в result_json).
     * @return void
     */
    public function markDone(int $id, array $result = []): void;

    /**
     * Отмечает задание окончательной ошибкой (попытки исчерпаны).
     *
     * @param int $id
     * @param string $error
     * @return void
     */
    public function markError(int $id, string $error): void;

    /**
     * Возвращает задание в pending после неудачной попытки.
     *
     * @param int $id
     * @param string $error
     * @return void
     */
    public function release(int $id, string $error): void;
}
