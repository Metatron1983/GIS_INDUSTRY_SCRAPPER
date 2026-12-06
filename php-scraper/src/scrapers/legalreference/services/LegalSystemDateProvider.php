<?php

namespace GispScraper\scrapers\legalreference\services;

use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\scrapers\legalreference\dto\LegalSystemDateResult;
use GispScraper\scrapers\legalreference\parsers\consultant\ConsultantOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\garant\GarantOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\kodeks\KodeksOnlineUpdateParser;
use GispScraper\scrapers\legalreference\parsers\pravo\PravoOnlineUpdateParser;

/**
 * @file
 * Поставщик даты редакции из правовой системы (эталона) по URL.
 *
 * Общий компонент для всех offline_update-сценариев, которым нужно
 * получить дату актуальной редакции НПА из правовой системы для
 * сравнения с датой первичного источника:
 *
 *   - legal_act_offline_update_GISP;
 *   - legal_act_offline_update_Link;
 *   - legal_act_offline_update_Link_DOC (в части эталона);
 *   - любые будущие offline_update-сценарии с эталоном из правовой.
 *
 * Логика:
 *   1. Берёт params.document_url из конфигурации документа. Параметр
 *      обязателен: без него не знаем, куда идти. Если пуст — ошибка.
 *   2. Определяет правовую систему через LegalSystemDetector по
 *      домену document_url.
 *   3. Вызывает соответствующий online-парсер: Consultant, Garant,
 *      Kodeks или Pravo. Каждый из них уже умеет загружать страницу
 *      правовой системы, извлекать дату и текст, обрабатывать ошибки.
 *   4. Упаковывает результат в LegalSystemDateResult: либо дата,
 *      текст и sourceUrl, либо errorComment.
 *
 * Не скачивает файлы, не работает с ГИСП, не сравнивает даты. Не
 * знает, откуда пришла дата первичного источника. Единственная
 * ответственность — «сходить в правовую систему и достать дату
 * эталона».
 *
 * Сценарий, под которым вызываются online-парсеры, подменяется на
 * legal_act_online_update, чтобы каждый парсер работал в своём
 * контракте и не писал чужой сценарий в DTO. Это технический приём,
 * не влияющий на бизнес-логику: сценарий итогового DTO задаёт
 * оркестратор offline_update-сценария.
 */

/**
 * Класс LegalSystemDateProvider — получение даты редакции из правовой системы.
 */
final class LegalSystemDateProvider
{
    /**
     * Определитель правовой системы по домену URL.
     * @var LegalSystemDetector
     */
    private LegalSystemDetector $legalSystemDetector;

    /**
     * Парсер online-сценария для Консультанта.
     * @var ConsultantOnlineUpdateParser
     */
    private ConsultantOnlineUpdateParser $consultantParser;

    /**
     * Парсер online-сценария для Гаранта.
     * @var GarantOnlineUpdateParser
     */
    private GarantOnlineUpdateParser $garantParser;

    /**
     * Парсер online-сценария для Кодекса.
     * @var KodeksOnlineUpdateParser
     */
    private KodeksOnlineUpdateParser $kodeksParser;

    /**
     * Парсер online-сценария для pravo.gov.ru.
     * @var PravoOnlineUpdateParser
     */
    private PravoOnlineUpdateParser $pravoParser;

    /**
     * Конструктор.
     *
     * @param LegalSystemDetector         $legalSystemDetector Определитель системы по URL.
     * @param ConsultantOnlineUpdateParser $consultantParser   Парсер Консультанта.
     * @param GarantOnlineUpdateParser     $garantParser       Парсер Гаранта.
     * @param KodeksOnlineUpdateParser     $kodeksParser       Парсер Кодекса.
     * @param PravoOnlineUpdateParser      $pravoParser        Парсер pravo.gov.ru.
     */
    public function __construct(
        LegalSystemDetector $legalSystemDetector,
        ConsultantOnlineUpdateParser $consultantParser,
        GarantOnlineUpdateParser $garantParser,
        KodeksOnlineUpdateParser $kodeksParser,
        PravoOnlineUpdateParser $pravoParser
    ) {
        $this->legalSystemDetector = $legalSystemDetector;
        $this->consultantParser = $consultantParser;
        $this->garantParser = $garantParser;
        $this->kodeksParser = $kodeksParser;
        $this->pravoParser = $pravoParser;
    }

    /**
     * Получает дату редакции из правовой системы по params.document_url.
     *
     * @param string $measureId      ID меры в ГИСП.
     * @param array  $documentConfig Данные документа из JSON
     *                               (ключи: GISP_url, scenario, params).
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return LegalSystemDateResult Результат: дата, текст, sourceUrl
     *                               или errorComment.
     */
    public function resolve(
        string $measureId,
        array $documentConfig,
        array $cardDocument
    ): LegalSystemDateResult {
        // ШАГ 1. Проверка params.document_url
        $documentUrl = (string) ($documentConfig['params']['document_url'] ?? '');
        if ($documentUrl === '') {
            return new LegalSystemDateResult(
                date: null,
                textContent: null,
                sourceUrl: null,
                errorComment: 'params.document_url не задан — правовая система не определена',
            );
        }

        // ШАГ 2. Определение правовой системы по домену URL
        $system = $this->legalSystemDetector->detect($documentUrl);

        $parser = match ($system) {
            'consultant' => $this->consultantParser,
            'garant'     => $this->garantParser,
            'kodeks'     => $this->kodeksParser,
            'pravo'      => $this->pravoParser,
            default      => null,
        };

        if ($parser === null) {
            return new LegalSystemDateResult(
                date: null,
                textContent: null,
                sourceUrl: null,
                errorComment: "Не удалось определить правовую систему по document_url '{$documentUrl}'",
            );
        }

        // ШАГ 3. Вызов online-парсера с подменой сценария
        $onlineConfig = $documentConfig;
        $onlineConfig['scenario'] = 'legal_act_online_update';

        $onlineResult = $parser->parse($measureId, $onlineConfig, $cardDocument);

        // ШАГ 4. Проверка результата
        if ($onlineResult->status === DocumentRelevanceResult::STATUS_ERROR) {
            return new LegalSystemDateResult(
                date: null,
                textContent: null,
                sourceUrl: null,
                errorComment: 'Ошибка при получении даты из правовой системы: '
                    . (string) $onlineResult->comment,
            );
        }

        // Статус детектора передаём наружу: он сильнее сравнения дат.
        // Документ, который утратил силу или отменён, не может считаться
        // актуальным, даже если даты совпали.
        $status = $onlineResult->status;
        $comment = $onlineResult->comment;
        $date = $onlineResult->dateFromTarget;

        // Дата не извлечена, а документ действует — ошибка, как раньше.
        // Если документ не действует, дата не обязательна: решение
        // принимает оркестратор сценария по статусу.
        if ($date === null && $status === DocumentRelevanceResult::STATUS_ACTUAL) {
            return new LegalSystemDateResult(
                date: null,
                textContent: null,
                sourceUrl: null,
                errorComment: 'Дата актуальной редакции из правовой системы не извлечена',
                status: $status,
                comment: $comment,
            );
        }

        return new LegalSystemDateResult(
            date: $date,
            textContent: $onlineResult->textContent,
            sourceUrl: $documentUrl,
            errorComment: null,
            status: $status,
            comment: $comment,
        );
    }
}
