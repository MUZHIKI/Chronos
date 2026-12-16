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

Запустите Docker Desktop с Linux-контейнерами или Docker Engine с Compose v2. Все команды выполняются из корня репозитория. При первом запуске создайте локальный `.env`.

**Windows PowerShell**

```powershell
if (-not (Test-Path -LiteralPath .env)) {
    $appKey = New-Object byte[] 32
    $dbPassword = New-Object byte[] 24
    $random = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $random.GetBytes($appKey)
    $random.GetBytes($dbPassword)
    $random.Dispose()
    @(
        'CHRONOS_APP_ENV=local'
        "CHRONOS_APP_KEY=base64:$([Convert]::ToBase64String($appKey))"
        "CHRONOS_DB_PASSWORD=$([Convert]::ToBase64String($dbPassword))"
        'CHRONOS_DEMO_PASSWORD=chronos'
    ) | Set-Content -LiteralPath .env -Encoding ascii
}
```

**macOS или Linux**

```sh
if [ ! -e .env ]; then
    app_key=$(openssl rand -base64 32) && db_password=$(openssl rand -hex 24) && (
        umask 077
        printf '%s\n' 'CHRONOS_APP_ENV=local' "CHRONOS_APP_KEY=base64:$app_key" \
            "CHRONOS_DB_PASSWORD=$db_password" 'CHRONOS_DEMO_PASSWORD=chronos' > .env
    )
fi
```

**Запуск и проверка**

```text
docker compose up --build --wait
docker compose cp web:/data/caddy/pki/authorities/local/root.crt ./chronos-ca.crt
```

На macOS или Linux проверьте HTTPS командой ниже.

```sh
curl --cacert chronos-ca.crt https://localhost:8443/up
```

Для встроенного `curl.exe` в Windows используйте команду с [проверкой отзыва Schannel](https://curl.se/docs/manpage.html#--ssl-revoke-best-effort), учитывающей отсутствие списка отзыва у локального CA.

```powershell
curl.exe --ssl-revoke-best-effort --cacert chronos-ca.crt https://localhost:8443/up
```

Для браузера добавьте `chronos-ca.crt` из своего контейнера в доверенные корневые сертификаты по [инструкции Caddy](https://caddyserver.com/docs/running#local-https-with-docker) и откройте [https://localhost:8443](https://localhost:8443).

Compose автоматически применяет миграции. При `CHRONOS_APP_ENV=local` и заданном `CHRONOS_DEMO_PASSWORD` он также создаёт учебную команду и три учётные записи из таблицы выше. Пароль в примере — `chronos`. Данные PostgreSQL и сертификат Caddy хранятся в именованных томах. `docker compose down` останавливает стенд, а следующий `docker compose up --build --wait` использует тот же `.env` и данные.

Если порт занят, добавьте в `.env` `CHRONOS_HTTPS_PORT=8444` и используйте этот порт в браузере и `curl`. Порт опубликован на loopback, cookie сессии имеют атрибут `Secure`. Для измерений из отчёта Caddy, PHP-FPM и PostgreSQL запускались непосредственно на macOS.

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
