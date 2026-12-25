#!/bin/sh
# Резервная копия рабочего окружения. Запускать от root из каталога проекта на сервере
# (обычно это делает deploy/daily.sh по таймеру).
#
# Копия раскладывается по трём каталогам, каждый доступен только root:
#   /var/backups/budget-plan/<время>/db.dump        — база. Данные бюджетов в ней зашифрованы.
#   /var/backups/budget-plan-keys/<время>/keys.snap — снимок сервиса ключей.
#   /var/backups/budget-plan-ledger/deletions.jsonl — журнал удалений, только последняя копия.
# База без снимка ключей не читается. Снимок открывается ключом распечатывания, который в копии
# не входит и лежит в /etc/budget-plan/seal. Сначала снимается база, потом ключи: так в снимке
# есть ключ каждого бюджета из копии базы.
# Журнал удалений назад не откатывается: по нему после восстановления повторяются удаления.
set -eu
cd "$(dirname "$0")/.."
umask 077
compose=${COMPOSE:-docker compose -f compose.production.yaml}
db_root=${BACKUP_DB_ROOT:-/var/backups/budget-plan}
keys_root=${BACKUP_KEYS_ROOT:-/var/backups/budget-plan-keys}
ledger_root=${BACKUP_LEDGER_ROOT:-/var/backups/budget-plan-ledger}
keep_days=${BACKUP_KEEP_DAYS:-8}
stamp=$(date -u +%Y%m%dT%H%M%SZ)

install -d -m 700 "$db_root" "$keys_root" "$ledger_root"
rm -rf "$db_root"/.partial-* "$keys_root"/.partial-*
mkdir "$db_root/.partial-$stamp" "$keys_root/.partial-$stamp"

$compose exec -T db pg_dump -U budget -Fc budget > "$db_root/.partial-$stamp/db.dump"
# Копия должна читаться: список её содержимого строит сам PostgreSQL.
$compose exec -T db pg_restore --list < "$db_root/.partial-$stamp/db.dump" > /dev/null
$compose run --rm --no-deps -T --entrypoint /bin/sh keys-init -c '
  set -eu
  export BAO_ADDR=http://keys:8200
  BAO_TOKEN=$(sed -n "s/.*\"root_token\": *\"\([^\"]*\)\".*/\1/p" /bootstrap/init.json)
  export BAO_TOKEN
  bao operator raft snapshot save /tmp/keys.snap >&2
  cat /tmp/keys.snap
' > "$keys_root/.partial-$stamp/keys.snap"
[ -s "$db_root/.partial-$stamp/db.dump" ] && [ -s "$keys_root/.partial-$stamp/keys.snap" ] \
  || { echo "Копия не получилась" >&2; exit 1; }
(cd "$db_root/.partial-$stamp" && sha256sum db.dump > SHA256SUMS)
(cd "$keys_root/.partial-$stamp" && sha256sum keys.snap > SHA256SUMS)
mv "$db_root/.partial-$stamp" "$db_root/$stamp"
mv "$keys_root/.partial-$stamp" "$keys_root/$stamp"

# Журнал удалений только растёт. Копия меньше прежней означает, что журнал потерян:
# прежнюю копию в таком случае не трогаем.
$compose exec -T api sh -c 'cat /var/lib/budget-plan/deletions.jsonl 2>/dev/null || true' > "$ledger_root/.deletions.new"
old_size=$(wc -c < "$ledger_root/deletions.jsonl" 2>/dev/null || echo 0)
new_size=$(wc -c < "$ledger_root/.deletions.new")
if [ "$new_size" -ge "$old_size" ]; then
  mv "$ledger_root/.deletions.new" "$ledger_root/deletions.jsonl"
else
  rm -f "$ledger_root/.deletions.new"
  echo "Журнал удалений на сервере короче своей копии: копия журнала оставлена прежней, разберитесь." >&2
  exit 1
fi

# Старые копии удаляются только после удачной новой.
for root in "$db_root" "$keys_root"; do
  find "$root" -mindepth 1 -maxdepth 1 -type d -name '????????T??????Z' -mtime +"$((keep_days - 1))" -exec rm -rf -- {} +
done
echo "Копия готова: $db_root/$stamp/db.dump, $keys_root/$stamp/keys.snap, $ledger_root/deletions.jsonl"
