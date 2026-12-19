<?php

namespace GispScraper\helpers;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * @file
 * PSR-3 логгер проекта.
 *
 * Пишет сообщения в консоль с временной меткой. Используется как
 * реализация LoggerInterface; статическая обёртка Logger сохраняет
 * совместимость старых вызовов.
 */
final class PsrLogger extends AbstractLogger
{
    /**
     * Записывает сообщение.
     *
     * @param mixed              $level   Уровень.
     * @param string|Stringable  $message Сообщение.
     * @param array              $context Контекст.
     * @return void
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        echo '[' . date('Y-m-d H:i:s') . '] ' . (string) $message . PHP_EOL;
    }
}
