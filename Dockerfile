FROM node:20-alpine AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY resources ./resources
COPY vite.config.js .
COPY public ./public
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends \
    libsqlite3-dev libonig-dev libxml2-dev libzip-dev \
    && docker-php-ext-install pdo_sqlite mbstring xml zip bcmath \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY --from=frontend /app/public/build ./public/build
RUN rm -f bootstrap/cache/*.php \
    && php artisan package:discover --ansi \
    && mkdir -p database/data storage/framework/cache storage/framework/sessions \
    storage/framework/views storage/logs bootstrap/cache \
    && touch database/data/database.sqlite \
    && chown -R www-data:www-data storage bootstrap/cache database

EXPOSE 80
CMD ["sh", "-c", "test -n \"$APP_KEY\" || { echo 'APP_KEY must be set before starting Laravel.' >&2; exit 1; }; php artisan migrate --force && apache2-foreground"]