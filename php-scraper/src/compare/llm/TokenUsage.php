<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * DTO расхода токенов одного LLM-запроса.
 *
 * Поля повторяют usage из OpenAI-совместимого ответа DeepSeek:
 * prompt_tokens, completion_tokens, total_tokens и данные кэша
 * prompt_cache_hit_tokens / prompt_cache_miss_tokens.
 */
final class TokenUsage
{
    public function __construct(
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly int $cachedTokens = 0,
        public readonly int $cacheMissTokens = 0,
    ) {
    }

    /**
     * Разбирает блок usage из ответа API или из сохранённого кэша.
     *
     * @param array<string, mixed> $usage
     * @return self
     */
    public static function fromApi(array $usage): self
    {
        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);
        $total = (int) ($usage['total_tokens'] ?? ($prompt + $completion));

        $cached = $usage['prompt_cache_hit_tokens']
            ?? ($usage['prompt_tokens_details']['cached_tokens'] ?? null);
        $cached = (int) ($cached ?? 0);

        $miss = $usage['prompt_cache_miss_tokens'] ?? null;
        $miss = $miss !== null ? (int) $miss : max(0, $prompt - $cached);

        return new self($prompt, $completion, $total, $cached, $miss);
    }

    /**
     * Представление для сохранения в кэше.
     *
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'total_tokens' => $this->totalTokens,
            'prompt_cache_hit_tokens' => $this->cachedTokens,
            'prompt_cache_miss_tokens' => $this->cacheMissTokens,
        ];
    }
}
