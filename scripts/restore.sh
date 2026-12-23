#!/bin/sh
# Восстановление локального стенда из копии, сделанной scripts/backup.sh.
# Запуск: ./scripts/restore.sh каталог-с-копией [--with-keys]
#   без --with-keys восстанавливается только база;
#   с --with-keys — ещё и сервис ключей из снимка keys.snap.
#
# Сервер бюджета, интерфейс и расписание останавливаются и сами не запускаются. Порядок после восстановления базы:
#   1. применить новые таблицы, если исходники новее копии;
#   2. завершить все сессии: копия вернула и те, что владельцы успели завершить;
#   3. повторить удаления аккаунтов из журнала удалений — копия о них не знает;
#   4. проверить, что каждый оставшийся бюджет читается целиком.
# Пароли после восстановления — те, что были на момент копии.
set -eu
source=${1:?Укажите каталог с копией}
with_keys=${2:-}
cd "$(dirname "$0")/.."
compose=${COMPOSE:-docker compose}
[ -s "$source/db.dump" ] || { echo "Нет файла $source/db.dump" >&2; exit 1; }
artisan() { $compose run --rm -T --user "$(id -u):$(id -g)" api php artisan "$@"; }

$compose stop api web scheduler >/dev/null 2>&1 || true
$compose exec -T db pg_restore -U budget --clean --if-exists --no-owner --single-transaction -d budget < "$source/db.dump"
echo "База восстановлена."

if [ "$with_keys" = "--with-keys" ]; then
  [ -s "$source/keys.snap" ] || { echo "Нет файла $source/keys.snap" >&2; exit 1; }
  $compose run --rm --no-deps -T --entrypoint /bin/sh keys-init -c '
    set -eu
    export BAO_ADDR=http://keys:8200
    BAO_TOKEN=$(sed -n "s/.*\"root_token\": *\"\([^\"]*\)\".*/\1/p" /bootstrap/init.json)
    export BAO_TOKEN
    cat > /tmp/keys.snap
    bao operator raft snapshot restore -force /tmp/keys.snap >&2
  ' < "$source/keys.snap"
  echo "Сервис ключей восстановлен."
fi

artisan migrate --force
artisan sessions:end-all
artisan deletions:apply
if artisan budgets:verify; then
  echo "Готово. Запустить сервер: $compose up -d"
else
  echo "Есть бюджеты, которые не читаются. Сервер не запущен: разберитесь с выводом выше." >&2
  exit 1
fi
