FROM node@sha256:a74d637856659a6f5bb7e8e815a0c9c0be1901711ae0d0279c1e8a53e8d0c27e AS frontend

WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm ci
COPY public/static/hifi public/static/hifi
COPY bin/build-frontend.mjs bin/build-frontend.mjs
RUN npm run build

FROM php@sha256:cc26e15a96c62e9851b836c8f4ebf275092f6c0ae7205b0b768dbb281396b7e7 AS base

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq-dev libonig-dev unzip nginx curl tini; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql mbstring pcntl; \
    rm -rf /var/lib/apt/lists/*

COPY --from=composer@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install --no-dev --no-scripts --no-autoloader

COPY . .
COPY --from=frontend /app/public/build /app/public/build

RUN set -eux; \
    groupadd --gid 10001 app; \
    useradd --uid 10001 --gid app --home-dir /app --shell /usr/sbin/nologin app; \
    mkdir -p storage/logs \
             storage/framework/sessions \
             storage/framework/views \
             storage/framework/cache/data \
             bootstrap/cache \
             /var/log/scrapy_runs; \
    chown -R app:app /app /var/log/scrapy_runs; \
    chmod -R u=rwX,g=rX,o= storage bootstrap/cache /var/log/scrapy_runs

RUN composer dump-autoload --no-dev --optimize

ENV SPAWN_LOG_DIR=/var/log/scrapy_runs \
    SESSION_DRIVER=file \
    CACHE_STORE=file \
    QUEUE_CONNECTION=sync

COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/production.ini
COPY docker/start-dashboard /usr/local/bin/start-dashboard

RUN chmod 0555 /usr/local/bin/start-dashboard

USER app

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl --fail --silent --show-error http://127.0.0.1:8000/up >/dev/null || exit 1

ENTRYPOINT ["tini", "--"]
CMD ["start-dashboard"]

FROM base AS patogupirkti-browser

USER root
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends chromium chromium-sandbox xvfb xauth; \
    rm -rf /var/lib/apt/lists/*

COPY --from=frontend /usr/local/bin/node /usr/local/bin/node
COPY --from=frontend /app/node_modules/playwright-core /app/node_modules/playwright-core

ENV PATOGUPIRKTI_CHROMIUM_PATH=/usr/bin/chromium
USER app
HEALTHCHECK NONE

FROM base AS production
