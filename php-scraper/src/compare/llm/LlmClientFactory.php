<?php

namespace GispScraper\compare\llm;

use Closure;
use GuzzleHttp\ClientInterface;

/**
 * @file
 * Сборка LLM-клиента по задаче и нейтральному конфигу llm.
 *
 * Конфиг разделён на два уровня:
 *   - providers: доступы и параметры подключения провайдеров;
 *   - tasks: какая операция каким провайдером и моделью выполняется.
 *
 * Сейчас поддержан один провайдер (deepseek) с драйвером
 * openai-compatible. Добавление нового провайдера не меняет код
 * вызывающих задач: достаточно добавить блок в providers и при
 * необходимости новый класс-клиент.
 */
final class LlmClientFactory
{
    /**
     * @var Closure|null
     */
    private ?Closure $sleeper;

    /**
     * @param array<string, mixed> $llmConfig Секция llm из config.php.
     * @param ClientInterface $httpClient HTTP-клиент Guzzle.
     * @param callable|null $sleeper Функция ожидания для повторов (для тестов).
     */
    public function __construct(
        private array $llmConfig,
        private ClientInterface $httpClient,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper !== null ? Closure::fromCallable($sleeper) : null;
    }

    /**
     * Возвращает безопасный профиль задачи (без ключей API).
     *
     * @param string $task Имя задачи (например, compare).
     * @return array{
     *     provider: string, driver: string, model: string,
     *     options: array<string, mixed>, timeout: int,
     *     max_retries: int, retry_base_delay_ms: int
     * }
     */
    public function profile(string $task): array
    {
        [$providerName, $provider, $taskConfig] = $this->resolveTask($task);

        $model = trim((string) (($taskConfig['model'] ?? null) ?: ($provider['model'] ?? '')));
        if ($model === '') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "Для LLM-задачи '{$task}' не задана модель (ни в задаче, ни у провайдера)."
            );
        }

        $options = [];
        foreach (['thinking', 'max_tokens', 'temperature', 'top_p', 'reasoning_effort'] as $key) {
            if (!array_key_exists($key, $taskConfig)) {
                continue;
            }
            $value = $taskConfig[$key];
            if ($value === null || $value === '') {
                continue;
            }
            $options[$key] = $value;
        }

        $http = is_array($this->llmConfig['http'] ?? null) ? $this->llmConfig['http'] : [];

        return [
            'provider' => $providerName,
            'driver' => (string) ($provider['driver'] ?? ''),
            'model' => $model,
            'options' => $options,
            'timeout' => (int) ($http['timeout'] ?? 120),
            'max_retries' => (int) ($http['max_retries'] ?? 3),
            'retry_base_delay_ms' => (int) ($http['retry_base_delay_ms'] ?? 1000),
        ];
    }

    /**
     * Создаёт клиента для задачи.
     *
     * @param string $task
     * @return LlmClientInterface
     */
    public function create(string $task): LlmClientInterface
    {
        $profile = $this->profile($task);

        if ($profile['driver'] !== 'openai-compatible') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "Провайдер '{$profile['provider']}' использует неподдерживаемый драйвер '{$profile['driver']}'."
            );
        }

        if ($profile['provider'] !== 'deepseek') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "Провайдер '{$profile['provider']}' пока не поддержан: добавьте для него класс LLM-клиента."
            );
        }

        [, $provider] = $this->resolveTask($task);

        $apiKey = trim((string) ($provider['api_key'] ?? ''));
        if ($apiKey === '') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                'LLM_DEEPSEEK_API_KEY не задан: заполните ключ в .env и пересоздайте php-контейнер.'
            );
        }

        $baseUrl = trim((string) ($provider['base_url'] ?? ''));
        if ($baseUrl === '') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "Для провайдера '{$profile['provider']}' не задан base_url."
            );
        }

        return new DeepSeekClient(
            $this->httpClient,
            $apiKey,
            $baseUrl,
            $profile['model'],
            $profile['options'],
            $profile['timeout'],
            $profile['max_retries'],
            $profile['retry_base_delay_ms'],
            $this->sleeper
        );
    }

    /**
     * Находит задачу и её провайдера в конфиге.
     *
     * @param string $task
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function resolveTask(string $task): array
    {
        $tasks = $this->llmConfig['tasks'] ?? null;
        if (!is_array($tasks) || !isset($tasks[$task]) || !is_array($tasks[$task])) {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "LLM-задача '{$task}' не настроена в секции llm.tasks."
            );
        }

        $taskConfig = $tasks[$task];
        $providerName = trim((string) ($taskConfig['provider'] ?? ''));
        if ($providerName === '') {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "Для LLM-задачи '{$task}' не указан провайдер."
            );
        }

        $providers = $this->llmConfig['providers'] ?? null;
        if (!is_array($providers) || !isset($providers[$providerName]) || !is_array($providers[$providerName])) {
            throw new LlmException(
                LlmException::TYPE_CONFIG,
                "LLM-провайдер '{$providerName}' не настроен в секции llm.providers."
            );
        }

        return [$providerName, $providers[$providerName], $taskConfig];
    }
}
