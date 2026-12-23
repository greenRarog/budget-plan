# Среда для расчётного ядра и его тестов. Сети и базы ядру не нужно.
FROM php:8.5-cli-alpine
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app/backend/packages/core
