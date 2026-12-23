# Права приложения в сервисе ключей: только ключи бюджетов и только нужные операции.
path "transit/keys/budget-*" {
  capabilities = ["create", "update", "read", "delete"]
}

path "transit/encrypt/budget-*" {
  capabilities = ["update"]
}

path "transit/decrypt/budget-*" {
  capabilities = ["update"]
}

path "transit/rewrap/budget-*" {
  capabilities = ["update"]
}
