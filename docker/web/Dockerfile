# Интерфейс: Node.js LTS. Сборка и запуск Next.js, модульные тесты.
FROM node:26-alpine
# Next.js по умолчанию отправляет разработчику обезличенную статистику. Выключено.
ENV NEXT_TELEMETRY_DISABLED=1 \
    npm_config_update_notifier=false \
    npm_config_fund=false \
    HOME=/tmp
WORKDIR /app/frontend
