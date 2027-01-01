<?php

namespace GispScraper\compare\llm;

use PDO;

/**
 * @file
 * Кэш ответов LLM в MySQL (таблица llm_cache).
 *
 * Экономит токены: один и тот же запрос (провайдер + модель + сообщения
 * + параметры) повторно не отправляется. Ключ строит LlmRequestKey.
 * При попадании увеличивается hit_count и обновляется last_used_at.
 */
final class LlmResponseCache
{
    public function __construct(private PDO $db)
    {
        $this->ensureTable();
    }

    /**
     * Создаёт таблицу кэша при необходимости.
     *
     * @return void
     */
    public function ensureTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS llm_cache (
                cache_key CHAR(64) NOT NULL PRIMARY KEY,
                provider VARCHAR(50) NOT NULL,
                model VARCHAR(100) NOT NULL,
                response_json LONGTEXT NOT NULL,
                prompt_tokens INT NOT NULL DEFAULT 0,
                completion_tokens INT NOT NULL DEFAULT 0,
                total_tokens INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME NULL,
                hit_count INT NOT NULL DEFAULT 0
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * Возвращает сохранённый ответ или null.
     *
     * @param string $cacheKey Ключ из LlmRequestKey::build().
     * @return ChatResponse|null
     */
    public function get(string $cacheKey): ?ChatResponse
    {
        $stmt = $this->db->prepare('SELECT response_json FROM llm_cache WHERE cache_key = ?');
        $stmt->execute([$cacheKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !isset($row['response_json'])) {
            return null;
        }

        $data = json_decode((string) $row['response_json'], true);
        if (!is_array($data)) {
            return null;
        }

        $touch = $this->db->prepare(
            'UPDATE llm_cache SET hit_count = hit_count + 1, last_used_at = NOW() WHERE cache_key = ?'
        );
        $touch->execute([$cacheKey]);

        return ChatResponse::fromArray($data);
    }

    /**
     * Сохраняет ответ или обновляет существующий.
     *
     * @param string $cacheKey Ключ.
     * @param string $provider Провайдер.
     * @param string $model Модель.
     * @param ChatResponse $response Ответ.
     * @return void
     */
    public function put(string $cacheKey, string $provider, string $model, ChatResponse $response): void
    {
        $json = json_encode(
            $response->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new LlmException(
                LlmException::TYPE_INVALID_RESPONSE,
                'Не удалось сериализовать ответ LLM для кэша.'
            );
        }

        $stmt = $this->db->prepare(
            'INSERT INTO llm_cache
                (cache_key, provider, model, response_json, prompt_tokens, completion_tokens, total_tokens, last_used_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                provider = VALUES(provider),
                model = VALUES(model),
                response_json = VALUES(response_json),
                prompt_tokens = VALUES(prompt_tokens),
                completion_tokens = VALUES(completion_tokens),
                total_tokens = VALUES(total_tokens),
                last_used_at = NOW()'
        );
        $stmt->execute([
            $cacheKey,
            $provider,
            $model,
            $json,
            $response->usage->promptTokens,
            $response->usage->completionTokens,
            $response->usage->totalTokens,
        ]);
    }
}
