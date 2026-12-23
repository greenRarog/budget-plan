#!/bin/sh
# Проверка интерфейса в настоящих браузерах, только с клавиатуры. Нужен запущенный docker compose up -d.
# Запуск: ./scripts/e2e.sh [браузер...]   — по умолчанию chromium и firefox.
# Файлы сценариев идут по очереди, и перед каждым сбрасываются счётчики попыток входа:
# иначе сам набор тестов упирается в ограничение «20 действий входа в минуту с одного адреса».
# Само ограничение при этом не ослабляется.
set -eu
cd "$(dirname "$0")/.."
status=0
for browser in ${*:-chromium firefox}; do
  for spec in frontend/e2e/*.spec.ts; do
    docker compose exec -T --user "$(id -u):$(id -g)" api php artisan cache:clear >/dev/null
    docker compose run --rm e2e npx playwright test --project="$browser" "e2e/$(basename "$spec")" || status=1
  done
done
exit $status
