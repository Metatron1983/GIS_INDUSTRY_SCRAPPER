<?php

namespace GispScraper\relevance\services;

/**
 * @file
 * Поставщик даты, которая уже была извлечена из документа выше по
 * стеку (в модуле scrapers/gisp при обходе карточки ГИСП).
 *
 * Не читает файлы, не извлекает даты, не парсит HTML. Просто
 * возвращает готовое значение из пакета $cardDocument — поля
 * extracted_date, которое gisp-модуль записал в таблицу documents
 * и передал в relevance-модуль через MeasureProcessor.
 *
 * Используется сценариями offline_update_*, где первичный документ
 * уже скачан и дата из него извлечена заранее (например,
 * legal_act_offline_update_GISP). В сценариях, где дату нужно
 * добыть самостоятельно (legal_act_offline_update_Link и т.п.),
 * этот провайдер не используется.
 *
 * Не знает, откуда именно взялась дата — из ГИСП, из внешнего
 * сайта, из правовой системы. Это забота того, кто формировал
 * $cardDocument. Провайдер лишь предоставляет единый способ
 * получить готовое значение.
 */

/**
 * Класс ExtractedDateProvider — поставщик заранее извлечённой даты.
 */
final class ExtractedDateProvider
{
    /**
     * Возвращает дату из cardDocument['extracted_date'].
     *
     * Если поле отсутствует, пустое или null — возвращает null.
     * Оркестратор сценария сам решает, что делать с null:
     * сформировать ошибку через RelevanceResultBuilder::buildError()
     * или обработать иначе.
     *
     * @param array $cardDocument Данные документа из карточки ГИСП
     *                            (ключи: document_name, full_title,
     *                            file_path, extracted_date).
     * @return string|null Дата в формате Y-m-d или null, если дата
     *                     не была извлечена.
     */
    public function resolve(array $cardDocument): ?string
    {
        $date = $cardDocument['extracted_date'] ?? null;

        if ($date === null) {
            return null;
        }

        $date = (string) $date;

        return $date === '' ? null : $date;
    }
}
