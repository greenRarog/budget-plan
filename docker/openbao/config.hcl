# Локальный сервис ключей. Данные лежат в томе, ключ распечатывания — в отдельном томе.
# TLS выключен только потому, что сервис доступен лишь внутри сети Docker Compose.
# В рабочем окружении нужны TLS и распечатывание через внешний сервис ключей.
ui            = false
disable_mlock = true
api_addr      = "http://keys:8200"

cluster_addr  = "http://keys:8201"

storage "raft" {
  path    = "/openbao/file"
  node_id = "local"
}

listener "tcp" {
  address     = "0.0.0.0:8200"
  tls_disable = true
}

seal "static" {
  current_key_id = "local-1"
  current_key    = "file:///openbao/seal/unseal.key"
}
