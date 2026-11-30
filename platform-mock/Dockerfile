FROM php:8.3-cli-alpine
RUN apk add --no-cache sqlite-dev curl-dev \
    && docker-php-ext-install pdo_sqlite curl
WORKDIR /app
COPY . /app
EXPOSE 8081
CMD ["php", "-S", "0.0.0.0:8081", "-t", "/app/public"]
