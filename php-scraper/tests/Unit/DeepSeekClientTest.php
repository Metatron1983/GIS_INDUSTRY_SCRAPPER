<?php

namespace GispScraper\Tests\Unit;

use GispScraper\compare\llm\DeepSeekClient;
use GispScraper\compare\llm\LlmException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class DeepSeekClientTest extends TestCase
{
    /**
     * @param array<int, Response|ConnectException|\Throwable> $queue
     * @param array<int, array<string, mixed>> $history
     * @param array<int, float> $sleeps
     */
    private function buildClient(
        array $queue,
        array &$history,
        array &$sleeps,
        int $maxRetries = 2
    ): DeepSeekClient {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);

        return new DeepSeekClient(
            $http,
            'test-key',
            'https://api.deepseek.com',
            'deepseek-flash',
            ['thinking' => 'disabled', 'max_tokens' => 128, 'temperature' => 0],
            30,
            $maxRetries,
            500,
            static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            }
        );
    }

    private function successBody(string $content = '{"ok":true}'): string
    {
        return (string) json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'deepseek-flash',
            'choices' => [
                [
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant',
                        'content' => $content,
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
                'total_tokens' => 15,
                'prompt_cache_hit_tokens' => 2,
                'prompt_cache_miss_tokens' => 8,
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testSendsExpectedRequestAndParsesResponse(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(200, [], $this->successBody('{"ok":true}')),
        ], $history, $sleeps);

        $response = $client->chat(
            [['role' => 'user', 'content' => 'Верни JSON']],
            ['json' => true]
        );

        $this->assertSame('{"ok":true}', $response->content);
        $this->assertSame('stop', $response->finishReason);
        $this->assertSame('deepseek-flash', $response->model);
        $this->assertSame(10, $response->usage->promptTokens);
        $this->assertSame(5, $response->usage->completionTokens);
        $this->assertSame(15, $response->usage->totalTokens);
        $this->assertSame(2, $response->usage->cachedTokens);
        $this->assertSame(8, $response->usage->cacheMissTokens);
        $this->assertCount(0, $sleeps);
        $this->assertCount(1, $history);

        /** @var Request $request */
        $request = $history[0]['request'];
        $this->assertSame('https://api.deepseek.com/chat/completions', (string) $request->getUri());
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));

        $body = json_decode((string) $request->getBody(), true);
        $this->assertIsArray($body);
        $this->assertSame('deepseek-flash', $body['model']);
        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertSame(128, $body['max_tokens']);
        $this->assertEqualsWithDelta(0.0, (float) $body['temperature'], 0.0001);
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
    }

    public function testThinkingEnabledDoesNotSendTemperature(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(200, [], $this->successBody()),
        ], $history, $sleeps);

        $client->chat(
            [['role' => 'user', 'content' => 'test']],
            ['thinking' => 'enabled', 'temperature' => 0.5]
        );

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame(['type' => 'enabled'], $body['thinking']);
        $this->assertArrayNotHasKey('temperature', $body);
    }

    public function testRetries429ThenSucceeds(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(429, [], '{"error":{"message":"Rate limit"}}'),
            new Response(200, [], $this->successBody('{"ok":true}')),
        ], $history, $sleeps);

        $response = $client->chat([['role' => 'user', 'content' => 'test']]);

        $this->assertSame('{"ok":true}', $response->content);
        $this->assertCount(2, $history);
        $this->assertCount(1, $sleeps);
        $this->assertEqualsWithDelta(0.5, $sleeps[0], 0.0001);
    }

    public function testServerErrorExhaustsRetries(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(500, [], '{"error":{"message":"Server error"}}'),
            new Response(503, [], '{"error":{"message":"Overloaded"}}'),
            new Response(502, [], '{"error":{"message":"Bad gateway"}}'),
        ], $history, $sleeps);

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_SERVER, $e->errorType);
            $this->assertSame(502, $e->statusCode);
            $this->assertTrue($e->retriable);
            $this->assertStringContainsString('(HTTP 502)', $e->getMessage());
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }

        $this->assertCount(3, $history);
        $this->assertCount(2, $sleeps);
        $this->assertEqualsWithDelta(0.5, $sleeps[0], 0.0001);
        $this->assertEqualsWithDelta(1.0, $sleeps[1], 0.0001);
    }

    public function testUnauthorizedDoesNotRetry(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(401, [], '{"error":{"message":"Authentication fails"}}'),
            new Response(200, [], $this->successBody()),
        ], $history, $sleeps);

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_AUTH, $e->errorType);
            $this->assertSame(401, $e->statusCode);
            $this->assertFalse($e->retriable);
        }

        $this->assertCount(1, $history);
        $this->assertCount(0, $sleeps);
    }

    public function testInsufficientBalanceDoesNotRetry(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(402, [], '{"error":{"message":"Insufficient Balance"}}'),
            new Response(200, [], $this->successBody()),
        ], $history, $sleeps);

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_BALANCE, $e->errorType);
            $this->assertSame(402, $e->statusCode);
            $this->assertFalse($e->retriable);
            $this->assertStringContainsString('Недостаточно средств', $e->getMessage());
        }

        $this->assertCount(1, $history);
        $this->assertCount(0, $sleeps);
    }

    public function testTimeoutIsRetriedAndReported(): void
    {
        $history = [];
        $sleeps = [];
        $request = new Request('POST', 'https://api.deepseek.com/chat/completions');
        $client = $this->buildClient([
            new ConnectException('cURL error 28: Operation timed out', $request),
            new ConnectException('cURL error 28: Operation timed out', $request),
        ], $history, $sleeps, 1);

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_TIMEOUT, $e->errorType);
            $this->assertTrue($e->retriable);
            $this->assertStringContainsString('Таймаут', $e->getMessage());
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }

        $this->assertCount(2, $history);
        $this->assertCount(1, $sleeps);
    }

    public function testInvalidJsonResponseIsNotRetried(): void
    {
        $history = [];
        $sleeps = [];
        $client = $this->buildClient([
            new Response(200, [], '<html>not json</html>'),
            new Response(200, [], $this->successBody()),
        ], $history, $sleeps);

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_INVALID_RESPONSE, $e->errorType);
            $this->assertFalse($e->retriable);
        }

        $this->assertCount(1, $history);
        $this->assertCount(0, $sleeps);
    }

    public function testMissingKeyFailsWithoutRequest(): void
    {
        $history = [];
        $sleeps = [];
        $mock = new MockHandler([new Response(200, [], $this->successBody())]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $client = new DeepSeekClient(
            new Client(['handler' => $stack]),
            '',
            'https://api.deepseek.com',
            'deepseek-flash'
        );

        try {
            $client->chat([['role' => 'user', 'content' => 'test']]);
            $this->fail('Ожидалась ошибка LlmException.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::TYPE_CONFIG, $e->errorType);
        }

        $this->assertCount(0, $history);
    }
}
