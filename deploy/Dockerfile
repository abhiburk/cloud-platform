# Cloud platform (portal + admin) — staging/production images (not used for local development: Laravel Herd).
# Build from the repository root (docker-compose.yml does this):
#   docker build -f deploy/Dockerfile --target app -t cloud-platform:<version> .
#   docker build -f deploy/Dockerfile --target web -t cloud-platform-web:<version> .

ARG PHP_VERSION=8.5

# 1. PHP dependencies (no dev packages), optimised autoloader.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader --ignore-platform-req=ext-*
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts

# 2. The customer portal (Vue) → public/app.
FROM node:24-alpine AS frontend
WORKDIR /build/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build-only

# 3. Runtime: PHP-FPM (OPcache is part of PHP since 8.5); the same image runs the queue worker, the scheduler and the release job.
FROM php:${PHP_VERSION}-fpm-alpine AS app

RUN apk add --no-cache icu-libs libpq libpng libjpeg-turbo libwebp freetype fcgi \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev linux-headers \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql intl bcmath gd pcntl \
    && apk del .build-deps

COPY deploy/php/php.ini /usr/local/etc/php/conf.d/zz-platform.ini
COPY deploy/php/www.conf /usr/local/etc/php-fpm.d/zz-platform.conf
COPY --chmod=0755 deploy/php/entrypoint.sh /usr/local/bin/platform-entrypoint

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=frontend --chown=www-data:www-data /build/public/app /var/www/html/public/app

RUN rm -rf tests docs frontend .github .env .env.* public/storage \
    && mkdir -p storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && ln -s /var/www/html/storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
ENTRYPOINT ["platform-entrypoint"]
CMD ["php-fpm"]

# 4. nginx with the public files (the built portal, admin assets, images): it serves them and passes the rest to PHP.
#    /storage (uploaded logos and avatars) is the shared storage volume, mounted at the same path.
FROM nginx:1.27-alpine AS web
COPY deploy/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
