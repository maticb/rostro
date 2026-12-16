FROM node:24-trixie-slim AS node
FROM php:8.5-cli-trixie AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev librdkafka-dev unzip \
    && docker-php-ext-install pdo_pgsql \
    && pecl install redis-6.3.0 rdkafka-6.0.5 \
    && docker-php-ext-enable redis rdkafka \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

RUN docker-php-ext-install pcntl

COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer

WORKDIR /app

ARG APP_UID=1000
RUN useradd --create-home --uid "$APP_UID" laravel \
    && mkdir vendor && chown laravel:laravel vendor

USER laravel

FROM runtime AS web

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
USER root
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && mkdir node_modules && chown laravel:laravel node_modules
USER laravel
