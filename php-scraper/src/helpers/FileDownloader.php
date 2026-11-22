<?php

namespace GispScraper\helpers;

use GispScraper\helpers\dto\DownloadResult;
use GispScraper\helpers\Logger;
use GuzzleHttp\Client;
use Throwable;

/**
 * @file
 * Сервис скачивания файлов по URL.
 *
 * Скачивает файл по указанному URL во временный файл на диске через
 * Guzzle с опцией sink (тело ответа пишется сразу в файл, не держится
 * целиком в памяти). Возвращает DownloadResult с итогом операции.
 *
 * Не знает ни о каких сценариях проверки актуальности, ни о структуре
 * карточек ГИСП. Просто скачивает файл — и всё. Может использоваться
 * любым парсером (FRP, legal, other_act) и любым другим сервисом,
 * которому нужно скачать файл по URL.
 *
 * Ошибки не выбрасываются наружу: сетевые проблемы и плохие HTTP-статусы
 * превращаются в DownloadResult с success=false и текстом ошибки.
 */

/**
 * Класс FileDownloader — единая точка скачивания файлов в проекте.
 */
final class FileDownloader
{
    /**
     * HTTP-клиент Guzzle.
     * @var Client
     */
    private Client $httpClient;

    /**
     * Таймаут HTTP-запроса в секундах.
     * @var int
     */
    private int $timeout;

    /**
     * Конструктор.
     *
     * @param Client $httpClient HTTP-клиент Guzzle.
     * @param int    $timeout    Таймаут запроса в секундах (по умолчанию 30).
     */
    public function __construct(Client $httpClient, int $timeout = 30)
    {
        $this->httpClient = $httpClient;
        $this->timeout = $timeout;
    }

    /**
     * Скачивает файл по URL во временный файл.
     *
     * Алгоритм:
     *   1. Выполняет GET-запрос с опцией sink (тело пишется в файл).
     *   2. Проверяет HTTP-статус: успех — 200 или 206 (Partial Content).
     *   3. Если статус не успешный — удаляет временный файл и возвращает
     *      DownloadResult с ошибкой.
     *   4. При сетевой ошибке (Throwable) — возвращает DownloadResult
     *      с ошибкой, временный файл не трогает (Guzzle сам не создаёт
     *      его при ошибке до начала записи).
     *
     * @param string $url        URL для скачивания.
     * @param string $targetPath Путь к файлу, куда сохранить тело ответа.
     * @return DownloadResult Итог скачивания.
     */
    public function download(string $url, string $targetPath): DownloadResult
    {
        try {
            $response = $this->httpClient->get($url, [
                'allow_redirects' => true,
                'timeout' => $this->timeout,
                'http_errors' => false,
                'sink' => $targetPath,
            ]);
        } catch (Throwable $e) {
            Logger::log(
                "FileDownloader: сетевая ошибка при скачивании url={$url}: "
                . $e->getMessage()
            );

            return new DownloadResult(
                success: false,
                statusCode: 0,
                contentType: '',
                tempFilePath: null,
                error: 'Сетевая ошибка: ' . $e->getMessage(),
            );
        }

        $status = $response->getStatusCode();
        $contentType = $response->getHeaderLine('Content-Type');

        // 200 — обычный ответ, 206 — Partial Content (если сервер обработал Range).
        if ($status !== 200 && $status !== 206) {
            @unlink($targetPath);

            Logger::log(
                "FileDownloader: неуспешный HTTP-статус {$status} при скачивании url={$url}"
            );

            return new DownloadResult(
                success: false,
                statusCode: $status,
                contentType: $contentType,
                tempFilePath: null,
                error: "HTTP {$status} при скачивании файла",
            );
        }

        return new DownloadResult(
            success: true,
            statusCode: $status,
            contentType: $contentType,
            tempFilePath: $targetPath,
            error: null,
        );
    }
}