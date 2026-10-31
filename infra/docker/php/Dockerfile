# syntax=docker/dockerfile:1
# RailVerse backend runtime (Laravel 13 / PHP 8.4)
# Build context: repository root.

FROM php:8.4-fpm-alpine AS base

RUN apk add --no-cache icu-libs libzip fcgi \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev linux-headers \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip bcmath opcache pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY infra/docker/php/conf.d/railverse.ini /usr/local/etc/php/conf.d/zz-railverse.ini
COPY infra/docker/php/fpm.conf /usr/local/etc/php-fpm.d/zz-railverse.conf

WORKDIR /var/www/backend

# ---------------------------------------------------------------------------
# Development: code is bind-mounted from the Windows host.
# ---------------------------------------------------------------------------
FROM base AS dev
COPY infra/docker/php/conf.d/opcache-dev.ini /usr/local/etc/php/conf.d/zz-opcache.ini

# ---------------------------------------------------------------------------
# Production: code baked into the image, dev dependencies excluded.
# ---------------------------------------------------------------------------
FROM base AS prod
COPY infra/docker/php/conf.d/opcache-prod.ini /usr/local/etc/php/conf.d/zz-opcache.ini

COPY backend/composer.json backend/composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY backend/ ./
RUN rm -f .env \
    && composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

# Caches config/routes/views with the runtime environment, then starts the given process.
CMD ["sh", "-c", "php artisan optimize && exec php-fpm"]

# ---------------------------------------------------------------------------
# Production web server: nginx with the backend's public/ assets baked in.
# ---------------------------------------------------------------------------
FROM nginx:1.29-alpine AS web
COPY --from=prod /var/www/backend/public /var/www/backend/public
COPY infra/nginx/snippets /etc/nginx/snippets
COPY infra/nginx/prod.conf.template /etc/nginx/templates/default.conf.template
