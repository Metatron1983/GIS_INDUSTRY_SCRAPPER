<?php

namespace GispScraper\relevance\scenarios\legal_act_online_update;

use GispScraper\infrastructure\LegalSystemProviderFactory;
use GispScraper\relevance\interfaces\ParserInterface;
use GispScraper\relevance\interfaces\ScenarioFactoryInterface;
use InvalidArgumentException;

/**
 * @file
 * Фабрика сценария legal_act_online_update.
 *
 * Сценарий обслуживает четыре правовые системы. Система определяется
 * по params.document_url, иначе по GISP_url; для неизвестного URL
 * выбрасывается InvalidArgumentException.
 */
final class LegalActOnlineUpdateFactory implements ScenarioFactoryInterface
{
    /**
     * Фабрика провайдеров правовых систем.
     * @var LegalSystemProviderFactory
     */
    private LegalSystemProviderFactory $legalSystemProviderFactory;

    /**
     * Конструктор.
     *
     * @param LegalSystemProviderFactory $legalSystemProviderFactory Провайдеры C.
     */
    public function __construct(LegalSystemProviderFactory $legalSystemProviderFactory)
    {
        $this->legalSystemProviderFactory = $legalSystemProviderFactory;
    }

    /**
     * Создаёт парсер правовой системы, определённой по URL.
     *
     * @param array $documentConfig Конфиг документа из JSON.
     * @return ParserInterface
     * @throws InvalidArgumentException Если система не распознана.
     */
    public function create(array $documentConfig = []): ParserInterface
    {
        $url = (string) ($documentConfig['params']['document_url'] ?? '');
        if ($url === '') {
            $url = (string) ($documentConfig['GISP_url'] ?? '');
        }

        $system = $this->legalSystemProviderFactory->detect($url);
        $parser = $system !== null
            ? $this->legalSystemProviderFactory->create($system)
            : null;

        if ($parser === null) {
            throw new InvalidArgumentException(
                "Не удалось определить правовую систему по URL '{$url}' "
                    . 'для сценария legal_act_online_update.'
            );
        }

        return $parser;
    }
}
