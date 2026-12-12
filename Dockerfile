FROM php:8.5-cli-alpine
RUN docker-php-ext-install pdo_mysql
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize && chown -R www-data:www-data bootstrap/cache storage
USER www-data
CMD ["php", "artisan", "bot:run"]
