<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * DTO ответа LLM: текст, размышления (если были), причина остановки,
 * расход токенов и фактическая модель.
 *
 * Не содержит бизнес-логики. toArray()/fromArray() используются кэшем,
 * чтобы повторный запрос не оплачивался заново.
 */
final class ChatResponse
{
    public function __construct(
        public readonly string $content,
        public readonly ?string $reasoningContent,
        public readonly string $finishReason,
        public readonly TokenUsage $usage,
        public readonly string $model,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'content' => $this->content,
            'reasoning_content' => $this->reasoningContent,
            'finish_reason' => $this->finishReason,
            'usage' => $this->usage->toArray(),
            'model' => $this->model,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $usage = $data['usage'] ?? [];
        $reasoning = $data['reasoning_content'] ?? null;

        return new self(
            (string) ($data['content'] ?? ''),
            is_string($reasoning) ? $reasoning : null,
            (string) ($data['finish_reason'] ?? ''),
            TokenUsage::fromApi(is_array($usage) ? $usage : []),
            (string) ($data['model'] ?? ''),
        );
    }
}
