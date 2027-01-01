<?php

namespace GispScraper\Tests\Unit;

use GispScraper\compare\llm\LlmInputHasher;
use PHPUnit\Framework\TestCase;

final class LlmInputHasherTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function measure(): array
    {
        return [
            'title' => 'Мера 9114476',
            'purpose' => 'Назначение',
            'requirements' => 'Требования',
            'required_docs' => 'Документы',
            'procedure_steps' => 'Порядок',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return [
            'provider' => 'deepseek',
            'driver' => 'openai-compatible',
            'model' => 'deepseek-flash',
            'options' => ['thinking' => 'disabled', 'max_tokens' => 4096, 'temperature' => 0],
        ];
    }

    public function testHashIsIndependentOfTextOrder(): void
    {
        $texts = [
            ['document_url' => 'https://example.test/b.pdf', 'text_content' => 'Текст Б'],
            ['document_url' => 'https://example.test/a.pdf', 'text_content' => 'Текст А'],
        ];
        $reversed = array_reverse($texts);

        $first = LlmInputHasher::forMeasure($this->measure(), $texts, $this->profile());
        $second = LlmInputHasher::forMeasure($this->measure(), $reversed, $this->profile());

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first));
    }

    public function testHashChangesWhenCardOrTextChanges(): void
    {
        $texts = [
            ['document_url' => 'https://example.test/a.pdf', 'text_content' => 'Текст А'],
        ];
        $base = LlmInputHasher::forMeasure($this->measure(), $texts, $this->profile());

        $changedCard = $this->measure();
        $changedCard['requirements'] = 'Другие требования';
        $this->assertNotSame(
            $base,
            LlmInputHasher::forMeasure($changedCard, $texts, $this->profile())
        );

        $changedTexts = [
            ['document_url' => 'https://example.test/a.pdf', 'text_content' => 'Другой текст'],
        ];
        $this->assertNotSame(
            $base,
            LlmInputHasher::forMeasure($this->measure(), $changedTexts, $this->profile())
        );
    }

    public function testHashChangesWithProfileAndPromptVersion(): void
    {
        $texts = [
            ['document_url' => 'https://example.test/a.pdf', 'text_content' => 'Текст А'],
        ];
        $base = LlmInputHasher::forMeasure($this->measure(), $texts, $this->profile());

        $otherProfile = $this->profile();
        $otherProfile['model'] = 'deepseek-v4-pro';
        $this->assertNotSame(
            $base,
            LlmInputHasher::forMeasure($this->measure(), $texts, $otherProfile)
        );

        $this->assertNotSame(
            $base,
            LlmInputHasher::forMeasure($this->measure(), $texts, $this->profile(), 'stage2')
        );
    }
}
