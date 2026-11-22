<?php

namespace GispScraper\compare;

/**
 * @file
 * Реализует взаимодействие с YandexGPT API для сравнения текстов карточки
 * и документа. Формирует промпт, отправляет запрос и парсит JSON-ответ.
 * Временно не используется (диагностический режим), но зарезервирован.
 */

use Tigusigalpa\YandexGPT\YandexGPTClient;
use Tigusigalpa\YandexGPT\Completion\Completion;

/**
 * Класс LLMComparator инкапсулирует логику вызова YandexGPT.
 * Принимает текст карточки и документа, строит промпт с требованием JSON-ответа,
 * отправляет через SDK и извлекает расхождения (missing_in_document,
 * missing_in_card, contradiction) и сводку.
 * В текущей версии может работать, но вызов отключён на уровне Comparator.
 */
class LLMComparator
{
    private $client;
    private $modelUri;

    /**
     * @param array $config Конфигурация YandexGPT: api_key, folder_id, model
     */
    public function __construct()
    {
        $config = require __DIR__ . '/../../config/config.php';
        $this->client = new YandexGPTClient($config['yandex']['api_key'], $config['yandex']['folder_id']);
        $this->modelUri = "gpt://" . $config['yandex']['folder_id'] . "/" . $config['yandex']['model'] . "/latest";
    }

    /**
     * Сравнивает текст карточки меры и текст документа через YandexGPT.
     * Возвращает массив с расхождениями и краткую сводку.
     *
     * @param string $cardText Текст карточки меры (объединённые разделы: назначение, требования и т.д.)
     * @param string $docText  Текст документа (извлечённый из файла)
     * @param string $title    Название меры (используется для контекста в промпте)
     *
     * @return array{
     *     discrepancies: array<array{type: string, fragment: string, description: string}>, // список расхождений
     *     summary: string,                                                                   // краткая сводка
     *     error?: string                                                                     // описание ошибки, если произошла
     * }
     */
    public function compare($cardText, $docText, $title = '')
    {
        if (empty(trim($cardText))) return ['error' => 'Пустая карточка'];
        if (empty(trim($docText))) return ['error' => 'Пустой документ'];

        $cardText = mb_substr($cardText, 0, 2500);
        $docText = mb_substr($docText, 0, 4000);

        $prompt = "Сравни тексты и найди расхождения:\n\n";
        $prompt .= "### Карточка меры поддержки (назначение, требования, документы, порядок):\n{$cardText}\n\n";
        $prompt .= "### Текст нормативного документа:\n{$docText}\n\n";
        $prompt .= "Ответь строго в формате JSON:\n";
        $prompt .= "{\"discrepancies\":[{\"type\":\"missing_in_document\"|\"missing_in_card\"|\"contradiction\",\"fragment\":\"...\",\"description\":\"...\"}],\"summary\":\"...\"}";

        $completion = (new Completion())
            ->setModelUri($this->modelUri)
            ->addText([
                ['role' => Completion::SYSTEM, 'text' => 'Ты — эксперт по анализу нормативных документов. Отвечай только JSON.'],
                ['role' => Completion::USER, 'text' => $prompt]
            ])
            ->setTemperature(0.1)
            ->setMaxTokens(4000);

        $result = json_decode($this->client->request($completion), true);
        $text = $result['result']['alternatives'][0]['message']['text'];

        preg_match('/\{[\s\S]*\}/', $text, $matches);
        if ($matches) {
            return json_decode($matches[0], true);
        }

        return ['raw' => $text, 'discrepancies' => [], 'summary' => 'Ошибка парсинга ответа'];
    }
}
