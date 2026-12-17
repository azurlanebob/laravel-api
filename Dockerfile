# syntax=docker/dockerfile:1

# ==============================================================================
# Stage 1: Official prebuilt PHP 8.4 Alpine + Swoole + pdo_mysql base
# ==============================================================================
FROM phpswoole/swoole:php8.4-alpine AS base

RUN apk add --no-cache tzdata ca-certificates \
    && docker-php-ext-install pcntl

WORKDIR /var/www/html

# ==============================================================================
# Stage 2: Composer dependency builder (production --no-dev)
# ==============================================================================
FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader

# ==============================================================================
# Stage 3: Development target (with Composer + dev dependencies)
# ==============================================================================
FROM base AS dev

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

EXPOSE 8080

CMD ["php", "artisan", "octane:start", "--server=swoole", "--host=0.0.0.0", "--port=8080", "--workers=2", "--task-workers=2"]

# ==============================================================================
# Stage 4: Slim Production Runtime (Alpine + Swoole Octane, non-root user)
# ==============================================================================
FROM base AS production

ARG APP_VERSION=dev

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_VERSION=${APP_VERSION} \
    LOG_CHANNEL=stderr_json \
    OCTANE_SERVER=swoole

RUN addgroup -g 1000 -S app && adduser -u 1000 -S app -G app

COPY --chown=app:app . .
COPY --from=vendor --chown=app:app /var/www/html/vendor ./vendor

RUN rm -f bootstrap/cache/*.php \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R app:app storage bootstrap/cache

USER app

EXPOSE 8080

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD php -r "exit(@file_get_contents('http://127.0.0.1:8080/healthz') === false ? 1 : 0);"

CMD ["php", "artisan", "octane:start", "--server=swoole", "--host=0.0.0.0", "--port=8080", "--workers=auto", "--max-requests=1000"]
