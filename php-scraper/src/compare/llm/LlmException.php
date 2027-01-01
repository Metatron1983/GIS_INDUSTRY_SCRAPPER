<?php

namespace GispScraper\compare\llm;

use RuntimeException;
use Throwable;

/**
 * @file
 * Ошибка LLM-клиента с типом и признаком допустимости повтора.
 *
 * Тип ошибки позволяет вызывающему коду различать:
 *   - config — не заполнен ключ или провайдер/задача;
 *   - auth — неверный ключ (401), повтор не нужен;
 *   - balance — недостаточно средств (402), повтор не нужен;
 *   - rate_limit — превышен лимит (429), повтор допустим;
 *   - server — сбой сервера (5xx), повтор допустим;
 *   - timeout / network — сетевая ошибка, повтор допустим;
 *   - http — прочая HTTP-ошибка (400, 422 и т.п.);
 *   - invalid_response — ответ не соответствует формату API.
 *
 * Ключ API в сообщения не попадает.
 */
final class LlmException extends RuntimeException
{
    public const TYPE_CONFIG = 'config';
    public const TYPE_AUTH = 'auth';
    public const TYPE_BALANCE = 'balance';
    public const TYPE_RATE_LIMIT = 'rate_limit';
    public const TYPE_SERVER = 'server';
    public const TYPE_NETWORK = 'network';
    public const TYPE_TIMEOUT = 'timeout';
    public const TYPE_HTTP = 'http';
    public const TYPE_INVALID_RESPONSE = 'invalid_response';

    public function __construct(
        public readonly string $errorType,
        string $message,
        public readonly ?int $statusCode = null,
        public readonly bool $retriable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
