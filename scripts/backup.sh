#!/bin/sh
# Резервная копия локального стенда: база и сервис ключей.
# Запуск: ./scripts/backup.sh каталог-для-копии
#
# В копию входят:
#   db.dump   — база. Данные бюджетов в ней зашифрованы, без сервиса ключей она не читается;
#   keys.snap — снимок сервиса ключей. Вместе с ключом распечатывания он открывает базу,
#               поэтому хранить его нужно отдельно от копии базы.
# Журнал удалений в копию не входит и назад не откатывается: по нему после восстановления
# повторяются удаления аккаунтов.
#
# Это локальная схема: снимок делается корневым токеном из тома keys-bootstrap.
# В рабочем окружении копии делает отдельная учётная запись с правом только на снимок.
set -eu
target=${1:?Укажите каталог для копии}
cd "$(dirname "$0")/.."
compose=${COMPOSE:-docker compose}

mkdir -p "$target"
chmod 700 "$target"
umask 077
$compose exec -T db pg_dump -U budget -Fc budget > "$target/db.dump"
$compose run --rm --no-deps -T --entrypoint /bin/sh keys-init -c '
  set -eu
  export BAO_ADDR=http://keys:8200
  BAO_TOKEN=$(sed -n "s/.*\"root_token\": *\"\([^\"]*\)\".*/\1/p" /bootstrap/init.json)
  export BAO_TOKEN
  bao operator raft snapshot save /tmp/keys.snap >&2
  cat /tmp/keys.snap
' > "$target/keys.snap"
[ -s "$target/db.dump" ] && [ -s "$target/keys.snap" ] || { echo "Копия не получилась" >&2; exit 1; }
echo "Копия готова: $target (db.dump, keys.snap)"
