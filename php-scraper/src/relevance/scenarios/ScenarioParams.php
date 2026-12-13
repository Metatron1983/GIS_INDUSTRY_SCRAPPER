<?php

namespace GispScraper\relevance\scenarios;

/**
 * @file
 * Параметры документа из measure_scenarios.json в одном объекте.
 *
 * Разбирает ключи params один раз, чтобы сценарии и провайдеры не
 * выдёргивали их из массива каждый по-своему и не дублировали
 * проверки «пусто / FALSE / GISP_url».
 */

/**
 * Класс ScenarioParams — разобранные параметры документа.
 */
final class ScenarioParams
{
    /**
     * Ссылка на документ в правовой системе (эталон-система).
     * @var string
     */
    private string $documentUrl;

    /**
     * Ссылка на страницу стороннего сайта с файлами.
     * @var string
     */
    private string $targetUrl;

    /**
     * Список страниц стороннего сайта.
     * @var string[]
     */
    private array $targetUrls;

    /**
     * Ключевая фраза для поиска файлов или null (фильтр по названию).
     * @var string|null
     */
    private ?string $targetWords;

    /**
     * Запасная дата документа из JSON или null, если не задана.
     * @var string|null
     */
    private ?string $currentDocDate;

    /**
     * Ссылка на сайт правовой системы (в коде не используется).
     * @var string
     */
    private string $officialUrl;

    /**
     * Признак «это документ» для сценариев контентных страниц.
     * @var bool|null
     */
    private ?bool $isDoc;

    /**
     * Конструктор.
     *
     * @param string      $documentUrl    Ссылка на правовую систему.
     * @param string      $targetUrl      Ссылка на страницу сайта.
     * @param string|null $targetWords    Ключевая фраза или null.
     * @param string|null $currentDocDate Запасная дата или null.
     * @param string      $officialUrl    Сайт правовой системы.
     * @param bool|null   $isDoc          Признак документа.
     * @param string[]    $targetUrls     Список страниц сайта.
     */
    public function __construct(
        string $documentUrl,
        string $targetUrl,
        ?string $targetWords,
        ?string $currentDocDate,
        string $officialUrl,
        ?bool $isDoc,
        array $targetUrls = []
    ) {
        $this->documentUrl = $documentUrl;
        $this->targetUrl = $targetUrl;
        $this->targetWords = $targetWords;
        $this->currentDocDate = $currentDocDate;
        $this->officialUrl = $officialUrl;
        $this->isDoc = $isDoc;
        $this->targetUrls = $targetUrls !== []
            ? $targetUrls
            : ($targetUrl !== '' ? [$targetUrl] : []);
    }

    /**
     * Разбирает параметры документа из конфига JSON.
     *
     * @param array $documentConfig Конфиг документа из measure_scenarios.json.
     * @return self
     */
    public static function fromConfig(array $documentConfig): self
    {
        $params = $documentConfig['params'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }

        $targetRaw = $params['target_url'] ?? '';
        $targetUrls = [];
        if (is_array($targetRaw)) {
            foreach ($targetRaw as $url) {
                $url = trim((string) $url);
                if ($url !== '') {
                    $targetUrls[] = $url;
                }
            }
            $targetUrl = $targetUrls[0] ?? '';
        } else {
            $targetUrl = trim((string) $targetRaw);
            if ($targetUrl !== '') {
                $targetUrls[] = $targetUrl;
            }
        }

        return new self(
            trim((string) ($params['document_url'] ?? '')),
            $targetUrl,
            self::parseTargetWords($params['target_words'] ?? null),
            self::parseCurrentDocDate($params['current_doc_date'] ?? null),
            trim((string) ($params['official_url'] ?? '')),
            self::parseBool($params['is_doc'] ?? null),
            $targetUrls,
        );
    }

    /**
     * Ссылка на документ в правовой системе.
     *
     * @return string
     */
    public function getDocumentUrl(): string
    {
        return $this->documentUrl;
    }

    /**
     * Ссылка на страницу стороннего сайта.
     *
     * @return string
     */
    public function getTargetUrl(): string
    {
        return $this->targetUrl;
    }

    /**
     * Список страниц стороннего сайта.
     *
     * @return string[]
     */
    public function getTargetUrls(): array
    {
        return $this->targetUrls;
    }

    /**
     * Ключевая фраза для поиска файлов или null.
     *
     * @return string|null
     */
    public function getTargetWords(): ?string
    {
        return $this->targetWords;
    }

    /**
     * Запасная дата документа или null.
     *
     * @return string|null
     */
    public function getCurrentDocDate(): ?string
    {
        return $this->currentDocDate;
    }

    /**
     * Сайт правовой системы.
     *
     * @return string
     */
    public function getOfficialUrl(): string
    {
        return $this->officialUrl;
    }

    /**
     * Признак документа.
     *
     * @return bool|null
     */
    public function getIsDoc(): ?bool
    {
        return $this->isDoc;
    }

    /**
     * Разбирает is_doc: boolean, строки "true"/"false", иначе null.
     *
     * @param mixed $value Значение из JSON.
     * @return bool|null
     */
    private static function parseBool(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        $raw = strtolower(trim((string) $value));
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }

        return null;
    }

    /**
     * Разбирает target_words: строку FALSE, false и пустое — в null.
     *
     * @param mixed $value Значение из JSON.
     * @return string|null
     */
    private static function parseTargetWords(mixed $value): ?string
    {
        if ($value === null || $value === false || is_array($value)) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || strtoupper($raw) === 'FALSE') {
            return null;
        }

        return $raw;
    }

    /**
     * Разбирает current_doc_date: false, "FALSE", пустое — в null.
     *
     * @param mixed $value Значение из JSON.
     * @return string|null
     */
    private static function parseCurrentDocDate(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || strtoupper($raw) === 'FALSE') {
            return null;
        }

        return $raw;
    }
}
