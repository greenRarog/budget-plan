#!/bin/sh
# Подготовка локального сервиса ключей: инициализация, модуль Transit, права и токен приложения.
# Повторный запуск ничего не ломает.
set -eu
export BAO_ADDR=http://keys:8200

i=0
until bao status >/dev/null 2>&1 || [ "$?" = "2" ]; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && { echo "Сервис ключей не отвечает" >&2; exit 1; }
  sleep 1
done

if ! bao status -format=json | grep -q '"initialized": *true'; then
  umask 077
  bao operator init -recovery-shares=1 -recovery-threshold=1 -format=json > /bootstrap/init.json
fi

BAO_TOKEN=$(sed -n 's/.*"root_token": *"\([^"]*\)".*/\1/p' /bootstrap/init.json)
export BAO_TOKEN

i=0
until bao status -format=json | grep -q '"sealed": *false'; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && { echo "Сервис ключей запечатан" >&2; exit 1; }
  sleep 1
done

bao secrets list -format=json | grep -q '"transit/"' || bao secrets enable transit >/dev/null
bao policy write budget-app /config/policy.hcl >/dev/null

# Токен приложения продлевается при каждом запуске и перевыпускается, если прежний недействителен.
# Это локальная схема. В рабочем окружении приложение получает короткоживущий токен
# через отдельный способ входа, а корневой токен после настройки отзывается.
if [ -s /app-token/app-token ] && bao token renew "$(cat /app-token/app-token)" >/dev/null 2>&1; then
  :
else
  umask 077
  bao token create -policy=budget-app -no-default-policy -orphan -period=768h -field=token > /app-token/app-token.new
  mv /app-token/app-token.new /app-token/app-token
fi
chown "${APP_UID:-1000}:${APP_GID:-1000}" /app-token/app-token
chmod 400 /app-token/app-token
echo "Сервис ключей готов"
