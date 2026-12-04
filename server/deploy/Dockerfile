FROM node:22-bookworm-slim AS vue
WORKDIR /work/prototype
COPY prototype/package*.json ./
RUN npm ci
COPY prototype/ ./
RUN npm run build:server

FROM composer:2 AS composer

FROM php:8.4-fpm-bookworm AS app
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install pdo_pgsql opcache \
    && rm -rf /var/lib/apt/lists/*
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /var/www/chronos
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY server/composer.json server/composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist
COPY server/ ./
COPY --from=vue /work/server/public/client ./public/client
RUN mkdir -p bootstrap/cache storage/logs storage/framework/sessions storage/framework/cache storage/framework/views \
    && chown -R www-data:www-data bootstrap/cache storage

FROM caddy:2 AS web
COPY server/deploy/Caddyfile /etc/caddy/Caddyfile
COPY --from=app /var/www/chronos/public /var/www/chronos/public
