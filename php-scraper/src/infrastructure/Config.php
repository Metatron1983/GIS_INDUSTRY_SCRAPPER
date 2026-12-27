<?php

namespace GispScraper\infrastructure;

use ArrayAccess;

/**
 * @file
 * Типизированная обёртка над config/config.php.
 *
 * Сохраняет доступ по ключам для существующего кода и даёт
 * типизированные методы для основных настроек.
 */
final class Config implements ArrayAccess
{
    /**
     * Значения конфигурации.
     * @var array
     */
    private array $values;

    /**
     * Конструктор.
     *
     * @param array $values Массив из config.php.
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * Значение по ключу.
     *
     * @param string $key     Ключ.
     * @param mixed  $default Значение по умолчанию.
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    /**
     * Режим работы.
     *
     * @return string
     */
    public function mode(): string
    {
        return (string) ($this->values['mode'] ?? '');
    }

    /**
     * Признак полной очистки.
     *
     * @return bool
     */
    public function cleanStart(): bool
    {
        return filter_var($this->values['clean_start'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Признак режима «только ошибки».
     *
     * @return bool
     */
    public function onlyErrors(): bool
    {
        return filter_var($this->values['only_errors'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Список тестовых мер.
     *
     * @return array
     */
    public function testMeasureIds(): array
    {
        return is_array($this->values['test_measure_ids'] ?? null)
            ? $this->values['test_measure_ids']
            : [];
    }

    /**
     * ID выбранного региона.
     *
     * @return string
     */
    public function regionId(): string
    {
        return trim((string) ($this->values['region_id'] ?? ''));
    }

    /**
     * Массив конфигурации.
     *
     * @return array
     */
    public function toArray(): array
    {
        return $this->values;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->values[$offset]) || array_key_exists($offset, $this->values);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->values[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->values[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->values[$offset]);
    }
}
