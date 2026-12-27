# Порядок проверки тестового прогона

Документ описывает, как проверить результаты прогона: команды, таблицы и поля,
критерии «заполнено правильно», выборки для проверки, сверка с эталоном.

## 0. Порядок проверки

1. Lint изменённых PHP-файлов.
2. Юнит-тесты.
3. Далее — либо одна мера, либо все меры, в зависимости от шага: промежуточная правка — одна мера; конец этапа или крупного блока — все меры. Это альтернатива, а не «сначала одна мера, потом все».
4. После каждого шага ждать подтверждения пользователя.

## 1. Прогон и сбор данных

**Этап 1 — полный цикл:**

```
docker compose exec php-scraper php bin/app.php | tee php-scraper/storage/logs/<имя>.log
```

**Этап 2 — только проверка актуальности** (те же счётчики, кеш, без повторного скачивания):

```
docker compose exec php-scraper php bin/document_relevance_checker.php | tee php-scraper/storage/logs/<имя>.log
```

**Дамп базы:**

```
docker exec gisp_mysql mysqldump --no-tablespaces -ugisp_user -pgisp_pass123 gisp_db > php-scraper/storage/db_dump.sql
```

`--no-tablespaces` обязателен: MySQL 8 требует привилегию `PROCESS` для дампа tablespaces.

Логи — только в `php-scraper/storage/logs/`, дамп — в `php-scraper/storage/`, не в корень проекта.

Перед прогоном: `.env` (`TEST_MEASURE_IDS`, `CLEAN_START`), после правки `.env` — `docker compose up -d php-scraper`.

## 2. Лог прогона

По каждой мере строка:

```
total= checked= actual= outdated= errors= skipped= backlog= llmReady=
```

Критерии:

- счётчики совпадают с эталоном;
- `errors=0` (кроме внешних причин, которые объяснены);
- оба этапа дают одинаковые счётчики;
- на втором этапе в логе видно использование кеша, повторного скачивания нет.

## 3. Таблицы и критерии «заполнено правильно»

### document_relevance

Поля: `measure_id`, `document_name`, `scenario`, `date_from_gisp`, `date_from_target`,
`status`, `source_url`, `comment`.

- одна строка на проверенный документ, дублей нет (уникальный `measure_id + document_name`);
- `status` = «актуален» при равных датах, «не актуален» при разных (обе даты в `comment`),
  «ошибка» с причиной;
- даты совпадают с датой редакции в документе;
- `source_url` указывает на источник эталона.

### documents

Поля: `gisp_url`, `document_name`, `document_type`, `file_path`, `saved_filename`,
`extracted_date`, `download_error`.

- одна строка на документ карточки;
- у скачиваемых `file_path` существует на диске;
- `extracted_date` = дата редакции документа;
- `download_error` пуст для успешно скачанных.

### other_sites_documents

Поля: `gisp_url`, `source_url`, `saved_filename`, `file_path`, `extracted_date`.

- одна строка на документ, проверенный по второму сайту;
- файл на диске;
- дата = дата редакции файла с сайта.

### document_contents

Поля: `document_id`, `content_text`, `extracted_at`.

- одна строка на документ с текстом, дублей нет (уникальный `document_id`);
- текст не пуст, начинается с заголовка документа, содержит ожидаемые фрагменты;
- длина — только `CHAR_LENGTH(content_text)` из SQL. Разбор дампа (`INSERT`) не используется: `mysqldump` экранирует `\n`, `\'`, `\\`, из-за чего длина в дампе на 2–4 % больше реальной;
- длина совпадает с эталоном.

### measure_texts

Поля: `measure_id`, `document_url`, `text_content`.

- только для актуальных документов;
- длина совпадает с эталоном;
- `document_url` указывает на источник (URL правовой системы или путь к файлу).

### measure_errors

Поля: `measure_id`, `error_type`, `error_text`.

- пусто для успешной меры;
- если не пусто — тип объясним: `card_only_document`, `json_only_document`,
  `measure_not_in_scenarios`, `relevance_exception`, `processing_error`.

## 4. Проверочные SELECT

```sql
SELECT measure_id, document_name, scenario, date_from_gisp, date_from_target, status,
       source_url, LEFT(comment, 100) AS comment
FROM document_relevance ORDER BY measure_id, document_name\G

SELECT measure_id, document_name, document_type, file_path, extracted_date, download_error
FROM documents ORDER BY measure_id\G

SELECT measure_id, gisp_url, source_url, extracted_date, file_path
FROM other_sites_documents\G

SELECT d.measure_id, d.document_name, CHAR_LENGTH(c.content_text) AS text_len
FROM document_contents c JOIN documents d ON d.id = c.document_id\G

SELECT measure_id, document_url, CHAR_LENGTH(text_content) AS text_len
FROM measure_texts ORDER BY measure_id\G

SELECT measure_id, error_type, LEFT(error_text, 120) AS error
FROM measure_errors\G
```

## 5. Файлы

Контрольные суммы на хосте:

```
Get-ChildItem php-scraper\storage\documents -Recurse -File | Get-FileHash -Algorithm SHA256
```

- хеш совпал с эталоном — документ не менялся, открывать не нужно;
- хеш другой — открыть файл, проверить дату редакции и обновить эталон;
- у файлов из хранилища ГИСП хеш совпадает с хешем в URL.

## 6. Эталон

Файл: `php-scraper/tests/baseline_test_measures.md`.

Содержит:

1. условия прогона (команды, `CLEAN_START`, список мер, версия кода);
2. счётчики по мерам;
3. документы: `date_from_gisp`, `date_from_target`, статус;
4. файлы: путь, размер, SHA-256;
5. `document_contents`: `document_id`, мера, длина текста;
6. `measure_texts`: мера, длины.

Порядок проверки: счётчики → хеши → если хеш изменился, открыть документ.

Обновлять эталон — только после успешного прогона. После `CLEAN_START` меняются
`document_id` в `document_contents` — таблицу перегенерировать по факту.
