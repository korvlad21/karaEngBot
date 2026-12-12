# karaEngBot

Telegram-тренажёр на Laravel 13 и PHP 8.5. Бот получает сообщения через long polling. Для одного токена запускайте один процесс. Если у бота ранее был настроен webhook, отключите его перед запуском.

## Локальный запуск

Выполняйте команды из каталога `karaEngBot`. В подготовленном рабочем каталоге файл `.env` уже есть. После клонирования создайте его командой `cp -n .env.example .env` и сгенерируйте значение `APP_KEY` командой `docker compose run --rm --no-deps bot php artisan key:generate --show`. Скопируйте выведенное значение в `.env`.

Заполните `TELEGRAM_BOT_TOKEN` токеном от BotFather. Для отчётов укажите в `TELEGRAM_ADMIN_IDS` числовые Telegram ID администраторов через запятую. По умолчанию доступ к отчётам закрыт.

```sh
docker compose up -d --build
docker compose logs -f bot
```

Compose поднимает MySQL 5.7.44 и Redis 7, ждёт их готовности и применяет миграции. При `APP_ENV=local` в пустой словарь загружаются 30 слов из `database/demo.csv`. Если токен пуст, процесс бота завершается после подготовки данных. После изменения токена выполните `docker compose up -d --force-recreate bot`.

Внутри сети Docker MySQL доступен по адресу `mysql:3306`, база `kara_eng`, пользователь `kara`, временный пароль `kara_local`. Redis работает по адресу `redis:6379` без пароля. Порты доступны внутри сети Compose. MySQL сохраняет данные в томе `mysql_data`. Переменные для создания пользователя и базы MySQL применяются при первой инициализации тома.

Для проверки без Telegram после запуска сервисов выполните

```sh
docker compose run --rm --no-deps bot php tests/smoke.php
```

Проверка имитирует Telegram API, выполняет 100 ответов, сверяет статистику и отчёты и откатывает тестовые записи. Остановить локальное окружение можно командой `docker compose down`.

## Тренировка

Отправьте `/start`, выберите перевод на клавиатуре. Команда `/repeat` восстанавливает сообщение и клавиатуру. Бот выбирает до 12 слов с учётом предыдущих ответов и случайно меняет направление перевода. Через 100 ответов показывает рейтинг и список ошибок. Отчёты доступны в личном чате по командам `/help_admin`, `/stats`, `/wrong_words`, `/problem_words` и `/user_errors ID`.

В MySQL хранятся словарь, состояние тренировки и счётчики по паре `chat_id` и `word_id`. У каждого чата своя тренировка, в групповом чате прогресс общий. Redis хранит позицию чтения обновлений Telegram.

## Импорт словаря

Подготовьте CSV в UTF-8 с заголовком `eng,tran,rus` по образцу `database/demo.csv`. Для экспорта из Go-версии выберите столбцы `SELECT eng, tran, rus FROM eng_word`. Используйте запятую как разделитель. Поле транскрипции можно оставить пустым. Команда добавляет слова и обновляет транскрипцию для существующей пары перевода. Ошибка импорта откатывает весь файл.

```sh
docker compose run --rm --no-deps -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
```

## Продакшен с внешними сервисами

На сервере создайте собственный `.env` из `.env.example`. Задайте `APP_ENV=production`, `APP_DEBUG=false`, отдельный `APP_KEY`, токен и ID администраторов. Заполните `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` для выделенной базы Laravel. Укажите доступные из контейнера `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_CACHE_DB` и уникальный `REDIS_PREFIX`. Для Redis с одной базой задайте `REDIS_CACHE_DB=0`.

Конфигурация `compose.prod.yaml` запускает только бота. При первом развёртывании подготовьте словарь и примените миграции до запуска процесса.

```sh
docker compose -f compose.prod.yaml build bot
docker compose -f compose.prod.yaml run --rm bot php artisan migrate --force
docker compose -f compose.prod.yaml run --rm -v "$PWD/words.csv:/tmp/words.csv:ro" bot php artisan words:import /tmp/words.csv
docker compose -f compose.prod.yaml up -d --force-recreate
```

После изменения подключений повторите последнюю команду. Схема прогресса отличается от Go-версии. Импорт CSV переносит только словарь.
