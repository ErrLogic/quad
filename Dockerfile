# syntax=docker/dockerfile:1

# ---- assets -----------------------------------------------------------------
# Node never reaches the runtime image; only public/build is copied out.
FROM node:22-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json* ./
# npm install, not ci: the repo carries no package-lock.json.
RUN npm install --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# ---- vendor -----------------------------------------------------------------
# Built on the runtime's PHP, not composer's: the composer image ships 8.5,
# which some locked dependencies refuse to install under.
FROM php:8.3-fpm-alpine AS vendor

RUN apk add --no-cache git unzip
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
# The scripts hook artisan, which is not here yet, so skip them for this layer.
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader

# ---- runtime ----------------------------------------------------------------
FROM php:8.3-fpm-alpine AS runtime

# install-php-extensions pulls the build toolchain, compiles, then drops it
# again, so intl's ICU is the only weight left behind.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_sqlite opcache intl \
    && rm -f /usr/local/bin/install-php-extensions

# tzdata so Asia/Jakarta resolves, sqlite for the database and cache stores,
# su-exec to drop root for artisan during boot.
RUN apk add --no-cache nginx supervisor tzdata sqlite sqlite-libs su-exec \
    && rm -rf /var/cache/apk/*

ENV TZ=Asia/Jakarta

COPY docker/php.ini /usr/local/etc/php/conf.d/99-app.ini
# Replaces the stock config outright, so php-fpm.d/*.conf is not included and
# the pool below is the only one that exists.
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/conf.d /etc/supervisor/conf.d

WORKDIR /var/www/html

COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY --from=assets /app/public/build ./public/build

COPY docker/entrypoint.sh /usr/local/bin/entrypoint

RUN chmod +x /usr/local/bin/entrypoint \
    && addgroup -g 1000 app \
    && adduser -u 1000 -G app -s /bin/sh -D app \
    && mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
        /run/nginx \
        /var/lib/nginx/tmp \
    && php artisan package:discover --ansi \
    && chown -R app:app /var/www/html /run/nginx /var/lib/nginx

EXPOSE 80

# supervisord stays root: it is what lets nginx and php-fpm masters drop their
# workers to app, and what lets the entrypoint chown the mounted volumes.
ENTRYPOINT ["entrypoint"]
CMD ["supervisord", "-c", "/etc/supervisor/supervisord.conf"]
