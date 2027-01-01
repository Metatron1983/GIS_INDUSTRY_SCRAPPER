-- ============================================================
-- ИНИЦИАЛИЗАЦИЯ БАЗЫ ДАННЫХ ДЛЯ ПРОЕКТА GIS_INDUSTRY_SCRAPPER
-- Все таблицы создаются с кодировкой utf8mb4 и collation utf8mb4_unicode_ci.
-- ============================================================

SET NAMES utf8mb4;

-- Создаём базу данных, если она ещё не существует
CREATE DATABASE IF NOT EXISTS gisp_db 
    CHARACTER SET utf8mb4 
    COLLATE utf8mb4_unicode_ci;
USE gisp_db;

-- ============================================================
-- Таблица measures
-- Хранит основную информацию о мерах поддержки, полученную
-- при парсинге карточки меры на сайте ГИСП.
-- ============================================================
CREATE TABLE IF NOT EXISTS measures (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) UNIQUE NOT NULL,            -- ID меры из ГИСП (например, "12425367")
    title VARCHAR(500) NOT NULL,                       -- Краткое название (формируется как "Мера {id}")
    purpose TEXT,                                      -- Назначение + блок "Что вы можете получить"
    requirements TEXT,                                 -- Текст вкладки "Требования"
    required_docs TEXT,                                -- Текст вкладки "Необходимые документы"
    procedure_steps TEXT,                              -- Текст вкладки "Порядок получения"
    npa_section_exists BOOLEAN DEFAULT FALSE,          -- Есть ли раздел НПА (1 – да, 0 – нет)
    url VARCHAR(500),                                  -- Относительный URL карточки меры (например, "/nmp/measure/12425367")
    scraped_at DATETIME DEFAULT CURRENT_TIMESTAMP,     -- Дата и время первого сохранения
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP -- Дата и время последнего обновления
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица documents
-- Хранит метаданные о скачанных документах, прикреплённых к мере.
-- ============================================================
CREATE TABLE IF NOT EXISTS documents (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру (measure_id)
    gisp_url VARCHAR(500) NULL,                        -- URL документа из карточки ГИСП (откуда скачан)
    document_name VARCHAR(500),                        -- Короткое имя документа (из атрибута text)
    saved_filename VARCHAR(500) NULL,                  -- Имя файла в папке (человекочитаемое, от FileNamer)
    document_type VARCHAR(100),                        -- Расширение или MIME-тип (pdf, docx и т.д.)
    file_path VARCHAR(500),                            -- Путь к сохранённому файлу на диске
    file_hash VARCHAR(64),                             -- SHA256-хеш файла (для контроля целостности)
    download_error TEXT,                               -- Текст ошибки, если скачивание не удалось
    extracted_date VARCHAR(64) NULL,                   -- Значение документа: дата (ГГГГ-ММ-ДД), номер редакции или номер документа
    full_title TEXT NULL,                              -- Полное название документа (из атрибута title)
    downloaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,  -- Дата и время скачивания
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE,
    UNIQUE KEY uniq_measure_gisp_url (measure_id, gisp_url) -- Один документ — одна запись (обновляется при повторных прогонах)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица document_contents
-- Хранит извлечённый текст из документов (для последующего сравнения).
-- ============================================================
CREATE TABLE IF NOT EXISTS document_contents (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    document_id INT NOT NULL,                          -- Ссылка на документ (documents.id)
    content_text LONGTEXT,                             -- Полный текст документа
    extracted_at DATETIME DEFAULT CURRENT_TIMESTAMP,   -- Дата и время извлечения текста
    FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_document (document_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица comparison_results
-- Хранит результаты сравнения карточки меры и актуального документа через LLM.
-- ============================================================
CREATE TABLE IF NOT EXISTS comparison_results (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру
    comparison_date DATETIME DEFAULT CURRENT_TIMESTAMP, -- Дата и время сравнения
    has_discrepancies BOOLEAN DEFAULT FALSE,           -- Есть ли расхождения (1 – да, 0 – нет)
    discrepancies_json JSON,                           -- JSON с описанием расхождений
    summary TEXT,                                      -- Краткое резюме от LLM
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица measure_errors
-- Хранит ошибки, возникшие при обработке меры (парсинг, скачивание, проверка).
-- ============================================================
CREATE TABLE IF NOT EXISTS measure_errors (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру
    error_type VARCHAR(100),                           -- Код ошибки (например, 'no_npa_section')
    error_text TEXT,                                   -- Человекочитаемое описание ошибки
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,     -- Дата и время возникновения ошибки
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица integrity_errors
-- Ошибки проверки целостности measure_scenarios.json и ГИСП.
-- ============================================================
CREATE TABLE IF NOT EXISTS integrity_errors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    region_id VARCHAR(50) NOT NULL,
    measure_id VARCHAR(50) NOT NULL,
    error_type VARCHAR(100) NOT NULL,
    gisp_url VARCHAR(1000) NULL,
    document_name VARCHAR(500) NULL,
    message TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_integrity_region (region_id),
    INDEX idx_integrity_measure (measure_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица reports
-- Хранит сгенерированные отчёты (в JSON-формате) и путь к файлу.
-- ============================================================
CREATE TABLE IF NOT EXISTS reports (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    report_type ENUM('errors', 'recommendations') NOT NULL, -- Тип отчёта
    generated_at DATETIME DEFAULT CURRENT_TIMESTAMP,   -- Дата и время генерации
    content JSON,                                      -- Содержимое отчёта в JSON
    file_path VARCHAR(500)                             -- Путь к сохранённому файлу отчёта
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица document_relevance
-- Хранит результаты проверки актуальности документов (модуль relevance).
-- ============================================================
CREATE TABLE IF NOT EXISTS document_relevance (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру
    document_name VARCHAR(500),                        -- Название документа (для отчёта)
    gisp_url VARCHAR(500),                             -- Ссылка на документ в ГИСП или на внешний источник
    scenario VARCHAR(100),                             -- Использованный сценарий проверки
    date_from_gisp VARCHAR(64) NULL,                   -- Значение первичного источника: дата (ГГГГ-ММ-ДД), номер редакции или номер документа
    date_from_target VARCHAR(64) NULL,                 -- Значение эталона: дата (ГГГГ-ММ-ДД), номер редакции или номер документа
    status ENUM('актуален', 'не актуален', 'ошибка', 'пропущен') DEFAULT 'ошибка', -- Итоговый статус
    source_url VARCHAR(500),                           -- Ссылка на актуальный документ (если найден)
    comment TEXT,                                      -- Комментарий (причина ошибки или расхождения)
    checked_at DATETIME DEFAULT CURRENT_TIMESTAMP,     -- Дата и время проверки
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE,
    UNIQUE KEY uniq_measure_document (measure_id, document_name) -- Уникальность для перезаписи
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица measure_texts
-- Хранит тексты документов, подготовленные для сравнения через LLM.
-- Уникальный ключ uniq_measure_document_url (measure_id, document_url)
-- не даёт дублировать записи при повторных прогонах:
-- bin/app.php и bin/document_relevance_checker.php могут сохранять
-- текст одного и того же документа дважды (первый — при полном цикле,
-- второй — при отдельной проверке актуальности). ON DUPLICATE KEY
-- UPDATE в MeasureTextRepository::save() обновляет text_content и
-- extracted_at вместо вставки новой строки.
-- ============================================================
CREATE TABLE IF NOT EXISTS measure_texts (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру
    document_url VARCHAR(500),                         -- URL документа, из которого взят текст
    text_content LONGTEXT,                             -- Полный текст документа
    extracted_at DATETIME DEFAULT CURRENT_TIMESTAMP,   -- Дата и время извлечения текста
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE,
    UNIQUE KEY uniq_measure_document_url (measure_id, document_url) -- Один документ меры — одна запись
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица other_sites_documents
-- Документы с других сайтов: файлы, скачанные модулем проверки
-- актуальности (relevance) с сайтов первоисточников, а не из ГИСП.
-- Отдельная таблица, потому что documents — реестр документов из
-- карточки ГИСП: одна строка на документ карточки. Файл, скачанный
-- с другого сайта, — другая сущность: у него свой источник (source_url),
-- своя дата (extracted_date) и свой путь на диске. Хранить его в
-- documents нельзя: запись файла ГИСП была бы затёрта.
-- Уникальный ключ uniq_measure_gisp_url (measure_id, gisp_url):
-- для одного документа из карточки ГИСП хранится один файл с сайта,
-- повторный прогон обновляет строку, а не создаёт дубль.
-- Текст документа здесь не хранится: для текста есть measure_texts,
-- где ключ — пара (measure_id, source_url).
-- ============================================================
CREATE TABLE IF NOT EXISTS other_sites_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,                 -- Внутренний автоинкрементный ID
    measure_id VARCHAR(50) NOT NULL,                   -- Ссылка на меру
    gisp_url VARCHAR(500) NOT NULL,                    -- URL документа из карточки ГИСП, к которому относится проверка
    source_url VARCHAR(500) NOT NULL,                  -- URL файла на сайте первоисточника
    saved_filename VARCHAR(500) NULL,                  -- Имя файла в папке меры (человекочитаемое)
    file_path VARCHAR(500) NULL,                       -- Путь к сохранённому файлу на диске
    extracted_date VARCHAR(64) NULL,                   -- Значение документа: дата (ГГГГ-ММ-ДД), номер редакции или номер документа
    downloaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,  -- Дата и время скачивания
    FOREIGN KEY (measure_id) REFERENCES measures(measure_id) ON DELETE CASCADE,
    UNIQUE KEY uniq_measure_gisp_url (measure_id, gisp_url) -- Один документ ГИСП — одна запись о файле с другого сайта
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица measure_llm_readiness
-- Хранит признак llmReady по мере, вычисленный при проверке
-- актуальности. LLM-процесс читает готовность отсюда и не запускает
-- relevance/Selenium/OCR повторно. При удалении меры запись удаляется
-- каскадно.
-- ============================================================
CREATE TABLE IF NOT EXISTS measure_llm_readiness (
    measure_id VARCHAR(50) NOT NULL PRIMARY KEY,
    llm_ready TINYINT(1) NOT NULL DEFAULT 0,
    documents_total INT NOT NULL DEFAULT 0,
    documents_checked INT NOT NULL DEFAULT 0,
    documents_actual INT NOT NULL DEFAULT 0,
    documents_outdated INT NOT NULL DEFAULT 0,
    documents_errors INT NOT NULL DEFAULT 0,
    documents_skipped INT NOT NULL DEFAULT 0,
    documents_backlog INT NOT NULL DEFAULT 0,
    exceptions_count INT NOT NULL DEFAULT 0,
    exceptions_json LONGTEXT NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_llm_readiness_measure FOREIGN KEY (measure_id)
        REFERENCES measures(measure_id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица llm_jobs
-- Очередь LLM-заданий с чекпоинтами. Одно задание — мера + задача +
-- хеш входных данных. Статусы: pending, in_progress, done, error.
-- attempts ограничивает число попыток; result_json хранит результат
-- обработчика задания. При изменении входов создаётся новая строка
-- с другим input_hash; выполненная история сохраняется.
-- ============================================================
CREATE TABLE IF NOT EXISTS llm_jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    measure_id VARCHAR(50) NOT NULL,
    task VARCHAR(50) NOT NULL,
    input_hash CHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    result_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    UNIQUE KEY uniq_llm_job_input (measure_id, task, input_hash),
    KEY idx_llm_jobs_status (task, status),
    CONSTRAINT fk_llm_jobs_measure FOREIGN KEY (measure_id)
        REFERENCES measures(measure_id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ============================================================
-- Таблица llm_cache
-- Кэш ответов LLM по ключу LlmRequestKey: провайдер + модель +
-- сообщения + параметры запроса. Позволяет не оплачивать повторный
-- одинаковый запрос. Ключ не зависит от меры: одинаковый запрос из
-- разных мер переиспользует ответ.
-- ============================================================
CREATE TABLE IF NOT EXISTS llm_cache (
    cache_key CHAR(64) NOT NULL PRIMARY KEY,
    provider VARCHAR(50) NOT NULL,
    model VARCHAR(100) NOT NULL,
    response_json LONGTEXT NOT NULL,
    prompt_tokens INT NOT NULL DEFAULT 0,
    completion_tokens INT NOT NULL DEFAULT 0,
    total_tokens INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    hit_count INT NOT NULL DEFAULT 0
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
