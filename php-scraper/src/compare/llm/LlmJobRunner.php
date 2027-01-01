<?php

namespace GispScraper\compare\llm;

use InvalidArgumentException;
use Throwable;

/**
 * @file
 * Пакетный исполнитель очереди LLM-заданий.
 *
 * Запускается из CLI отдельным процессом. Перед началом возвращает
 * зависшие in_progress в pending, затем забирает задания по одному,
 * сохраняет результат после каждого задания, ограничивает число попыток
 * и при исчерпании помечает задание ошибкой. Бесконечных повторов нет.
 *
 * Конкретная логика сверки подключается через LlmJobHandlerInterface.
 */
final class LlmJobRunner
{
    public function __construct(
        private LlmJobRepositoryInterface $repository,
        private LlmJobHandlerInterface $handler,
        private int $maxAttempts = 3,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts должен быть не меньше 1.');
        }
    }

    /**
     * Выполняет pending-задания задачи.
     *
     * @param string $task Имя задачи (например, compare).
     * @param int $limit Максимум заданий за запуск (0 — без ограничения).
     * @return array{recovered: int, processed: int, done: int, errors: int, retried: int}
     */
    public function run(string $task, int $limit = 0): array
    {
        $summary = [
            'recovered' => $this->repository->recoverInProgress($task),
            'processed' => 0,
            'done' => 0,
            'errors' => 0,
            'retried' => 0,
        ];

        while ($limit <= 0 || $summary['processed'] < $limit) {
            $job = $this->repository->claimNext($task);
            if ($job === null) {
                break;
            }

            $jobId = (int) ($job['id'] ?? 0);
            $attempts = (int) ($job['attempts'] ?? 0);
            $summary['processed']++;

            try {
                $result = $this->handler->handle($job);
                $this->repository->markDone($jobId, is_array($result) ? $result : []);
                $summary['done']++;
            } catch (Throwable $e) {
                if ($attempts >= $this->maxAttempts) {
                    $this->repository->markError($jobId, $e->getMessage());
                    $summary['errors']++;
                } else {
                    $this->repository->release($jobId, $e->getMessage());
                    $summary['retried']++;
                }
            }
        }

        return $summary;
    }
}
