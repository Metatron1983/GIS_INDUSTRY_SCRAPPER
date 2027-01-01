<?php

namespace GispScraper\Tests\Unit;

use GispScraper\compare\llm\ChatResponse;
use GispScraper\compare\llm\LlmRequestKey;
use GispScraper\compare\llm\TokenUsage;
use PHPUnit\Framework\TestCase;

final class LlmRequestKeyTest extends TestCase
{
    public function testKeyIsIndependentOfAssociativeKeyOrder(): void
    {
        $first = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [['role' => 'user', 'content' => 'привет']],
            ['temperature' => 0, 'thinking' => 'disabled']
        );

        $second = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [['content' => 'привет', 'role' => 'user']],
            ['thinking' => 'disabled', 'temperature' => 0]
        );

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first));
    }

    public function testKeyChangesWithModelMessagesAndOptions(): void
    {
        $base = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [['role' => 'user', 'content' => 'привет']],
            ['temperature' => 0]
        );

        $otherModel = LlmRequestKey::build(
            'deepseek',
            'deepseek-v4-pro',
            [['role' => 'user', 'content' => 'привет']],
            ['temperature' => 0]
        );

        $otherMessage = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [['role' => 'user', 'content' => 'другой текст']],
            ['temperature' => 0]
        );

        $otherOption = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [['role' => 'user', 'content' => 'привет']],
            ['temperature' => 0, 'thinking' => 'enabled']
        );

        $this->assertNotSame($base, $otherModel);
        $this->assertNotSame($base, $otherMessage);
        $this->assertNotSame($base, $otherOption);
    }

    public function testMessageOrderMatters(): void
    {
        $first = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [
                ['role' => 'system', 'content' => 'правила'],
                ['role' => 'user', 'content' => 'запрос'],
            ]
        );

        $second = LlmRequestKey::build(
            'deepseek',
            'deepseek-flash',
            [
                ['role' => 'user', 'content' => 'запрос'],
                ['role' => 'system', 'content' => 'правила'],
            ]
        );

        $this->assertNotSame($first, $second);
    }

    public function testChatResponseRoundTripKeepsFieldsAndUsage(): void
    {
        $response = new ChatResponse(
            '{"ok":true}',
            'размышления',
            'stop',
            new TokenUsage(10, 5, 15, 2, 8),
            'deepseek-flash'
        );

        $restored = ChatResponse::fromArray($response->toArray());

        $this->assertSame($response->content, $restored->content);
        $this->assertSame($response->reasoningContent, $restored->reasoningContent);
        $this->assertSame($response->finishReason, $restored->finishReason);
        $this->assertSame($response->model, $restored->model);
        $this->assertSame($response->usage->promptTokens, $restored->usage->promptTokens);
        $this->assertSame($response->usage->completionTokens, $restored->usage->completionTokens);
        $this->assertSame($response->usage->totalTokens, $restored->usage->totalTokens);
        $this->assertSame($response->usage->cachedTokens, $restored->usage->cachedTokens);
        $this->assertSame($response->usage->cacheMissTokens, $restored->usage->cacheMissTokens);
    }
}
