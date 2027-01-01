<?php

/**
 * Конфигурационный файл проекта.
 * Все параметры читаются из переменных окружения (.env).
 * 
 * ВНИМАНИЕ: значения по умолчанию отсутствуют – все переменные должны быть явно заданы в .env.
 * Если переменная не задана – в конфиг попадёт null, что будет обработано в соответствующем сервисе
 * (логирование предупреждения или выбрасывание исключения).
 */

return [
    // ============================================
    // БАЗОВЫЕ URL И НАСТРОЙКИ НАВИГАЦИИ
    // ============================================
    // Обязательные параметры – должны быть заданы в .env
    'base_url' => getenv('BASE_URL'),                // Базовый URL сайта ГИСП
    'navigator_url' => getenv('NAVIGATOR_URL'),      // URL навигатора; регион добавляется из REGION_ID
    'items_per_page' => getenv('ITEMS_PER_PAGE'),    // Количество мер на странице
    'max_retries' => getenv('MAX_RETRIES'),          // Повторные попытки HTTP

    // ============================================
    // РЕЖИМЫ РАБОТЫ СКРАППЕРА
    // ============================================
    'mode' => getenv('MODE'),                        // prod/test/repair – обязательный; регион приоритетнее TEST_MEASURE_IDS/TEST_LIMIT
    'clean_start' => getenv('CLEAN_START'),          // true/false – обязательный
    'test_measure_ids' => getenv('TEST_MEASURE_IDS') !== false ? array_filter(array_map('trim', explode(',', getenv('TEST_MEASURE_IDS')))) : [], // Список ID через запятую; при REGION_ID игнорируется
    'only_errors' => getenv('ONLY_ERRORS'),            // true/false – режим «только ошибки»: меры с measure_errors или статусом «не актуален»/ошибка
    'test_limit' => getenv('TEST_LIMIT'),            // Лимит тестовых мер; при REGION_ID игнорируется
    'region_id' => getenv('REGION_ID') !== false ? trim((string) getenv('REGION_ID')) : '', // ID региона для фильтра ГИСП; пусто — без региона

    // ============================================
    // ПУТИ К ФАЙЛОВОМУ ХРАНИЛИЩУ (жёстко заданы, не из .env)
    // ============================================
    'storage_path' => '/var/www/storage',
    'documents_path' => '/var/www/storage/documents',
    'reports_path' => '/var/www/storage/reports',

    // ============================================
    // ПРАВА ДОСТУПА К ПАПКАМ (восьмеричное число)
    // ============================================
    'folder_permissions' => getenv('FOLDER_PERMISSIONS'), // обязательный

    // ============================================
    // НАСТРОЙКИ БАЗЫ ДАННЫХ (MySQL)
    // ============================================
    'db' => [
        'host' => getenv('DB_HOST'),                 // обязательный
        'name' => getenv('DB_NAME'),                 // обязательный
        'user' => getenv('DB_USER'),                 // обязательный
        'pass' => getenv('DB_PASS'),                 // обязательный
    ],

    // ============================================
    // НАСТРОЙКИ LLM (внешние провайдеры)
    // ============================================
    // Провайдеры — доступы и параметры подключения.
    // Задачи — какой провайдер и модель выполняют конкретную операцию.
    // Сейчас задача одна: compare (сверка карточек с документами).
    'llm' => [
        'http' => [
            'timeout' => (int) (getenv('LLM_HTTP_TIMEOUT') ?: 120),
            'max_retries' => (int) (getenv('LLM_MAX_RETRIES') ?: 3),
            'retry_base_delay_ms' => (int) (getenv('LLM_RETRY_BASE_DELAY_MS') ?: 1000),
        ],
        'tasks' => [
            'compare' => [
                'provider' => getenv('LLM_COMPARE_PROVIDER') ?: 'deepseek',
                'model' => getenv('LLM_COMPARE_MODEL') ?: null,
                'thinking' => getenv('LLM_COMPARE_THINKING') ?: 'disabled',
                'max_tokens' => (int) (getenv('LLM_COMPARE_MAX_TOKENS') ?: 4096),
                'temperature' => (float) (getenv('LLM_COMPARE_TEMPERATURE') ?: 0),
            ],
        ],
        'providers' => [
            'deepseek' => [
                'driver' => 'openai-compatible',
                'api_key' => getenv('LLM_DEEPSEEK_API_KEY') ?: null,
                'base_url' => getenv('LLM_DEEPSEEK_BASE_URL') ?: 'https://api.deepseek.com',
                'model' => getenv('LLM_DEEPSEEK_MODEL') ?: 'deepseek-flash',
            ],
        ],
    ],

    // ============================================
    // ЗАДЕРЖКИ МЕЖДУ ЗАПРОСАМИ (антипарсер)
    // ============================================
    'delays' => [
        'request_delay' => getenv('REQUEST_DELAY'),  // базовая задержка, обязательный
        'min' => getenv('REQUEST_DELAY_MIN'),        // мин. задержка, обязательный
        'max' => getenv('REQUEST_DELAY_MAX'),        // макс. задержка, обязательный
    ],

    // ============================================
    // НАСТРОЙКИ SELENIUM (антипарсер) – ПОЛНАЯ РОТАЦИЯ
    // ============================================
    'selenium' => [
        // ---------- Хост Selenium-сервера ----------
        'host' => getenv('SELENIUM_HOST'),           // обязательный

        // ---------- Браузер ----------
        'browser' => getenv('SELENIUM_BROWSER'),     // обязательный
        'browser_rotation' => getenv('SELENIUM_BROWSER_ROTATION'), // необязательный (null – ротация отключена)
        'browser_list' => getenv('SELENIUM_BROWSER_LIST'),         // необязательный (null – список пуст)

        // ---------- Размер окна ----------
        'window_size' => getenv('SELENIUM_WINDOW_SIZE'),           // обязательный
        'window_size_rotation' => getenv('SELENIUM_WINDOW_SIZE_ROTATION'), // необязательный
        'window_size_list' => getenv('SELENIUM_WINDOW_SIZE_LIST'), // необязательный

        // ---------- Язык ----------
        'language' => getenv('SELENIUM_LANGUAGE'),                 // обязательный
        'language_rotation' => getenv('SELENIUM_LANGUAGE_ROTATION'), // необязательный
        'language_list' => getenv('SELENIUM_LANGUAGE_LIST'),       // необязательный

        // ---------- Стратегия загрузки ----------
        'page_load_strategy' => getenv('SELENIUM_PAGE_LOAD_STRATEGY'),         // обязательный
        'page_load_strategy_rotation' => getenv('SELENIUM_PAGE_LOAD_STRATEGY_ROTATION'), // необязательный
        'page_load_strategy_list' => getenv('SELENIUM_PAGE_LOAD_STRATEGY_LIST'), // необязательный

        // ---------- Прочие настройки ----------
        'options' => getenv('SELENIUM_OPTIONS'),     // необязательный
        'headless' => getenv('SELENIUM_HEADLESS'),   // необязательный
        'retries' => getenv('SELENIUM_RETRIES'),     // необязательный
        'wait_timeout' => getenv('SELENIUM_WAIT_TIMEOUT'), // необязательный
        'accept_insecure_certs' => getenv('SELENIUM_ACCEPT_INSECURE_CERTS'), // необязательный
    ],

    // ============================================
    // HTTP-НАСТРОЙКИ (ротация заголовков, таймауты)
    // ============================================
    'http' => [
        'timeout' => getenv('HTTP_TIMEOUT'),         // обязательный
        'user_agents' => getenv('USER_AGENTS'),      // необязательный (может быть null)
        'headers' => [
            'Accept-Language' => 'ru-RU,ru;q=0.9,en;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'Referer' => 'https://gisp.gov.ru/',
        ],
    ],

    // ============================================
    // ЭМУЛЯЦИЯ ЧЕЛОВЕЧЕСКОГО ПОВЕДЕНИЯ (антипарсер)
    // ============================================
    'human_behavior' => [
        'emulate' => getenv('SELENIUM_EMULATE_HUMAN'),     // необязательный
        'emulate_mouse' => getenv('SELENIUM_EMULATE_MOUSE'), // необязательный
    ],

    // ============================================
    // ПЕРЕМЕШИВАНИЕ СПИСКА МЕР (антипарсер)
    // ============================================
    'scraper' => [
        'shuffle_measures' => getenv('SHUFFLE_MEASURES'),   // необязательный
    ],
    // ============================================
    // МОДУЛЬ ПРОВЕРКИ АКТУАЛЬНОСТИ (RELEVANCE)
    // ============================================
    'relevance' => [
        // Путь к файлу со сценариями проверки актуальности
        'scenarios_path' => __DIR__ . '/measure_scenarios.json',

        // Таймаут для HTTP-запросов при проверке актуальности (сек)
        'http_timeout' => 30,

        // Максимальное количество попыток для парсеров актуальности
        'max_retries' => 3,

        // Директория для временного сохранения скачанных документов при проверке
        'temp_path' => '/var/www/storage/temp/relevance',

        // Настройки, специфичные для правовой системы КонсультантПлюс
        'consultant' => [
            // Таймаут ожидания появления iframe document_inner (сек)
            'wait_timeout' => 15,

            // Пауза после скролла к очередной зоне (миллисекунды)
            'scroll_pause_ms' => 2000,
        ],

        // Настройки, специфичные для правовой системы Гарант
        'garant' => [
            // Таймаут ожидания появления блока текста (сек)
            'wait_timeout' => 15,
        ],
        'kodeks' => [
            'wait_timeout' => 15,
            'wait_attempts' => 20,
            'wait_pause_us' => 500000,
        ],

        // Настройки, специфичные для правовой системы pravo.gov.ru
        // (Фонд правовых актов, поддомены fond.pravo.gov.ru и
        // publication.pravo.gov.ru). Вынесены в отдельный блок,
        // чтобы не переиспользовать конфиг Консультанта (это было
        // архитектурным костылём). ParserFactory получает этот
        // блок 17-м аргументом конструктора.
        'pravo' => [
            // Таймаут ожидания iframe с текстом документа (сек)
            'wait_timeout' => 15,
        ],
    ],
];
