# One image, two roles (see docker/entrypoint.sh):
#   web        serves the feed with FrankenPHP (the default)
#   scheduler  runs the Laravel scheduler: fetches every hour, prunes daily

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts


FROM dunglas/frankenphp:1-php8.4-bookworm

RUN install-php-extensions opcache \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=512M\nexpose_php=Off\n' > "$PHP_INI_DIR/conf.d/zz-app.ini"

WORKDIR /app
COPY --from=vendor /app /app

RUN php artisan package:discover --ansi \
    && mkdir -p /data /config/caddy /config/data \
    && chown -R www-data:www-data /data /config storage bootstrap/cache \
    && setcap -r /usr/local/bin/frankenphp \
    && chmod +x docker/entrypoint.sh

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    CACHE_STORE=file \
    QUEUE_CONNECTION=sync \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/fuelfinder.sqlite \
    PORT=8080 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/config/data

USER www-data
VOLUME /data
EXPOSE 8080

HEALTHCHECK --interval=1m --timeout=5s --start-period=30s \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:".getenv("PORT")."/up") === false ? 1 : 0);'

ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["web"]
