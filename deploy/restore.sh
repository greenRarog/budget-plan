#!/bin/sh
# Восстановление рабочего окружения из копии, сделанной deploy/backup.sh.
# Запуск от root из каталога проекта на сервере:
#   deploy/restore.sh /var/backups/budget-plan/<время>/db.dump
#   deploy/restore.sh /var/backups/budget-plan/<время>/db.dump /var/backups/budget-plan-keys/<время>/keys.snap
# Без второго файла восстанавливается только база, с ним — ещё и сервис ключей.
#
# Сервер бюджета, интерфейс и расписание останавливаются и сами не запускаются. После базы:
#   1. применяются новые таблицы, если исходники новее копии;
#   2. завершаются все сессии: копия вернула и те, что владельцы успели завершить;
#   3. по журналу удалений повторяются удаления аккаунтов — копия о них не знает;
#   4. каждый оставшийся бюджет читается целиком.
# Пароли после восстановления — те, что были на момент копии. Листы, записанные после копии, потеряны.
set -eu
dump=${1:?Укажите файл db.dump}
snapshot=${2:-}
[ -s "$dump" ] || { echo "Нет файла $dump" >&2; exit 1; }
[ -z "$snapshot" ] || [ -s "$snapshot" ] || { echo "Нет файла $snapshot" >&2; exit 1; }
dump=$(readlink -f "$dump")
[ -z "$snapshot" ] || snapshot=$(readlink -f "$snapshot")
cd "$(dirname "$0")/.."
compose=${COMPOSE:-docker compose -f compose.production.yaml}
artisan() { $compose run --rm --no-deps -T api php artisan "$@"; }

$compose stop api web scheduler
$compose exec -T db pg_restore -U budget --clean --if-exists --no-owner --single-transaction -d budget < "$dump"
echo "База восстановлена."

if [ -n "$snapshot" ]; then
  $compose run --rm --no-deps -T --entrypoint /bin/sh keys-init -c '
    set -eu
    export BAO_ADDR=http://keys:8200
    BAO_TOKEN=$(sed -n "s/.*\"root_token\": *\"\([^\"]*\)\".*/\1/p" /bootstrap/init.json)
    export BAO_TOKEN
    cat > /tmp/keys.snap
    bao operator raft snapshot restore -force /tmp/keys.snap >&2
  ' < "$snapshot"
  echo "Сервис ключей восстановлен."
  # Снимок вернул прежний токен приложения или не знает нынешнего: выпускаем действующий.
  $compose run --rm --no-deps -T keys-init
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
