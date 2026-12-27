<?php

namespace GispScraper\relevance\services;

use GispScraper\core\DateExtractor;
use GispScraper\relevance\interfaces\FileLinkCollectorInterface;
use GispScraper\helpers\Logger;
use GispScraper\scrapers\legalreference\helpers\UrlHelper;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @file
 * Универсальный сборщик ссылок на файлы со страницы внешнего сайта.
 *
 * Принимает HTML и набор критериев, возвращает массив абсолютных
 * URL файлов, которые нужно скачать для дальнейшей проверки дат.
 *
 * Не знает ни о правовых системах, ни о ГИСП, ни о конкретных
 * сайтах. Общее правило поиска для всех сценариев, где фильтр
 * задаётся params.target_words.
 *
 * Ссылка считается файловой по двум признакам:
 *   1. расширение файла в href (pdf, doc, docx, odt, rtf);
 *   2. типовой паттерн API-скачивания в href (/file/pdf, /download/,
 *      /getfile и подобные) — когда сервер отдаёт файл по URL без
 *      расширения.
 *
 * Поиск нужного файла по params.target_words (два этапа):
 *
 *   Этап 1 — вхождения фразы. Фраза ищется во всех текстовых узлах
 *   страницы. У каждого вхождения берётся текст после него (окно
 *   OCCURRENCE_WINDOW символов, в пределах блока и до следующего
 *   вхождения) и из него извлекаются дата и номер версии. Ссылки
 *   вхождения — файловая ссылка, в тексте которой стоит фраза, либо
 *   все файловые ссылки контейнера, стоящие после вхождения.
 *
 *   Этап 2 — выбор вхождения. Если у вхождений есть даты, побеждает
 *   вхождение с максимальной датой. Если дат нет, но есть версии —
 *   побеждает вхождение со старшей версией (8.0 > 5.0, сравнение
 *   числовое). Если нет ни дат, ни версий — берутся ссылки всех
 *   вхождений, в тексте которых стоит фраза (прежнее поведение).
 *   Несколько файлов у победившего вхождения возвращаются все:
 *   подмодель B скачает их и выберет файл с максимальной датой.
 *
 * Это закрывает две разные вёрстки одной и той же ситуации: фраза
 * сама является ссылкой («Устав агентства») и фраза стоит перед
 * ссылкой-кнопкой («Стандарт Фонда … (8.0) скачать»).
 *
 * Если params.target_words = false (булево) или "FALSE" (строка),
 * фильтрация идёт по названиям документа из карточки ГИСП
 * (full_title и document_name) — по тексту ссылки, атрибуту title
 * или basename URL, как раньше.
 *
 * Сигналы об ошибках (наружу бросается RuntimeException, оркестратор
 * ловит и превращает в errorComment):
 *   - «target_words не задан и оба названия из ГИСП пусты» — до
 *     разбора HTML;
 *   - «по target_words ничего не найдено» — после поиска;
 *   - «по названиям ГИСП ничего не найдено» — после фильтрации
 *     (когда target_words = false).
 *
 * Если HTML пришёл в не-UTF8 кодировке с meta charset=windows-1251,
 * вызывающий код должен заранее прогнать его через HtmlNormalizer —
 * иначе DOMCrawler испортит кириллицу в текстах и title.
 */

/**
 * Класс FileLinkCollector — сбор ссылок на файлы со страницы.
 */
final class FileLinkCollector implements FileLinkCollectorInterface
{
    /**
     * Расширения файлов, которые считаем документами.
     * @var string[]
     */
    private const FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'rtf'];

    /**
     * Типовые паттерны URL для скачивания файлов без расширения.
     * @var string[]
     */
    private const DOWNLOAD_URL_PATTERNS = [
        '/file/pdf',
        '/file/doc',
        '/file/docx',
        '/file/odt',
        '/file/rtf',
        '/download/',
        '/getfile',
        '/get_file',
        '/attach/',
        '/attachment/',
    ];

    /**
     * Сколько символов текста после вхождения фразы просматривать
     * на дату и версию.
     */
    private const OCCURRENCE_WINDOW = 250;

    /**
     * Сколько блоковых уровней подниматься в поисках контейнера,
     * в котором стоят ссылки вхождения.
     */
    private const CONTAINER_MAX_LEVELS = 4;

    /**
     * Максимум файловых ссылок, забираемых у одного вхождения.
     * Нужен, чтобы контейнер-«простыня» не отдал все ссылки страницы.
     */
    private const MAX_LINKS_PER_OCCURRENCE = 6;

    /**
     * Теги, которые считаются блоками при поиске контекста.
     * @var string[]
     */
    private const BLOCK_TAGS = [
        'div', 'p', 'li', 'td', 'th', 'tr', 'dd', 'dt', 'section',
        'article', 'header', 'footer', 'ul', 'ol', 'table', 'tbody',
        'thead', 'blockquote', 'main', 'aside', 'nav', 'form',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    ];

    /**
     * Извлекатель дат (дата и версия в тексте рядом с фразой).
     * @var DateExtractor
     */
    private DateExtractor $dateExtractor;

    /**
     * Конструктор.
     *
     * @param DateExtractor $dateExtractor Извлекатель дат и версий.
     */
    public function __construct(DateExtractor $dateExtractor)
    {
        $this->dateExtractor = $dateExtractor;
    }

    /**
     * Собирает абсолютные URL файлов со страницы.
     *
     * @param string       $html         HTML-код страницы.
     * @param string       $baseUrl      Базовый URL страницы (для преобразования относительных ссылок).
     * @param string|false $targetWords  Ключевая фраза для фильтрации или false.
     * @param string       $fullTitle    Полное название документа из карточки ГИСП.
     * @param string       $documentName Короткое название документа из карточки ГИСП.
     * @return string[] Массив абсолютных URL (уникальные, без дублей).
     * @throws RuntimeException Если сценарий нарушен или файлы не найдены.
     */
    public function collect(
        string $html,
        string $baseUrl,
        $targetWords,
        string $fullTitle,
        string $documentName
    ): array {
        // Проверка сценария — до разбора HTML.
        $useTargetWords = $this->isTargetWordsString($targetWords);

        if (!$useTargetWords && $fullTitle === '' && $documentName === '') {
            throw new RuntimeException(
                'Сценарий нарушен: params.target_words не задан (FALSE), '
                . 'а в карточке ГИСП отсутствуют full_title и document_name. '
                . 'Искать файлы не по чему.'
            );
        }

        $crawler = new Crawler($html);

        // Разбор страницы в порядке документа: текстовые узлы и файловые ссылки.
        $document = $crawler->getNode(0) !== null
            ? $crawler->getNode(0)->ownerDocument
            : null;

        if ($document === null) {
            throw new RuntimeException('Не удалось разобрать HTML страницы: документ пуст.');
        }

        $root = $document->getElementsByTagName('body')->item(0) ?? $document->documentElement;
        if ($root === null) {
            throw new RuntimeException('Не удалось разобрать HTML страницы: нет тела документа.');
        }

        $order = 0;
        /** @var array<int, array{order: int, node: \DOMText}> $textNodes */
        $textNodes = [];
        /** @var array<int, array{order: int, url: string, element: \DOMElement}> $linkNodes */
        $linkNodes = [];
        $this->collectNodes($root, $baseUrl, $order, $textNodes, $linkNodes);

        // Ветка «фильтр по названиям из ГИСП» — прежнее поведение без изменений.
        if (!$useTargetWords) {
            return $this->collectByName($linkNodes, $fullTitle, $documentName);
        }

        $needles = $this->buildNeedles((string) $targetWords, '', '', true);

        // ЭТАП 1. Вхождения фразы и их кандидаты (дата/версия + ссылки).
        /** @var array<int, array{date: ?string, version: ?string, links: string[]}> $candidates */
        $candidates = [];
        foreach ($textNodes as $index => $textNode) {
            $text = (string) $textNode['node']->nodeValue;
            if ($text === '') {
                continue;
            }

            foreach ($needles as $needle) {
                if ($needle === '') {
                    continue;
                }

                $offset = 0;
                while (($position = mb_stripos($text, $needle, $offset, 'UTF-8')) !== false) {
                    $afterPhrase = $position + mb_strlen($needle, 'UTF-8');
                    $window = $this->textAfterOccurrence($textNodes, $index, $afterPhrase, $needles);
                    $links = $this->linksForOccurrence(
                        $textNode['node'],
                        $textNode['order'],
                        $linkNodes,
                        $baseUrl
                    );

                    if ($links !== []) {
                        $candidates[] = [
                            'date' => $this->dateExtractor->extractFromText($window),
                            'version' => $this->extractVersion($window),
                            'links' => $links,
                        ];
                    }

                    $offset = $afterPhrase;
                }
            }
        }

        // Прежние строгие совпадения (текст ссылки, title, имя файла)
        // добавляем кандидатом без даты и версии: они нужны, когда
        // рядом с фразой нет ни даты, ни версии.
        $strict = $this->collectByStrictMatch($linkNodes, (string) $targetWords);
        if ($strict !== []) {
            $candidates[] = ['date' => null, 'version' => null, 'links' => $strict];
        }

        // ЭТАП 2. Выбор вхождения.
        $urls = $this->chooseByDateOrVersion($candidates);

        if ($urls === []) {
            throw new RuntimeException(
                "По ключевой фразе '" . (string) $targetWords . "' "
                . 'файлы на странице не найдены.'
            );
        }

        foreach ($urls as $url) {
            Logger::log("FileLinkCollector: выбрана ссылка {$url}");
        }

        return $urls;
    }

    /**
     * Рекурсивно обходит DOM и собирает текстовые узлы и файловые
     * ссылки в порядке документа.
     *
     * @param \DOMNode $node     Текущий узел.
     * @param string   $baseUrl  Базовый URL страницы.
     * @param int      $order    Счётчик порядка (по ссылке).
     * @param array    $textNodes Накопитель текстовых узлов.
     * @param array    $linkNodes Накопитель файловых ссылок.
     * @return void
     */
    private function collectNodes(
        \DOMNode $node,
        string $baseUrl,
        int &$order,
        array &$textNodes,
        array &$linkNodes
    ): void {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement
                && strtolower($child->tagName) === 'a'
                && $child->hasAttribute('href')
            ) {
                $url = $this->fileUrl($child, $baseUrl);
                if ($url !== null) {
                    $linkNodes[] = ['order' => $order, 'url' => $url, 'element' => $child];
                }
            }

            if ($child instanceof \DOMText) {
                $value = (string) $child->nodeValue;
                if (trim($value) !== '') {
                    $textNodes[] = ['order' => $order, 'node' => $child];
                }
            }

            $order++;

            if ($child->hasChildNodes()) {
                $this->collectNodes($child, $baseUrl, $order, $textNodes, $linkNodes);
            }
        }
    }

    /**
     * Возвращает текст после вхождения фразы: остаток текущего
     * текстового узла и следующие текстовые узлы того же блока, пока
     * не набралось OCCURRENCE_WINDOW символов или не началось
     * следующее вхождение фразы.
     *
     * @param array  $textNodes  Все текстовые узлы в порядке документа.
     * @param int    $index      Индекс текущего текстового узла.
     * @param int    $startChar  Позиция после фразы в символах.
     * @param array  $needles    Искомые фразы.
     * @return string Текст для извлечения даты и версии.
     */
    private function textAfterOccurrence(array $textNodes, int $index, int $startChar, array $needles): string
    {
        $text = (string) $textNodes[$index]['node']->nodeValue;
        $window = mb_substr($text, $startChar, null, 'UTF-8');

        $block = $this->blockAncestor($textNodes[$index]['node']);
        $count = count($textNodes);

        for ($i = $index + 1; $i < $count; $i++) {
            if (mb_strlen($window, 'UTF-8') >= self::OCCURRENCE_WINDOW) {
                break;
            }

            $nextNode = $textNodes[$i]['node'];
            if ($block !== null && !$this->isInside($block, $nextNode)) {
                break;
            }

            $nextText = (string) $nextNode->nodeValue;

            // Не подмешивать текст следующего вхождения: иначе к дате
            // одного документа приклеится дата соседнего.
            $cut = $this->firstNeedlePosition($nextText, $needles);
            if ($cut !== null) {
                $window .= ' ' . mb_substr($nextText, 0, $cut, 'UTF-8');
                break;
            }

            $window .= ' ' . $nextText;
        }

        return mb_substr($window, 0, self::OCCURRENCE_WINDOW, 'UTF-8');
    }

    /**
     * Ссылки, относящиеся к вхождению фразы.
     *
     * Если фраза стоит внутри файловой ссылки — это она сама.
     * Иначе — файловые ссылки контейнера, стоящие после вхождения.
     *
     * @param \DOMText $textNode Текстовый узел с вхождением.
     * @param int      $order    Порядок вхождения в документе.
     * @param array    $linkNodes Все файловые ссылки страницы.
     * @param string   $baseUrl  Базовый URL страницы.
     * @return string[] Абсолютные URL.
     */
    private function linksForOccurrence(\DOMText $textNode, int $order, array $linkNodes, string $baseUrl): array
    {
        $anchor = $this->anchorAncestor($textNode, $baseUrl);
        if ($anchor !== null) {
            return [$anchor];
        }

        $container = $this->containerWithLinks($textNode, $order, $linkNodes);
        if ($container === null) {
            return [];
        }

        $urls = [];
        foreach ($linkNodes as $link) {
            if ($link['order'] <= $order || !$this->isInside($container, $link['element'])) {
                continue;
            }

            $urls[$link['url']] = true;

            if (count($urls) >= self::MAX_LINKS_PER_OCCURRENCE) {
                break;
            }
        }

        return array_keys($urls);
    }

    /**
     * Ближайший предок-ссылка с файловым href.
     *
     * @param \DOMText $textNode Текстовый узел.
     * @param string   $baseUrl  Базовый URL страницы.
     * @return string|null Абсолютный URL или null.
     */
    private function anchorAncestor(\DOMText $textNode, string $baseUrl): ?string
    {
        $current = $textNode->parentNode;

        while ($current instanceof \DOMElement) {
            if (strtolower($current->tagName) === 'a' && $current->hasAttribute('href')) {
                $url = $this->fileUrl($current, $baseUrl);
                if ($url !== null) {
                    return $url;
                }
            }
            $current = $current->parentNode;
        }

        return null;
    }

    /**
     * Ближайший предок, внутри которого есть файловая ссылка после
     * вхождения.
     *
     * @param \DOMText $textNode  Текстовый узел с вхождением.
     * @param int      $order     Порядок вхождения.
     * @param array    $linkNodes Все файловые ссылки страницы.
     * @return \DOMElement|null Контейнер или null.
     */
    private function containerWithLinks(\DOMText $textNode, int $order, array $linkNodes): ?\DOMElement
    {
        $current = $textNode->parentNode;
        $level = 0;

        while ($current instanceof \DOMElement && $level < self::CONTAINER_MAX_LEVELS) {
            foreach ($linkNodes as $link) {
                if ($link['order'] > $order && $this->isInside($current, $link['element'])) {
                    return $current;
                }
            }

            $current = $current->parentNode;
            $level++;
        }

        return null;
    }

    /**
     * Ближайший блоковый предок узла.
     *
     * @param \DOMNode $node Узел.
     * @return \DOMElement|null Блоковый предок или null.
     */
    private function blockAncestor(\DOMNode $node): ?\DOMElement
    {
        $current = $node->parentNode;

        while ($current instanceof \DOMElement) {
            if (in_array(strtolower($current->tagName), self::BLOCK_TAGS, true)) {
                return $current;
            }
            $current = $current->parentNode;
        }

        return null;
    }

    /**
     * Проверяет, что узел $node вложен в $ancestor.
     *
     * @param \DOMNode $ancestor Предполагаемый предок.
     * @param \DOMNode $node     Проверяемый узел.
     * @return bool
     */
    private function isInside(\DOMNode $ancestor, \DOMNode $node): bool
    {
        $current = $node;

        while ($current !== null) {
            if ($current === $ancestor) {
                return true;
            }
            $current = $current->parentNode;
        }

        return false;
    }

    /**
     * Позиция первого вхождения любой фразы в тексте.
     *
     * @param string $text    Текст.
     * @param array  $needles Фразы (в нижнем регистре).
     * @return int|null Позиция в символах или null.
     */
    private function firstNeedlePosition(string $text, array $needles): ?int
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $found = null;

        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }

            $position = mb_strpos($lower, $needle, 0, 'UTF-8');
            if ($position === false) {
                continue;
            }

            if ($found === null || $position < $found) {
                $found = $position;
            }
        }

        return $found;
    }

    /**
     * Выбирает ссылки по датам и версиям вхождений.
     *
     * Приоритет: максимальная дата; если дат нет — старшая версия;
     * если нет ни дат, ни версий — ссылки всех вхождений (прежнее
     * поведение «фраза в тексте ссылки»).
     *
     * @param array $candidates Кандидаты вхождений.
     * @return string[] Абсолютные URL.
     */
    private function chooseByDateOrVersion(array $candidates): array
    {
        $dated = [];
        foreach ($candidates as $candidate) {
            if ($candidate['date'] !== null) {
                $dated[] = $candidate;
            }
        }

        if ($dated !== []) {
            usort($dated, static fn (array $a, array $b): int => strcmp((string) $a['date'], (string) $b['date']));

            $best = end($dated);

            return $best['links'];
        }

        $versioned = [];
        foreach ($candidates as $candidate) {
            if ($candidate['version'] !== null) {
                $versioned[] = $candidate;
            }
        }

        if ($versioned !== []) {
            usort(
                $versioned,
                fn (array $a, array $b): int => $this->compareVersions((string) $a['version'], (string) $b['version'])
            );

            $best = end($versioned);

            return $best['links'];
        }

        $urls = [];
        foreach ($candidates as $candidate) {
            foreach ($candidate['links'] as $url) {
                $urls[$url] = true;
            }
        }

        return array_keys($urls);
    }

    /**
     * Сравнивает номера версий числово: 8.0 > 5.0, 10.1 > 8.9.
     *
     * @param string $a Первая версия.
     * @param string $b Вторая версия.
     * @return int -1, 0 или 1.
     */
    private function compareVersions(string $a, string $b): int
    {
        $partsA = explode('.', str_replace(',', '.', $a));
        $partsB = explode('.', str_replace(',', '.', $b));
        $length = max(count($partsA), count($partsB));

        for ($i = 0; $i < $length; $i++) {
            $numberA = (int) ($partsA[$i] ?? 0);
            $numberB = (int) ($partsB[$i] ?? 0);

            if ($numberA !== $numberB) {
                return $numberA <=> $numberB;
            }
        }

        return 0;
    }

    /**
     * Извлекает номер версии из текста рядом с фразой.
     *
     * Сначала ищется номер в скобках вида «(8.0)» — так версия стоит
     * в заголовках стандартов. Затем — по ключевым словам
     * («версия», «редакция») через DateExtractor::getVersion().
     * Дата в скобках («(24.05.2021)») версией не считается.
     *
     * @param string $text Текст после фразы.
     * @return string|null Номер версии или null.
     */
    private function extractVersion(string $text): ?string
    {
        $head = mb_substr($text, 0, 120, 'UTF-8');

        if (preg_match('/\(\s*(\d{1,3}[.,]\d{1,3})\s*\)/u', $head, $matches)) {
            return str_replace(',', '.', $matches[1]);
        }

        $version = $this->dateExtractor->getVersion($head);
        if ($version !== null && preg_match('/^\d+(?:[.,]\d+)*$/', $version)) {
            return str_replace(',', '.', $version);
        }

        return null;
    }

    /**
     * Ветка фильтра по названиям документа из ГИСП
     * (params.target_words = false / "FALSE").
     *
     * @param array  $linkNodes    Все файловые ссылки страницы.
     * @param string $fullTitle    Полное название из ГИСП.
     * @param string $documentName Короткое название из ГИСП.
     * @return string[] Абсолютные URL.
     * @throws RuntimeException Если ничего не найдено.
     */
    private function collectByName(array $linkNodes, string $fullTitle, string $documentName): array
    {
        $needles = $this->buildNeedles('', $fullTitle, $documentName, false);

        $urls = [];
        foreach ($linkNodes as $link) {
            if ($this->matchesTarget($link['element'], $link['url'], $needles)) {
                $urls[$link['url']] = true;
            }
        }

        if ($urls === []) {
            $parts = [];
            if ($fullTitle !== '') {
                $parts[] = "'{$fullTitle}'";
            }
            if ($documentName !== '') {
                $parts[] = "'{$documentName}'";
            }
            $needlesText = implode(' или ', $parts);

            throw new RuntimeException(
                "По названиям документов из ГИСП ({$needlesText}) "
                . 'файлы на странице не найдены.'
            );
        }

        return array_keys($urls);
    }

    /**
     * Строгие совпадения по ключевой фразе: текст ссылки, title,
     * имя файла.
     *
     * @param array  $linkNodes  Все файловые ссылки страницы.
     * @param string $targetWords Ключевая фраза.
     * @return string[] Абсолютные URL.
     */
    private function collectByStrictMatch(array $linkNodes, string $targetWords): array
    {
        $needles = $this->buildNeedles($targetWords, '', '', true);

        $urls = [];
        foreach ($linkNodes as $link) {
            if ($this->matchesTarget($link['element'], $link['url'], $needles)) {
                $urls[$link['url']] = true;
            }
        }

        return array_keys($urls);
    }

    /**
     * Проверяет совпадение фраз с текстом ссылки, title или basename.
     *
     * @param \DOMElement $element Узел <a>.
     * @param string      $url     Абсолютный URL.
     * @param array       $needles Фразы (в нижнем регистре).
     * @return bool
     */
    private function matchesTarget(\DOMElement $element, string $url, array $needles): bool
    {
        $text = mb_strtolower(trim((string) $element->textContent), 'UTF-8');
        $title = mb_strtolower(trim((string) $element->getAttribute('title')), 'UTF-8');
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $baseName = mb_strtolower(basename($path), 'UTF-8');

        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }

            if (
                ($text !== '' && str_contains($text, $needle))
                || ($title !== '' && str_contains($title, $needle))
                || ($baseName !== '' && str_contains($baseName, $needle))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Собирает фразы для сравнения: target_words или названия из ГИСП.
     *
     * @param string $targetWords  Ключевая фраза.
     * @param string $fullTitle    Полное название из ГИСП.
     * @param string $documentName Короткое название из ГИСП.
     * @param bool   $useTargetWords Использовать target_words.
     * @return string[] Фразы в нижнем регистре.
     */
    private function buildNeedles(
        string $targetWords,
        string $fullTitle,
        string $documentName,
        bool $useTargetWords
    ): array {
        $needles = [];

        if ($useTargetWords) {
            $needles[] = mb_strtolower(trim($targetWords), 'UTF-8');
        } else {
            if ($fullTitle !== '') {
                $needles[] = mb_strtolower($fullTitle, 'UTF-8');
            }
            if ($documentName !== '') {
                $needles[] = mb_strtolower($documentName, 'UTF-8');
            }
        }

        return array_values(array_filter($needles, static fn (string $needle): bool => $needle !== ''));
    }

    /**
     * Возвращает абсолютный URL, если ссылка ведёт на файл.
     *
     * @param \DOMElement $element Узел <a>.
     * @param string      $baseUrl Базовый URL страницы.
     * @return string|null Абсолютный URL или null.
     */
    private function fileUrl(\DOMElement $element, string $baseUrl): ?string
    {
        $href = (string) $element->getAttribute('href');
        if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'javascript:')) {
            return null;
        }

        $absolute = UrlHelper::toAbsoluteUrl($href, $baseUrl);

        return $this->looksLikeFileUrl($absolute) ? $absolute : null;
    }

    /**
     * Проверяет, что URL похож на файл: расширение или типовой
     * паттерн скачивания.
     *
     * @param string $url Абсолютный URL.
     * @return bool true, если URL похож на файл.
     */
    private function looksLikeFileUrl(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $pathLower = rtrim(strtolower($path), '/');

        // Расширение в пути: /file.pdf или служебный сегмент /pdf.
        foreach (self::FILE_EXTENSIONS as $ext) {
            if (
                str_ends_with($pathLower, '.' . $ext)
                || str_ends_with($pathLower, '/' . $ext)
            ) {
                return true;
            }
        }

        // Типовой паттерн API-скачивания
        $urlLower = strtolower($url);
        foreach (self::DOWNLOAD_URL_PATTERNS as $pattern) {
            if (str_contains($urlLower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверяет, что target_words — значащая строка (не false,
     * не "FALSE", не пустая).
     *
     * @param mixed $targetWords Значение из params.
     * @return bool true, если это значащая строка для фильтра.
     */
    private function isTargetWordsString($targetWords): bool
    {
        if ($targetWords === false) {
            return false;
        }
        if (!is_string($targetWords)) {
            return false;
        }
        if ($targetWords === '' || $targetWords === 'FALSE') {
            return false;
        }
        return true;
    }
}
