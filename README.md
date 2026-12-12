# karaEngBot

Telegram-тренажёр на Laravel 13 и PHP 8.5. Бот принимает сообщения через `POST /telegram/webhook` и отправляет ответы методом `sendMessage`. Контейнер запускает Apache. Для подключения Telegram нужен публичный HTTPS-адрес.

## Локальный запуск

Выполняйте команды из каталога `karaEngBot`. В подготовленном рабочем каталоге файл `.env` уже есть. После клонирования создайте его командой `cp -n .env.example .env` и сгенерируйте значение `APP_KEY` командой `docker compose run --rm --no-deps bot php artisan key:generate --show`. Скопируйте выведенное значение в `.env`.

Для локальной проверки можно оставить настройки Telegram пустыми. Для работы с реальным ботом заполните их по инструкции ниже.

```sh
docker compose up -d --build
docker compose logs -f bot
```

Compose поднимает MySQL 5.7.44 и Redis 7, ждёт их готовности и применяет миграции. При `APP_ENV=local` в пустой словарь загружаются 30 слов из `database/demo.csv`. Сервер слушает `127.0.0.1:8080`. Порт на хосте задаётся через `BOT_PORT`. Пока токен или секрет не настроен, webhook возвращает HTTP 503.

Внутри сети Docker MySQL доступен по адресу `mysql:3306`, база `kara_eng`, пользователь `kara`, временный пароль `kara_local`. Redis работает по адресу `redis:6379` без пароля. Порты доступны внутри сети Compose. MySQL сохраняет данные в томе `mysql_data`. Переменные для создания пользователя и базы MySQL применяются при первой инициализации тома.

Для проверки без Telegram после запуска сервисов выполните

```sh
docker compose run --rm --no-deps bot php tests/smoke.php
```

Проверка имитирует регистрацию webhook и отправку ответов, проверяет секрет, повторную доставку, 100 ответов и отчёты. Две записи с кодом 429 во время теста ожидаемы — так проверяется пауза после ограничения частоты запросов. Тест откатывает записи в MySQL. Остановить локальное окружение можно командой `docker compose down`.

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

В MySQL хранятся словарь, состояние тренировки и счётчики по паре `chat_id` и `word_id`. У каждого чата своя тренировка, в групповом чате прогресс общий. Redis на сутки запоминает обработанные `update_id` и неотправленные части ответа для повторной доставки.

## Импорт словаря

Подготовьте CSV в UTF-8 с заголовком `eng,tran,rus` по образцу `database/demo.csv`. Для экспорта из Go-версии выберите столбцы `SELECT eng, tran, rus FROM eng_word`. Используйте запятую как разделитель. Поле транскрипции можно оставить пустым. Команда добавляет слова и обновляет транскрипцию для существующей пары перевода. Ошибка импорта откатывает весь файл.

```sh
docker compose run --rm --no-deps -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
```

## Продакшен с внешними сервисами

На сервере создайте собственный `.env` из `.env.example`. Задайте `APP_ENV=production`, `APP_DEBUG=false`, отдельный `APP_KEY` и настройки из раздела «Подключение Telegram». Заполните `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` для выделенной базы Laravel. Укажите доступные из контейнера `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_CACHE_DB` и уникальный `REDIS_PREFIX`. Для Redis с одной базой задайте `REDIS_CACHE_DB=0`.

Конфигурация `compose.prod.yaml` запускает только бота. При первом развёртывании подготовьте словарь и примените миграции до запуска процесса.

```sh
docker compose -f compose.prod.yaml build bot
docker compose -f compose.prod.yaml run --rm bot php artisan migrate --force
docker compose -f compose.prod.yaml run --rm -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
docker compose -f compose.prod.yaml up -d --force-recreate
docker compose -f compose.prod.yaml exec bot php artisan bot:webhook
```

После изменения подключений повторите последнюю команду. Схема прогресса отличается от Go-версии. Импорт CSV переносит только словарь.
