# Imagen de producción: Apache con PHP 8.4. Render no tiene entorno nativo de PHP.

FROM composer:2 AS dependencias
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts --no-interaction

FROM php:8.4-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && docker-php-ext-enable opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-manodura.ini"
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/puertos.conf /etc/apache2/ports.conf

WORKDIR /var/www/html
COPY --from=dependencias /app ./
# El código queda de solo lectura (la imagen base deja esta carpeta abierta a todos);
# Laravel solo escribe en storage y bootstrap/cache.
RUN chown root:root . && chmod 755 . \
    && chown -R www-data:www-data storage bootstrap/cache

# Render define PORT (10000 por defecto). Con un puerto alto, Apache no necesita root.
ENV PORT=10000
EXPOSE 10000
USER www-data
# La imagen base pide SIGWINCH (cierre gradual); Render envía SIGTERM y aquí se usa la misma señal.
STOPSIGNAL SIGTERM
CMD ["sh", "docker/inicio.sh"]
