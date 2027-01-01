<?php

namespace GispScraper\compare\llm;

/**
 * @file
 * Ключ кэша LLM-запроса.
 *
 * Ключ — SHA-256 от провайдера, модели, сообщений и параметров запроса.
 * Порядок ключей в ассоциативных массивах не важен (канонизируется),
 * порядок сообщений в диалоге сохраняется: он влияет на результат.
 */
final class LlmRequestKey
{
    /**
     * Строит ключ кэша.
     *
     * @param string $provider Имя провайдера.
     * @param string $model Модель.
     * @param array<int, array<string, mixed>> $messages Сообщения диалога.
     * @param array<string, mixed> $options Параметры запроса.
     * @return string SHA-256 (64 hex-символа).
     */
    public static function build(
        string $provider,
        string $model,
        array $messages,
        array $options = []
    ): string {
        $payload = [
            'provider' => $provider,
            'model' => $model,
            'messages' => self::canonicalize($messages),
            'options' => self::canonicalize($options),
        ];

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return hash('sha256', $json !== false ? $json : serialize($payload));
    }

    /**
     * Рекурсивно сортирует ключи ассоциативных массивов; списки
     * сохраняют порядок элементов.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map([self::class, 'canonicalize'], $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}
