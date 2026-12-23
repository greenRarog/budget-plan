#!/bin/sh
# Создаёт случайный ключ распечатывания при первом запуске. Ключ одноразовый и живёт только в локальном томе.
set -eu
if [ ! -s /openbao/seal/unseal.key ]; then
  umask 077
  head -c 32 /dev/urandom > /openbao/seal/unseal.key
fi
chown -R 100:1000 /openbao/seal /openbao/file
chmod 400 /openbao/seal/unseal.key
