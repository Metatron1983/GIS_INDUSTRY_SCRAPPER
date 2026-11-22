<?php

namespace GispScraper\helpers;

/**
 * @file
 * Утилитный класс для работы с файловой системой.
 * Предоставляет статические методы для удаления, очистки, создания директорий
 * и перемещения файлов.
 * 
 * Права доступа к создаваемым папкам передаются явно в метод ensureDirectory()
 * из конфигурации (config.php). В классе нет хардкода и нет чтения из окружения.
 */

/**
 * Класс FileHelper инкапсулирует операции с файлами и папками.
 * 
 * Права доступа (permissions) задаются восьмеричным числом, например:
 * - 0755: владелец (7) – чтение+запись+выполнение; группа (5) – чтение+выполнение; остальные (5) – чтение+выполнение.
 * - 0700: только владелец имеет полный доступ.
 * - 0777: все имеют полный доступ (не рекомендуется для продакшена).
 * 
 * Все настройки прав находятся в config.php и передаются в методы явно.
 */
class FileHelper
{
    /**
     * Рекурсивно удаляет директорию и всё её содержимое.
     *
     * @param string $dir Путь к директории
     * @return void
     */
    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ($object != "." && $object != "..") {
                $path = $dir . DIRECTORY_SEPARATOR . $object;
                if (is_dir($path)) {
                    self::removeDirectory($path);
                } else {
                    unlink($path);
                }
            }
        }
        rmdir($dir);
    }

    /**
     * Удаляет все файлы внутри указанной папки, но оставляет саму папку.
     *
     * @param string $dir Путь к папке
     * @return void
     */
    public static function cleanDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = glob($dir . DIRECTORY_SEPARATOR . '*');
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Создаёт директорию, если она не существует.
     *
     * Права доступа передаются явно из конфигурации.
     * Если права не переданы – метод выбрасывает исключение.
     *
     * @param string $dir         Путь к папке
     * @param int $permissions    Права доступа (восьмеричное число, например 0755)
     * @return void
     * @throws \InvalidArgumentException Если $permissions не передан или равен 0
     */
    public static function ensureDirectory(string $dir, int $permissions): void
    {
        if ($permissions <= 0) {
            throw new \InvalidArgumentException(
                'Права доступа должны быть положительным восьмеричным числом (например, 0755). ' .
                    'Передайте значение из config.php: FileHelper::ensureDirectory($dir, $config[\'folder_permissions\'])'
            );
        }

        if (!is_dir($dir)) {
            mkdir($dir, $permissions, true);
        }
    }

    /**
     * Перемещает (или переименовывает) файл из одного места в другое.
     *
     * Использует встроенную функцию rename(), которая работает как
     * для переименования в пределах одной директории, так и для
     * перемещения между директориями в пределах одной файловой системы.
     *
     * Ошибки не выбрасываются наружу: если переместить не удалось —
     * возвращается false. Вызывающий код сам решает, что делать
     * (например, удалить исходный файл и записать ошибку в результат).
     *
     * @param string $from Исходный путь к файлу.
     * @param string $to   Целевой путь к файлу.
     * @return bool true — файл успешно перемещён, false — ошибка.
     */
    public static function move(string $from, string $to): bool
    {
        // Подавляем предупреждения PHP — результат проверяем сами.
        return @rename($from, $to);
    }
}