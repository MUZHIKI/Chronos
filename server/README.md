# Сервер Chronos

## Запуск на компьютере

Нужны PHP 8.3–8.x с драйвером PostgreSQL для PDO, Composer, PostgreSQL и Node.js 22.12+. Создайте пустую базу `chronos` и пользователя с правом создавать в ней таблицы.

Выполните из корня репозитория.

```sh
npm --prefix prototype ci
npm --prefix prototype run build:server
cd server
composer install
cp .env.example .env
php artisan key:generate
```

Укажите подключение PostgreSQL в `server/.env`. Для локальной учебной базы задайте `CHRONOS_DEMO_PASSWORD=chronos` при `APP_ENV=local`. Затем запустите миграции и сервер.

```sh
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Откройте [http://127.0.0.1:8000](http://127.0.0.1:8000). Этот способ запуска предназначен для разработки на loopback. Для проверки TLS используйте стенд HTTPS.

| Учётная запись | Роль |
| --- | --- |
| `vladimir@chronos.test` | Сотрудник |
| `elmir@chronos.test` | Руководитель |
| `admin@chronos.test` | Администратор |

Пароль этих трёх учётных записей задаёт переменная `CHRONOS_DEMO_PASSWORD`. Исходный пример создаётся для недели первого заполнения базы. В этой неделе у сотрудника 16 доступных и 20 плановых часов. Повторный запуск заполнения сохраняет введённые данные.

Чтобы принять приглашение по новому email, сначала создайте для него учётную запись командой `php artisan chronos:user EMAIL ИМЯ`. Команда запросит пароль без эха в терминале. Администратор создаёт ссылку в разделе «Участники». Получатель открывает ссылку, входит по указанному адресу и подтверждает вступление.

## Стенд HTTPS в Docker

Задайте параметры и запустите Compose из корня репозитория.

```sh
export CHRONOS_APP_ENV=local
export CHRONOS_APP_KEY="base64:$(openssl rand -base64 32)"
export CHRONOS_DB_PASSWORD="$(openssl rand -hex 18)"
export CHRONOS_DEMO_PASSWORD=chronos
docker compose up --build -d
docker compose exec app php artisan migrate --seed
docker compose cp web:/data/caddy/pki/authorities/local/root.crt ./chronos-ca.crt
curl --cacert chronos-ca.crt https://localhost:8443/up
```

Браузер открывает [https://localhost:8443](https://localhost:8443) с доверием к локальному CA Caddy. Порт опубликован на loopback. Пароли в Compose передаются через переменные окружения, cookie сессии имеют атрибут `Secure`. Для измерений из отчёта использовались те же Caddy, PHP-FPM и PostgreSQL, запущенные на macOS без контейнеров.

## Шлюз ИИ

Для реального провайдера задайте в окружении Laravel `CHRONOS_AI_URL` (полный HTTPS-адрес совместимого с Chat Completions метода), `CHRONOS_AI_MODEL` и `CHRONOS_AI_TOKEN`. Провайдер должен поддерживать `response_format: {"type":"json_object"}`. Без параметров API возвращает 503, а ручные операции доступны. Предпросмотр считает сервер, любой вариант требует подтверждения руководителем и сверки версии.

## Проверки

```sh
# Из каталога server, отдельная пустая PostgreSQL-база chronos_tests
vendor/bin/phpunit
# Из корня репозитория
npm --prefix prototype test
```

Прогоны живого API выполняются на отдельных учебных базах. Скрипты принимают `CHRONOS_URL` и `CHRONOS_DEMO_PASSWORD`, для HTTPS из примера передайте `NODE_EXTRA_CA_CERTS` с корневым сертификатом. `load.mjs` по умолчанию использует 100 VU на 600 с. `concurrency.mjs` создаёт запись таймера и проверяет конкурентные изменения.

```sh
node server/scripts/load.mjs
node server/scripts/concurrency.mjs
```

Для браузерных проверок установите Playwright в отдельном каталоге и задайте `CHRONOS_PLAYWRIGHT_MODULE` как абсолютный путь к его `index.mjs`. При использовании установленного Chrome задайте `CHRONOS_CHROME` как путь к бинарному файлу. Используйте `--layout` для проверки размеров 360, 768 и 1440 px. Запуск без параметров выполняет сценарий на исходном наборе данных и изменяет его. Режим `--failure` проверяет повтор остановки после обрыва запроса. Если указан `CHRONOS_VIDEO_DIR`, сохраняется запись экрана и тайм-коды. Для записи Playwright требует свой FFmpeg (`npx playwright install ffmpeg`).

```sh
node server/scripts/browser.mjs --layout
node server/scripts/browser.mjs
```

[Измерения и результаты ЛР3](<../3 лаб/Проверки.md>).
