#!/bin/sh
# Первая установка рабочего окружения: создаёт .env со случайными секретами и каталог
# для ключа распечатывания сервиса ключей. Запускать от root из каталога проекта на сервере.
# Существующий .env не меняется: смена APP_KEY завершает все сессии, а пароль базы
# записан в самой базе при её создании.
set -eu
cd "$(dirname "$0")/.."
umask 077

seal_parent=${SEAL_PARENT:-/etc/budget-plan}
# Родительский каталог закрыт для всех, кроме root. Вложенный каталог seal сервис ключей
# при первом запуске передаёт своему пользователю в контейнере и кладёт в него ключ.
install -d -m 700 "$seal_parent"
install -d -m 700 "$seal_parent/seal"

if [ -e .env ]; then
  echo ".env уже есть, оставлен как был."
  exit 0
fi

app_key="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
db_password=$(head -c 48 /dev/urandom | base64 | tr -d '/+=\n' | cut -c1-40)
cat > .env <<ENV
# Рабочее окружение. Файл не входит в Git и в образы, права 600.
APP_KEY=$app_key
DB_PASSWORD=$db_password
# Теги образов сервера и интерфейса. При обновлении меняются на новые.
API_IMAGE=${API_IMAGE:-budget-plan-api:local}
WEB_IMAGE=${WEB_IMAGE:-budget-plan-web:local}
ENV
chmod 600 .env
echo "Создан .env. Ключ распечатывания появится в $seal_parent/seal при первом запуске."
