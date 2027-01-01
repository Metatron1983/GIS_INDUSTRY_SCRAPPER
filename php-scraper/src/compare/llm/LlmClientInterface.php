<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * Контракт LLM-клиента: один запрос к чат-модели, один ответ.
 *
 * Конкретные провайдеры (DeepSeek, позже другие) реализуют этот
 * интерфейс. Потребители не знают, к какому API идёт обращение.
 */
interface LlmClientInterface
{
    /**
     * Отправляет сообщения в чат-модель и возвращает ответ.
     *
     * @param array<int, array{role: string, content: string}> $messages Сообщения диалога.
     * @param array<string, mixed> $options Параметры запроса (model, thinking, max_tokens, temperature, json и т.п.).
     * @return ChatResponse
     *
     * @throws LlmException Ошибка конфигурации, сети или API.
     */
    public function chat(array $messages, array $options = []): ChatResponse;
}
