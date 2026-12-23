# Сервер API: PHP 8.5, Apache, PostgreSQL. Используется и для команд artisan, composer и тестов.
FROM php:8.5-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev unzip \
 && docker-php-ext-install pdo_pgsql \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer \
    APACHE_DOCUMENT_ROOT=/app/backend/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!/app/backend/!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf
COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini
# Рабочие процессы сервера идут не от root, а от обычного пользователя с тем же номером,
# что у владельца каталога проекта. Пользователю нужна запись в /etc/passwd: без неё Apache
# не может сбросить права и молча продолжает работать от root.
ARG HOST_UID=1000
ARG HOST_GID=1000
RUN (getent group "$HOST_GID" >/dev/null || groupadd --gid "$HOST_GID" app) \
 && useradd --non-unique --uid "$HOST_UID" --gid "$HOST_GID" --no-create-home --home-dir /tmp --shell /usr/sbin/nologin app
ENV APACHE_RUN_USER=app \
    APACHE_RUN_GROUP="#${HOST_GID}"
# Место для журнала удалений вне каталога проекта: сюда подключается отдельный том.
RUN mkdir -p /var/lib/budget-plan && chown "$HOST_UID:$HOST_GID" /var/lib/budget-plan && chmod 700 /var/lib/budget-plan
WORKDIR /app/backend
