# A Laravel application with Laravel Octane, for Kura's end-to-end checks under Swoole and RoadRunner.
# Their workers run PHP's CLI, so APCu is enabled for the CLI.
FROM ghcr.io/roadrunner-server/roadrunner:latest AS roadrunner

FROM php:8.4-cli
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y --no-install-recommends git procps unzip && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions apcu swoole pcntl sockets zip @composer \
 && echo 'apc.enable_cli=1' > /usr/local/etc/php/conf.d/zz-apcu-cli.ini
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
ENV APP_DIR=/srv/app COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /srv/app
RUN composer create-project laravel/laravel . --no-interaction --no-progress --prefer-dist \
 && composer require laravel/octane spiral/roadrunner-cli spiral/roadrunner-http --no-interaction --no-progress
