# Base image of the runs on public libraries: PHP with the extensions their suites need, Composer to install them, and
# one memory limit for both tools. bench/Dockerfile adds PCOV on top (see prepare.sh, which builds both).
FROM php:8.4-cli

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip libgmp-dev libicu-dev libonig-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" pcntl bcmath gmp intl mbstring zip; \
    rm -rf /var/lib/apt/lists/*

# An ini file, not -d: php-strain's workers run with the limit of PHP's ini files. brick/math, Valinor and
# libphonenumber-for-php need this much for the recording.
RUN echo 'memory_limit=512M' > "$PHP_INI_DIR/conf.d/zz-memory.ini"

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
