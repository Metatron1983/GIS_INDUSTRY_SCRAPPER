<?php

namespace GispScraper\helpers;

use Psr\Log\LoggerInterface;

/**
 * @file
 * Статическая обёртка для логгера.
 *
 * Старые вызовы Logger::log() сохранены для совместимости. Внутри
 * используется PSR-3 логгер (по умолчанию PsrLogger). Его можно
 * заменить через setLogger().
 */
class Logger
{
    /**
     * PSR-3 логгер.
     * @var LoggerInterface|null
     */
    private static ?LoggerInterface $logger = null;

    /**
     * Устанавливает PSR-3 логгер.
     *
     * @param LoggerInterface $logger Логгер.
     * @return void
     */
    public static function setLogger(LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    /**
     * Записывает сообщение через PSR-3 логгер.
     *
     * @param mixed $msg Сообщение.
     * @return void
     */
    public static function log($msg): void
    {
        self::logger()->info((string) $msg);
    }

    /**
     * Возвращает текущий логгер.
     *
     * @return LoggerInterface
     */
    private static function logger(): LoggerInterface
    {
        return self::$logger ??= new PsrLogger();
    }
}
