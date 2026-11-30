FROM php:8.4-cli-alpine

RUN apk add --no-cache postgresql-dev \
    && docker-php-ext-install pdo_pgsql pcntl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --prefer-dist

COPY . /app
RUN chmod +x /app/docker/entrypoint.sh

EXPOSE 8080
ENTRYPOINT ["/app/docker/entrypoint.sh"]
