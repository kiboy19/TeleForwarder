# syntax=docker/dockerfile:1.7
# Production image for Rajahemat Laravel web, worker, and scheduler containers.

FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY apps/web/package.json apps/web/package-lock.json* /app/
RUN if [ -f package-lock.json ]; then npm ci; else npm install; fi
COPY apps/web /app
RUN npm run build

FROM dunglas/frankenphp:1-php8.4-bookworm

RUN install-php-extensions \
    pdo_pgsql \
    pgsql \
    bcmath \
    pcntl \
    intl \
    opcache \
    zip

# Prevent PHP stack traces from ever recording function arguments (OTP, 2FA password, encryption keys).
RUN printf "zend.exception_ignore_args = On\nexpose_php = Off\n" > /usr/local/etc/php/conf.d/99-rajahemat-security.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY apps/web/composer.json apps/web/composer.lock /app/
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist

COPY apps/web /app
COPY --from=assets /app/public/build /app/public/build

RUN rm -f /app/bootstrap/cache/*.php /app/.env \
    && composer dump-autoload --optimize --no-dev \
    && mkdir -p /app/storage/app/private/previews /app/storage/framework/cache /app/storage/framework/sessions /app/storage/framework/views /app/bootstrap/cache \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache

ENV SERVER_NAME=:80 \
    DOCUMENT_ROOT=/app/public

EXPOSE 80
CMD ["frankenphp", "php-server", "--listen", ":80", "--root", "/app/public"]
