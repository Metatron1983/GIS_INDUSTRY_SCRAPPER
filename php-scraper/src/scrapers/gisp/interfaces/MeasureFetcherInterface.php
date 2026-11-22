<?php

/**
 * @file
 * Содержит интерфейс MeasureFetcherInterface для получения списка мер поддержки.
 */

namespace GispScraper\scrapers\gisp\interfaces;

/**
 * Интерфейс MeasureFetcherInterface
 *
 * Определяет метод для получения списка мер на указанной странице.
 * Реализации должны обрабатывать пагинацию и возвращать массив с данными о мерах.
 * Единый контракт позволяет подменять реализацию для разных источников.
 */
interface MeasureFetcherInterface
{
    /**
     * Получает список мер для указанной страницы.
     *
     * @param int $page Номер страницы (начиная с 1)
     * @return array{
     *     count: int,                          // Количество найденных мер на странице
     *     items: array<int, array{             // Массив мер
     *         id: string,                      // Идентификатор меры
     *         title: string,                   // Название меры
     *         url: string                      // Относительный URL детальной страницы
     *     }>
     * }
     */
    public function getMeasureList(int $page): array;
}