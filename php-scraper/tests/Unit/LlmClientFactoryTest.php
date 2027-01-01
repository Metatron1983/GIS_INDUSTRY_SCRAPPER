<?php

namespace GispScraper\Tests\Unit;

use GispScraper\compare\llm\DeepSeekClient;
use GispScraper\compare\llm\LlmClientFactory;
use GispScraper\compare\llm\LlmException;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

final class LlmClientFactoryTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function llmConfig(?string $apiKey = 'secret-key'): array
    {
        return [
            'http' => [
                'timeout' => 60,
                'max_retries' => 2,
                'retry_base_delay_ms' => 500,
            ],
            'tasks' => [
                'compare' => [
                    'provider' => 'deepseek',
                    'model' => null,
                    'thinking' => 'disabled',
                    'max_tokens' => 2048,
                    'temperature' => 0,
                ],
            ],
            'providers' => [
                'deepseek' => [
                    'driver' => 'openai-compatible',
                    'api_key' => $apiKey,
                    'base_url' => 'https://api.deepseek.com',
                    'model' => 'deepseek-flash',
                ],
            ],
        ];
    }

    public function testProfileResolvesProviderModelAndHidesKey(): void
    {
        $factory = new LlmClientFactory($this->llmConfig(), new Client());
        $profile = $factory->profile('compare');

        $this->assertSame('deepseek', $profile['provider']);
        $this->assertSame('deepseek-flash', $profile['model']);
        $this->assertSame('openai-compatible', $profile['driver']);
        $this->assertSame('disabled', $profile['options']['thinking']);
        $this->assertSame(2048, $profile['options']['max_tokens']);
        $this->assertSame(60, $profile['timeout']);
        $this->assertSame(2, $profile['max_retries']);
        $this->assertArrayNotHasKey('api_key', $profile);
        $this->assertStringNotContainsString('secret-key', json_encode($profile, JSON_UNESCAPED_UNICODE));
    }

    public function testCreatesDeepSeekClient(): void
    {
        $factory = new LlmClientFactory($this->llmConfig(), new Client());

        $this->assertInstanceOf(DeepSeekClient::class, $factory->create('compare'));
    }

    public function testUnknownTaskThrowsConfigError(): void
    {
        $factory = new LlmClientFactory($this->llmConfig(), new Client());

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('не настроена');
        $factory->profile('unknown_task');
    }

    public function testUnknownProviderThrowsConfigError(): void
    {
        $config = $this->llmConfig();
        $config['tasks']['compare']['provider'] = 'qwen';
        $factory = new LlmClientFactory($config, new Client());

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('не настроен');
        $factory->profile('compare');
    }

    public function testMissingKeyThrowsConfigErrorOnCreate(): void
    {
        $factory = new LlmClientFactory($this->llmConfig(null), new Client());

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('LLM_DEEPSEEK_API_KEY');
        $factory->create('compare');
    }

    public function testUnsupportedDriverThrowsConfigError(): void
    {
        $config = $this->llmConfig();
        $config['providers']['deepseek']['driver'] = 'custom-driver';
        $factory = new LlmClientFactory($config, new Client());

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('неподдерживаемый драйвер');
        $factory->create('compare');
    }
}
