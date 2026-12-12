# karaEngBot

Telegram-тренажёр на Laravel 13 и PHP 8.5. Бот принимает сообщения через `POST /telegram/webhook` и отправляет ответы методом `sendMessage`. Контейнер запускает Apache. Для подключения Telegram нужен публичный HTTPS-адрес.

## Локальный запуск

Выполняйте команды из каталога `karaEngBot`. В подготовленном рабочем каталоге файл `.env` уже есть. После клонирования создайте его командой `cp -n .env.example .env` и сгенерируйте значение `APP_KEY` командой `docker compose run --rm --no-deps bot php artisan key:generate --show`. Скопируйте выведенное значение в `.env`.

Для локальной проверки можно оставить настройки Telegram пустыми. Для работы с реальным ботом заполните их по инструкции ниже.

```sh
docker compose up -d --build
docker compose logs -f bot
```

Compose поднимает MySQL 5.7.44, ждёт готовности базы и применяет миграции. При `APP_ENV=local` в пустой словарь загружаются 30 слов из `database/demo.csv`. Сервер слушает `127.0.0.1:8080`. Порт на хосте задаётся через `BOT_PORT`. Пока токен или секрет не настроен, webhook возвращает HTTP 503.

Внутри сети Docker MySQL доступен по адресу `mysql:3306`, база `kara_eng`, пользователь `kara`, временный пароль `kara_local`. MySQL сохраняет данные в томе `mysql_data`. Переменные для создания пользователя и базы MySQL применяются при первой инициализации тома. Для кеша и блокировок задайте `CACHE_STORE=database` в `.env`, в том числе при обновлении старой установки.

## Apache и журналы Laravel

На виртуальном хостинге направьте `public_html` на каталог `public` проекта. Перенесите и скрытый файл `public/.htaccess`. Он направляет запросы к `/telegram/webhook` в `index.php`. Для этого Apache нужны `mod_rewrite` и разрешение на правила перезаписи в `.htaccess`. Проверьте, что PHP может писать в `bootstrap/cache`, `storage/logs`, `storage/framework/cache/data`, `storage/framework/sessions` и `storage/framework/views`.

С настройками из `.env.example` Laravel пишет ошибки уровня `error` и выше в `storage/logs/laravel-YYYY-MM-DD.log`. При ротации остаются последние 7 дневных файлов. Для существующего `.env` задайте `LOG_CHANNEL=daily`, `LOG_LEVEL=error` и `LOG_DAILY_DAYS=7`.

В Docker журналы Laravel сохраняются в томе `bot_logs` при пересоздании контейнера. Список файлов доступен командой `docker compose exec bot ls -lt storage/logs`. Вывод Apache доступен через `docker compose logs -f bot`.

## Проверка без Telegram

После запуска сервисов выполните

```sh
docker compose run --rm --no-deps bot php tests/smoke.php
```

Проверка имитирует регистрацию webhook и отправку ответов, проверяет секрет, блокировку чата, очистку кеша, повторную доставку, 100 ответов и отчёты. Две записи с кодом 429 во время теста ожидаемы — так проверяется пауза после ограничения частоты запросов. Тест откатывает записи в MySQL. Остановить локальное окружение можно командой `docker compose down`.

## Подключение Telegram

1. Настройте HTTPS на сервере или используйте HTTPS-туннель для локального запуска. Проксируйте `/telegram/webhook` на `http://127.0.0.1:8080/telegram/webhook` с сохранением тела запроса и заголовка `X-Telegram-Bot-Api-Secret-Token`.
2. В `.env` задайте `APP_URL=https://bot.example.org` со своим доменом без пути. Заполните `TELEGRAM_BOT_TOKEN` токеном от BotFather и `TELEGRAM_WEBHOOK_SECRET` отдельным случайным значением, которое можно получить командой `openssl rand -hex 32`. Для отчётов укажите в `TELEGRAM_ADMIN_IDS` числовые Telegram ID администраторов через запятую. По умолчанию доступ к отчётам закрыт.
3. Остановите старые процессы `bot:run` для этого токена. Пересоздайте контейнер и зарегистрируйте адрес в Telegram.

```sh
docker compose up -d --build bot
docker compose exec bot php artisan bot:webhook
```

Команда вызывает [setWebhook](https://core.telegram.org/bots/api#setwebhook) для `https://bot.example.org/telegram/webhook` с вашим доменом и сохраняет ожидающие обновления. Повторите команды при смене адреса, токена или секрета. Для проверки отправьте боту `/start`.

## Доступ к боту

В `.env` перечислите числовые ID пользователей через запятую, например `TELEGRAM_IDS=123456789,987654321`. Пустой список закрывает доступ всем. Бот проверяет ID отправителя даже в группе. Остальным пользователям он отвечает «Вам недоступен бот.». Для доступа к отчётам добавьте ID администратора в оба списка — `TELEGRAM_IDS` и `TELEGRAM_ADMIN_IDS`.

После изменения списка выполните `docker compose up -d --force-recreate bot`.

## Тренировка

Отправьте `/start`, выберите перевод на клавиатуре. Команда `/repeat` восстанавливает сообщение и клавиатуру. Бот выбирает до 12 слов с учётом предыдущих ответов и случайно меняет направление перевода. Через 100 ответов показывает рейтинг и список ошибок. Отчёты доступны в личном чате по командам `/help_admin`, `/stats`, `/wrong_words`, `/problem_words` и `/user_errors ID`.

## Схема MySQL

```mermaid
erDiagram
    players ||--o{ word_stats : chat_id
    words ||--o{ word_stats : word_id
    players {
        bigint chat_id PK
        varchar username
        bigint total_count
        bigint total_true
        smallint cycle_true
        json mistakes
        json question
        text last_message
        bigint last_update
    }
    words {
        bigint id PK
        varchar eng
        varchar rus
        varchar tran
    }
    word_stats {
        bigint chat_id PK, FK
        bigint word_id PK, FK
        bigint win
        bigint los
        text last_wrong_answer
        varchar correct_answer
        varchar question_type
        datetime last_error_at
    }
    cache {
        varchar key PK
        mediumtext value
        bigint expiration
    }
    cache_locks {
        varchar key PK
        varchar owner
        bigint expiration
    }
    migrations {
        int id PK
        varchar migration
        int batch
    }
```

Одна строка `players` соответствует чату. В группе прогресс общий. В словаре `words` уникальна пара `(eng, rus)`. Для каждого сочетания чата и слова в `word_stats` хранится одна строка со счётчиками и подробностями последней ошибки. При удалении чата или слова MySQL каскадно удаляет связанные строки статистики. Ссылка на текущее слово в `players.question.word_id` хранится внутри JSON и проверяется приложением.

### Обработка webhook

1. Laravel занимает блокировку чата в `cache_locks` на срок до 120 секунд. Если чат занят, обработчик возвращает HTTP 503 для повторной доставки. При завершении обработчик освобождает блокировку.
2. Для нового `update_id` бот в одной транзакции сохраняет прогресс и список частей ответа в `cache`. После фиксации транзакции он вызывает Telegram API. Ключи содержат SHA-256 токена, чтобы разделять записи разных ботов.
3. После отправки каждой части бот обновляет остаток. Пустой массив означает, что отправлять больше нечего. В течение 24 часов с последней записи повтор того же обновления использует сохранённый результат. При HTTP 429 отдельный ключ чата хранит запрет отправки на `retry_after` секунд.
4. Laravel проверяет срок действия при чтении. При обработке текстового сообщения бот удаляет до 100 просроченных строк `cache` по индексу `expiration`. Время хранится в секундах Unix. Очистка всего кеша вручную удалит и отметки обновлений, и ожидающие отправки ответы.

Служебные таблицы `cache`, `cache_locks` и журнал миграций Laravel `migrations` независимы от игровых таблиц. Например, для ответа «Вам недоступен бот» можно создать запись кеша без создания игрока.

## Импорт словаря

Подготовьте CSV в UTF-8 с заголовком `eng,tran,rus` по образцу `database/demo.csv`. Для экспорта из Go-версии выберите столбцы `SELECT eng, tran, rus FROM eng_word`. Используйте запятую как разделитель. Поле транскрипции можно оставить пустым. Команда добавляет слова и обновляет транскрипцию для существующей пары перевода. Ошибка импорта откатывает весь файл.

```sh
docker compose run --rm --no-deps -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
```

## Продакшен с внешней MySQL

На сервере создайте собственный `.env` из `.env.example`. Задайте `APP_ENV=production`, `APP_DEBUG=false`, отдельный `APP_KEY` и настройки из раздела «Подключение Telegram». Укажите `DB_CONNECTION=mysql`, `CACHE_STORE=database` и заполните `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` для доступной из контейнера выделенной базы Laravel.

Конфигурация `compose.prod.yaml` запускает только бота. При первом развёртывании подготовьте словарь и примените миграции до запуска процесса.

```sh
docker compose -f compose.prod.yaml build bot
docker compose -f compose.prod.yaml run --rm bot php artisan migrate --force
docker compose -f compose.prod.yaml run --rm -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
docker compose -f compose.prod.yaml up -d --force-recreate
docker compose -f compose.prod.yaml exec bot php artisan bot:webhook
```

После изменения настроек базы пересоздайте контейнер командой `docker compose -f compose.prod.yaml up -d --force-recreate`. Схема прогресса отличается от Go-версии. Импорт CSV переносит только словарь.
