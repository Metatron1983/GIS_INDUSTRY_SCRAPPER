<?php

namespace GispScraper\relevance\scenarios;

/**
 * @file
 * Выбор эталона для сценариев *_Link_DOC.
 *
 * Если params.document_url заполнен — эталон берётся из правовой
 * системы, иначе со страницы сайта. Правило одно для legal и
 * other_act, поэтому вынесено в отдельный поставщик.
 */
final class EtalonChoiceProvider implements ValueProviderInterface
{
    /**
     * Эталон из правовой системы.
     * @var ValueProviderInterface
     */
    private ValueProviderInterface $legalProvider;

    /**
     * Эталон со страницы сайта.
     * @var ValueProviderInterface
     */
    private ValueProviderInterface $pageProvider;

    /**
     * Конструктор.
     *
     * @param ValueProviderInterface $legalProvider Эталон из правовой системы.
     * @param ValueProviderInterface $pageProvider  Эталон со страницы сайта.
     */
    public function __construct(
        ValueProviderInterface $legalProvider,
        ValueProviderInterface $pageProvider
    ) {
        $this->legalProvider = $legalProvider;
        $this->pageProvider = $pageProvider;
    }

    /**
     * Выбирает поставщика по params.document_url и отдаёт значение.
     *
     * @param string $measureId      ID меры.
     * @param array  $documentConfig Конфиг документа из JSON.
     * @param array  $cardDocument   Данные документа из карточки ГИСП.
     * @return array{value: string|null, error: string|null, file_path: string|null, text: string|null, source_url: string|null, status: string|null, comment: string|null}
     */
    public function provide(string $measureId, array $documentConfig, array $cardDocument): array
    {
        $params = ScenarioParams::fromConfig($documentConfig);

        $provider = $params->getDocumentUrl() !== ''
            ? $this->legalProvider
            : $this->pageProvider;

        return $provider->provide($measureId, $documentConfig, $cardDocument);
    }
}
