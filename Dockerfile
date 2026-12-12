FROM php:8.5-cli-alpine AS build
RUN docker-php-ext-install pdo_mysql
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize

FROM php:8.5-apache
RUN docker-php-ext-install pdo_mysql && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf
RUN a2enmod rewrite
COPY docker/bot.conf /etc/apache2/sites-available/000-default.conf
WORKDIR /app
COPY --from=build /app /app
RUN chown -R www-data:www-data bootstrap/cache storage /var/run/apache2 /var/lock/apache2
USER www-data
EXPOSE 8080
