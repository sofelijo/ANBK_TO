FROM composer:2 AS vendor

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --ignore-platform-req=ext-gd
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction

FROM node:22-alpine AS frontend

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=vendor /app/vendor ./vendor
COPY resources ./resources
COPY public ./public
COPY tsconfig.json vite.config.js tailwind.config.js postcss.config.js ./
RUN npm run build

# Static assets never enter Apache/PHP. Public uploads use the existing storage volume.
FROM caddy:2-alpine AS web
COPY --from=frontend /app/public/build /srv/toa/public/build
COPY public/favicon.svg public/favicon.ico public/robots.txt /srv/toa/public/
RUN find /srv/toa/public/build/assets -type f \( -name '*.js' -o -name '*.css' -o -name '*.svg' \) -exec gzip -k -9 {} +

FROM php:8.4-apache AS app

RUN apt-get update \
    && apt-get install -y --no-install-recommends curl libfreetype6-dev libicu-dev libjpeg62-turbo-dev libonig-dev libpng-dev libpq-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j1 bcmath gd intl mbstring opcache pcntl pdo_pgsql zip \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
ENV TOA_HTTP_WORKERS=32

RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

WORKDIR /var/www/html
COPY --from=vendor /app ./
COPY --from=frontend /app/public/build ./public/build
COPY docker/php.ini /usr/local/etc/php/conf.d/toa.ini
COPY docker/apache-concurrency.conf /etc/apache2/conf-available/toa-concurrency.conf
COPY docker/apache-sso-logging.conf /etc/apache2/conf-available/toa-sso-logging.conf
RUN a2enconf toa-concurrency toa-sso-logging

RUN chmod -R a+rX app bootstrap config database public resources routes vendor \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 80
