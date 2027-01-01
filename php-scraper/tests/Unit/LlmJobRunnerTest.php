<?php

namespace GispScraper\Tests\Unit;

use GispScraper\compare\llm\LlmJobHandlerInterface;
use GispScraper\compare\llm\LlmJobRepositoryInterface;
use GispScraper\compare\llm\LlmJobRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LlmJobRunnerTest extends TestCase
{
    public function testProcessesOneJobAndHonoursLimit(): void
    {
        $repository = new InMemoryLlmJobRepository();
        $repository->add(1, 'compare', 'hash-1');
        $repository->add(2, 'compare', 'hash-2');

        $handler = new class implements LlmJobHandlerInterface {
            public function handle(array $job): array
            {
                return ['ok' => true, 'measure_id' => $job['measure_id']];
            }
        };

        $runner = new LlmJobRunner($repository, $handler, 3);
        $summary = $runner->run('compare', 1);

        $this->assertSame(1, $summary['processed']);
        $this->assertSame(1, $summary['done']);
        $this->assertSame(0, $summary['errors']);
        $this->assertSame('done', $repository->jobs[0]['status']);
        $this->assertSame('pending', $repository->jobs[1]['status']);
        $this->assertSame(['ok' => true, 'measure_id' => '1'], $repository->jobs[0]['result']);
    }

    public function testRetriesThenMarksErrorAfterMaxAttempts(): void
    {
        $repository = new InMemoryLlmJobRepository();
        $repository->add(1, 'compare', 'hash-bad');

        $handler = new class implements LlmJobHandlerInterface {
            public int $calls = 0;

            public function handle(array $job): array
            {
                $this->calls++;
                throw new RuntimeException('сбой обработчика');
            }
        };

        $runner = new LlmJobRunner($repository, $handler, 2);
        $summary = $runner->run('compare');

        $this->assertSame(2, $handler->calls);
        $this->assertSame(2, $summary['processed']);
        $this->assertSame(1, $summary['errors']);
        $this->assertSame(1, $summary['retried']);
        $this->assertSame('error', $repository->jobs[0]['status']);
        $this->assertSame(2, $repository->jobs[0]['attempts']);
        $this->assertSame('сбой обработчика', $repository->jobs[0]['last_error']);
    }

    public function testRecoversInProgressBeforeRun(): void
    {
        $repository = new InMemoryLlmJobRepository();
        $repository->add(1, 'compare', 'hash-1');
        $repository->jobs[0]['status'] = 'in_progress';

        $handler = new class implements LlmJobHandlerInterface {
            public function handle(array $job): array
            {
                return ['ok' => true];
            }
        };

        $runner = new LlmJobRunner($repository, $handler, 3);
        $summary = $runner->run('compare');

        $this->assertSame(1, $summary['recovered']);
        $this->assertSame(1, $summary['done']);
        $this->assertSame('done', $repository->jobs[0]['status']);
    }

    public function testEmptyQueueProcessesNothing(): void
    {
        $repository = new InMemoryLlmJobRepository();
        $handler = new class implements LlmJobHandlerInterface {
            public function handle(array $job): array
            {
                return [];
            }
        };

        $runner = new LlmJobRunner($repository, $handler, 3);
        $summary = $runner->run('compare');

        $this->assertSame(0, $summary['processed']);
        $this->assertSame(0, $summary['done']);
        $this->assertSame(0, $summary['errors']);
    }
}

/**
 * Фейковое хранилище заданий для юнит-тестов очереди.
 */
final class InMemoryLlmJobRepository implements LlmJobRepositoryInterface
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public array $jobs = [];

    public function add(int $id, string $task, string $hash): void
    {
        $this->jobs[] = [
            'id' => $id,
            'measure_id' => (string) $id,
            'task' => $task,
            'input_hash' => $hash,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'result' => null,
        ];
    }

    public function recoverInProgress(string $task): int
    {
        $count = 0;
        foreach ($this->jobs as $index => $job) {
            if ($job['task'] === $task && $job['status'] === 'in_progress') {
                $this->jobs[$index]['status'] = 'pending';
                $count++;
            }
        }

        return $count;
    }

    public function claimNext(string $task): ?array
    {
        foreach ($this->jobs as $index => $job) {
            if ($job['task'] !== $task || $job['status'] !== 'pending') {
                continue;
            }

            $this->jobs[$index]['status'] = 'in_progress';
            $this->jobs[$index]['attempts'] = (int) $job['attempts'] + 1;

            return $this->jobs[$index];
        }

        return null;
    }

    public function markDone(int $id, array $result = []): void
    {
        foreach ($this->jobs as $index => $job) {
            if ((int) $job['id'] === $id) {
                $this->jobs[$index]['status'] = 'done';
                $this->jobs[$index]['result'] = $result;
                return;
            }
        }
    }

    public function markError(int $id, string $error): void
    {
        foreach ($this->jobs as $index => $job) {
            if ((int) $job['id'] === $id) {
                $this->jobs[$index]['status'] = 'error';
                $this->jobs[$index]['last_error'] = $error;
                return;
            }
        }
    }

    public function release(int $id, string $error): void
    {
        foreach ($this->jobs as $index => $job) {
            if ((int) $job['id'] === $id) {
                $this->jobs[$index]['status'] = 'pending';
                $this->jobs[$index]['last_error'] = $error;
                return;
            }
        }
    }
}
