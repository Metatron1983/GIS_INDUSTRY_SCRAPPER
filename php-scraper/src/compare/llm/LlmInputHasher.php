<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * Хеш входных данных LLM-задачи по мере.
 *
 * По хешу определяется, можно ли не повторять уже выполненную задачу:
 * если карточка, тексты документов, профиль задачи и версия промпта
 * не изменились — хеш тот же. Изменился любой из входов — хеш новый.
 *
 * Порядок документов не важен: тексты сортируются по document_url.
 * Секретный ключ API в хеш не входит.
 */
final class LlmInputHasher
{
    /**
     * @param array<string, mixed> $measure Строка measures (title, purpose, requirements, required_docs, procedure_steps).
     * @param array<int, array<string, mixed>> $texts Строки measure_texts (document_url, text_content).
     * @param array<string, mixed> $profile Профиль задачи из LlmClientFactory::profile().
     * @param string $promptVersion Версия промпта (на этапе каркаса — stage1).
     * @return string SHA-256.
     */
    public static function forMeasure(
        array $measure,
        array $texts,
        array $profile,
        string $promptVersion = 'stage1'
    ): string {
        $card = [
            'title' => (string) ($measure['title'] ?? ''),
            'purpose' => (string) ($measure['purpose'] ?? ''),
            'requirements' => (string) ($measure['requirements'] ?? ''),
            'required_docs' => (string) ($measure['required_docs'] ?? ''),
            'procedure_steps' => (string) ($measure['procedure_steps'] ?? ''),
        ];

        $textMap = [];
        foreach ($texts as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = (string) ($row['document_url'] ?? '');
            if ($url === '') {
                continue;
            }
            $textMap[$url] = (string) ($row['text_content'] ?? '');
        }
        ksort($textMap, SORT_STRING);

        $payload = [
            'prompt_version' => $promptVersion,
            'provider' => (string) ($profile['provider'] ?? ''),
            'driver' => (string) ($profile['driver'] ?? ''),
            'model' => (string) ($profile['model'] ?? ''),
            'options' => LlmRequestKey::canonicalize($profile['options'] ?? []),
            'card' => $card,
            'texts' => $textMap,
        ];

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return hash('sha256', $json !== false ? $json : serialize($payload));
    }
}
