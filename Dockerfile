# The hub in one image: FrankenPHP (Caddy + PHP) serving Laravel, with SQLite by default.
# Build and run with docker compose: see README.md.

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM dunglas/frankenphp:1-php8.4-bookworm

RUN install-php-extensions pdo_sqlite pdo_mysql intl zip opcache bcmath pcntl \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'post_max_size = 1M\nupload_max_filesize = 1M\nexpose_php = Off\n' > "$PHP_INI_DIR/conf.d/zz-office.ini"

# Run as an ordinary user that may still bind ports 80 and 443.
RUN useradd --create-home --uid 1000 office \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R office:office /data /config

WORKDIR /app
COPY --from=vendor --chown=office:office /app /app
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/office-entrypoint

# Laravel package discovery (skipped in the vendor stage, which can't boot the app).
RUN php artisan package:discover --ansi && chown -R office:office bootstrap/cache storage

USER office

# SERVER_NAME ":80" serves plain HTTP (on a LAN, or behind your own HTTPS proxy).
# Set it to your domain (office.example.com) and Caddy gets an HTTPS certificate for you.
ENV SERVER_NAME=":80" \
    APP_URL="http://localhost:8080" \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_CONNECTION=sqlite \
    SESSION_DRIVER=database \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync

VOLUME ["/app/storage", "/data"]
EXPOSE 80 443

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);'

ENTRYPOINT ["office-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
