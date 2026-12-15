FROM php:8.5-cli-trixie

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev librdkafka-dev unzip \
    && docker-php-ext-install pdo_pgsql \
    && pecl install redis-6.3.0 rdkafka-6.0.5 \
    && docker-php-ext-enable redis rdkafka \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer
COPY start.sh /usr/local/bin/start.sh

WORKDIR /app

ARG APP_UID=1000
RUN useradd --create-home --uid "$APP_UID" laravel \
    && mkdir vendor && chown laravel:laravel vendor

USER laravel
CMD ["sh", "/usr/local/bin/start.sh"]
