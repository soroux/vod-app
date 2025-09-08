# syntax=docker/dockerfile:1.7

ARG PHP_VERSION=8.2
ARG COMPOSER_VERSION=2

FROM php:${PHP_VERSION}-fpm-bookworm AS base

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PATH=/var/www/html/vendor/bin:/root/.composer/vendor/bin:$PATH

WORKDIR /var/www/html

# System deps and PHP extensions
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates libpng-dev libonig-dev libxml2-dev \
        libzip-dev libpq-dev libicu-dev libssl-dev \
        ffmpeg \
        mariadb-client \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j$(nproc) intl pdo pdo_mysql zip opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

# PHP-FPM and PHP settings suitable for Laravel
COPY ./docker/php/conf.d/laravel.ini /usr/local/etc/php/conf.d/laravel.ini

# Composer (from a named stage)
FROM composer:${COMPOSER_VERSION} AS composer_stage

FROM base AS base
COPY --from=composer_stage /usr/bin/composer /usr/bin/composer

# Leverage Docker build cache for vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    || true

# Copy application code
COPY . .

# Re-run install to ensure autoload is optimized with full code, then cache config/routes
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
 && php artisan config:cache \
 && php artisan route:cache \
 && php artisan view:cache || true

# Ensure storage permissions
RUN chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

# Entrypoint prepares runtime (migrations, storage link, queues etc.)
COPY ./docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

USER www-data

CMD ["php-fpm"]

FROM base AS worker
USER www-data
CMD ["sh", "-lc", "php artisan queue:work --sleep=1 --max-time=3600 --tries=1"]


