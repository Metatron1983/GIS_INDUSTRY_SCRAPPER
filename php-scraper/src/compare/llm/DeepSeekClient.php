<?php

namespace GispScraper\compare\llm;

use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * @file
 * Клиент DeepSeek API (OpenAI-совместимый chat/completions) через Guzzle.
 *
 * Возможности:
 *   - модель по умолчанию deepseek-flash (задаётся из конфига);
 *   - thinking по умолчанию выключен (передаётся {"type":"disabled"});
 *   - строгий JSON-ответ через response_format={"type":"json_object"};
 *   - ограниченные повторы только для 429/5xx/сетевых ошибок;
 *   - 401/402/400/422 не повторяются;
 *   - ключ API не пишется в логи и сообщения об ошибках.
 *
 * Таймаут и число повторов берутся из llm.http в config.php.
 * Задержка повтора растёт экспоненциально и ограничена 30 секундами.
 */
final class DeepSeekClient implements LlmClientInterface
{
    /**
     * Коды HTTP, при которых запрос имеет смысл повторить.
     */
    private const RETRYABLE_STATUSES = [408, 429, 500, 502, 503, 504];

    /**
     * Максимальная задержка перед повтором, секунд.
     */
    private const MAX_RETRY_DELAY_SECONDS = 30.0;

    /**
     * @var Closure(float): void
     */
    private Closure $sleeper;

    /**
     * @param ClientInterface $http HTTP-клиент Guzzle.
     * @param string $apiKey Ключ API (не логируется).
     * @param string $baseUrl Базовый URL API без /chat/completions.
     * @param string $defaultModel Модель по умолчанию.
     * @param array<string, mixed> $defaultOptions Параметры задачи (thinking, max_tokens, temperature и т.п.).
     * @param int $timeout Таймаут запроса, секунд.
     * @param int $maxRetries Максимум повторов (0 — без повторов).
     * @param int $retryBaseDelayMs Базовая задержка перед повтором, миллисекунд.
     * @param callable|null $sleeper Функция ожидания (для тестов); по умолчанию usleep.
     */
    public function __construct(
        private ClientInterface $http,
        private string $apiKey,
        private string $baseUrl,
        private string $defaultModel,
        private array $defaultOptions = [],
        private int $timeout = 120,
        private int $maxRetries = 3,
        private int $retryBaseDelayMs = 1000,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper !== null
            ? Closure::fromCallable($sleeper)
            : static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
    }

    /**
     * Отправляет сообщения в /chat/completions и разбирает ответ.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @return ChatResponse
     *
     * @throws LlmException
     */
    public function chat(array $messages, array $options = []): ChatResponse
    {
        if (trim($this->apiKey) === '') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                'LLM_DEEPSEEK_API_KEY не задан: заполните ключ в .env и пересоздайте php-контейнер.'
            );
        }

        $options = array_merge($this->defaultOptions, $options);

        $model = isset($options['model']) && trim((string) $options['model']) !== ''
            ? (string) $options['model']
            : $this->defaultModel;

        if (trim($model) === '') {
            throw new LlmException(LlmException::TYPE_CONFIG, 'Модель LLM не задана.');
        }

        $payload = $this->buildPayload($messages, $options, $model);

        return $this->send($payload, $model);
    }

    /**
     * Собирает тело запроса из сообщений и параметров.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @param string $model
     * @return array<string, mixed>
     */
    private function buildPayload(array $messages, array $options, string $model): array
    {
        $thinking = $this->normalizeThinking($options['thinking'] ?? null);

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'stream' => false,
        ];

        if (isset($options['max_tokens']) && (int) $options['max_tokens'] > 0) {
            $payload['max_tokens'] = (int) $options['max_tokens'];
        }

        if ($thinking !== null) {
            $payload['thinking'] = ['type' => $thinking];
        }

        // В режиме размышлений DeepSeek игнорирует temperature/top_p,
        // поэтому не передаём их, чтобы не создавать ложное впечатление,
        // что они влияют на ответ.
        if ($thinking !== 'enabled') {
            if (array_key_exists('temperature', $options) && $options['temperature'] !== null) {
                $payload['temperature'] = (float) $options['temperature'];
            }
            if (array_key_exists('top_p', $options) && $options['top_p'] !== null) {
                $payload['top_p'] = (float) $options['top_p'];
            }
        }

        if (isset($options['reasoning_effort']) && $options['reasoning_effort'] !== '') {
            $payload['reasoning_effort'] = (string) $options['reasoning_effort'];
        }

        if (!empty($options['json'])) {
            // JSON-режим DeepSeek: тип json_object, в промпте обязательно
            // должно быть слово json и пример формата (это обязанность
            // вызывающего кода, клиент отвечает только за параметр API).
            $payload['response_format'] = ['type' => 'json_object'];
        } elseif (isset($options['response_format']) && is_array($options['response_format'])) {
            $payload['response_format'] = $options['response_format'];
        }

        if (isset($options['user_id']) && $options['user_id'] !== '') {
            $payload['user_id'] = (string) $options['user_id'];
        }

        return $payload;
    }

    /**
     * Приводит значение thinking к enabled/disabled.
     *
     * @param mixed $value
     * @return string|null
     */
    private function normalizeThinking(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'enabled' : 'disabled';
        }

        if (is_array($value) && isset($value['type'])) {
            $value = $value['type'];
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['enabled', 'disabled'], true)) {
                return $normalized;
            }
        }

        throw new LlmException(
            LlmException::TYPE_CONFIG,
            'Параметр llm.thinking должен быть enabled или disabled.'
        );
    }

    /**
     * Выполняет HTTP-запрос с ограниченными повторами.
     *
     * @param array<string, mixed> $payload
     * @param string $model
     * @return ChatResponse
     */
    private function send(array $payload, string $model): ChatResponse
    {
        $url = rtrim($this->baseUrl, '/') . '/chat/completions';
        $attempt = 0;
        $lastException = null;

        while ($attempt <= $this->maxRetries) {
            $lastException = null;

            try {
                $response = $this->http->post($url, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->apiKey,
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                    ],
                    'json' => $payload,
                    'timeout' => $this->timeout,
                    'connect_timeout' => min(10, max(1, $this->timeout)),
                    'http_errors' => false,
                ]);
            } catch (ConnectException $e) {
                $lastException = $this->transportException($e);
            } catch (RequestException $e) {
                $lastException = $this->transportException($e);
            } catch (GuzzleException $e) {
                $lastException = $this->transportException($e);
            }

            if ($lastException !== null) {
                if (!$this->shouldRetry($attempt, $lastException)) {
                    throw $lastException;
                }
                $this->waitBeforeRetry($attempt);
                $attempt++;
                continue;
            }

            $status = $response->getStatusCode();
            $body = (string) $response->getBody();

            if ($status < 200 || $status >= 300) {
                $exception = $this->httpError($status, $body);
                if (!$this->shouldRetry($attempt, $exception)) {
                    throw $exception;
                }
                $this->waitBeforeRetry($attempt);
                $attempt++;
                continue;
            }

            return $this->parseResponse($body, $status, $model);
        }

        throw $lastException ?? new LlmException(
            LlmException::TYPE_NETWORK,
            'Не удалось выполнить запрос к LLM API.'
        );
    }

    /**
     * Проверяет, нужно ли повторить запрос.
     *
     * @param int $attempt Номер текущей попытки (с нуля).
     * @param LlmException $exception Ошибка.
     * @return bool
     */
    private function shouldRetry(int $attempt, LlmException $exception): bool
    {
        return $exception->retriable && $attempt < $this->maxRetries;
    }

    /**
     * Ждёт перед следующей попыткой.
     *
     * @param int $attempt Номер текущей попытки (с нуля).
     * @return void
     */
    private function waitBeforeRetry(int $attempt): void
    {
        $seconds = ($this->retryBaseDelayMs / 1000.0) * (2 ** $attempt);
        $seconds = min(self::MAX_RETRY_DELAY_SECONDS, $seconds);
        if ($seconds > 0) {
            ($this->sleeper)($seconds);
        }
    }

    /**
     * Преобразует сетевую ошибку Guzzle в LlmException.
     *
     * @param Throwable $exception
     * @return LlmException
     */
    private function transportException(Throwable $exception): LlmException
    {
        $message = $this->truncate($this->normalizeMessage($exception->getMessage()));
        $status = null;

        if ($exception instanceof RequestException && $exception->getResponse() !== null) {
            $status = $exception->getResponse()->getStatusCode();
        }

        $isTimeout = stripos($exception->getMessage(), 'timed out') !== false
            || stripos($exception->getMessage(), 'timeout') !== false
            || stripos($exception->getMessage(), 'cURL error 28') !== false;

        if ($isTimeout) {
            return new LlmException(
                LlmException::TYPE_TIMEOUT,
                'Таймаут запроса к LLM API: ' . $message,
                $status,
                true,
                $exception
            );
        }

        return new LlmException(
            LlmException::TYPE_NETWORK,
            'Сетевая ошибка при запросе к LLM API: ' . $message,
            $status,
            true,
            $exception
        );
    }

    /**
     * Преобразует HTTP-ошибку в LlmException.
     *
     * @param int $status
     * @param string $body
     * @return LlmException
     */
    private function httpError(int $status, string $body): LlmException
    {
        $apiMessage = $this->extractErrorMessage($body);
        $message = $apiMessage !== '' ? $apiMessage : 'HTTP ' . $status;

        $type = match (true) {
            $status === 401 => LlmException::TYPE_AUTH,
            $status === 402 => LlmException::TYPE_BALANCE,
            $status === 429 => LlmException::TYPE_RATE_LIMIT,
            $status >= 500 => LlmException::TYPE_SERVER,
            default => LlmException::TYPE_HTTP,
        };

        $prefix = match ($type) {
            LlmException::TYPE_AUTH => 'Ошибка авторизации LLM API (проверьте ключ): ',
            LlmException::TYPE_BALANCE => 'Недостаточно средств на балансе LLM API: ',
            LlmException::TYPE_RATE_LIMIT => 'Превышен лимит запросов LLM API: ',
            LlmException::TYPE_SERVER => 'Ошибка сервера LLM API: ',
            default => 'Ошибка LLM API: ',
        };

        $retriable = in_array($status, self::RETRYABLE_STATUSES, true) || $status >= 500;

        return new LlmException(
            $type,
            $prefix . $message . ' (HTTP ' . $status . ')',
            $status,
            $retriable
        );
    }

    /**
     * Разбирает успешный ответ API.
     *
     * @param string $body
     * @param int $status
     * @param string $requestedModel
     * @return ChatResponse
     */
    private function parseResponse(string $body, int $status, string $requestedModel): ChatResponse
    {
        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new LlmException(
                LlmException::TYPE_INVALID_RESPONSE,
                'LLM API вернул не-JSON ответ (HTTP ' . $status . ').',
                $status,
                false
            );
        }

        $choice = $data['choices'][0] ?? null;
        $message = is_array($choice) ? ($choice['message'] ?? null) : null;

        if (!is_array($message)) {
            throw new LlmException(
                LlmException::TYPE_INVALID_RESPONSE,
                'В ответе LLM API нет choices[0].message.',
                $status,
                false
            );
        }

        $content = $message['content'] ?? '';
        if ($content === null) {
            $content = '';
        }
        if (!is_string($content)) {
            throw new LlmException(
                LlmException::TYPE_INVALID_RESPONSE,
                'Поле choices[0].message.content имеет неожиданный тип.',
                $status,
                false
            );
        }

        $reasoning = $message['reasoning_content'] ?? null;
        $finishReason = $choice['finish_reason'] ?? '';

        $usage = $data['usage'] ?? [];
        $usage = is_array($usage) ? $usage : [];

        return new ChatResponse(
            $content,
            is_string($reasoning) ? $reasoning : null,
            (string) $finishReason,
            TokenUsage::fromApi($usage),
            (string) ($data['model'] ?? $requestedModel)
        );
    }

    /**
     * Достаёт сообщение об ошибке из JSON-ответа API, если оно есть.
     *
     * @param string $body
     * @return string
     */
    private function extractErrorMessage(string $body): string
    {
        $data = json_decode($body, true);

        if (is_array($data)) {
            $error = $data['error'] ?? null;
            if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
                return $this->truncate($this->normalizeMessage($error['message']));
            }
            if (is_string($error)) {
                return $this->truncate($this->normalizeMessage($error));
            }
        }

        return $this->truncate($this->normalizeMessage($body));
    }

    /**
     * Убирает переводы строк из сообщения.
     *
     * @param string $message
     * @return string
     */
    private function normalizeMessage(string $message): string
    {
        return trim(preg_replace('/\s+/u', ' ', $message) ?? $message);
    }

    /**
     * Обрезает слишком длинный текст ошибки.
     *
     * @param string $message
     * @return string
     */
    private function truncate(string $message): string
    {
        return mb_substr($message, 0, 500);
    }
}
