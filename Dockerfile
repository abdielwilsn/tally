# One image for the API, the queue worker and the scheduler. For running the
# project locally, not for production: it includes the development packages, so
# that the tests can run in it too.
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl pdo_pgsql \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
RUN chown www-data:www-data /app
USER www-data
ENV COMPOSER_HOME=/tmp/composer

# Installed before the code is copied, so a code change doesn't download them again.
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader

COPY --chown=www-data:www-data . .

# The app key and webhook secret are generated here, so each machine that builds
# the image gets its own and none is ever committed.
RUN cp .env.example .env \
    && sed -i "s/^PAYMENTX_WEBHOOK_SECRET=.*/PAYMENTX_WEBHOOK_SECRET=$(php -r 'echo bin2hex(random_bytes(32));')/" .env \
    && composer dump-autoload \
    && php artisan key:generate
