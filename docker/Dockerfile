ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# git reads the history, openssl is for the TLS probe tests (Task 13).
# The bind mount from Windows belongs to another user inside the container,
# so git would refuse it as "dubious ownership" without safe.directory.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip openssl \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions mbstring zip pdo_mysql pdo_pgsql \
    && git config --system --add safe.directory '*'

ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
