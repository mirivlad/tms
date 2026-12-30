FROM composer:2 AS vendor

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader
RUN composer audit --locked --no-dev

FROM php:8.3.38-apache-trixie

LABEL org.opencontainers.image.source="https://github.com/mirivlad/tms"
LABEL org.opencontainers.image.licenses="AGPL-3.0-or-later"

RUN docker-php-ext-install pdo_mysql opcache \
    && a2enmod headers \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS libc6-dev linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# Refuse runtimes older than the current PHP 8.3 security baseline
# (PHP2Shell CVE-2026-109618 / CVE-2026-109619 and 8.3.37/8.3.38 advisories).
RUN php -r 'exit(version_compare(PHP_VERSION, "8.3.38", ">=") ? 0 : 1);'

WORKDIR /var/www/html

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/uploads.ini /usr/local/etc/php/conf.d/tms-uploads.ini
COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY docker/entrypoint.sh /usr/local/bin/tms-entrypoint

RUN chmod 0755 /usr/local/bin/tms-entrypoint \
    && mkdir -p /var/www/html/var/cache /var/www/html/var/storage/attachments /var/www/html/var/secrets \
    && chown -R www-data:www-data /var/www/html/var

ENTRYPOINT ["tms-entrypoint"]
CMD ["apache2-foreground"]
