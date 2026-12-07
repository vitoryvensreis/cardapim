#!/usr/bin/env bash
# Backup do banco e dos arquivos privados do Cardapim, cifrado e enviado para fora da VPS.
# Instalado como root em /usr/local/lib/cardapim-backup/backup.sh por deploy/scripts/instalar-backup.sh
# e chamado pelos timers do systemd:
#
#   backup.sh diario           banco (mysqldump) + .env, chaves e uploads, cifrados, enviados ao destino
#   backup.sh binlogs          envia os binary logs fechados (recuperacao ate o minuto)
#   backup.sh testar           baixa o ultimo backup, restaura num banco de teste, confere e apaga
#
# Configuracao: /etc/cardapim-backup/config (modelo em deploy/backup/config.example).
# Guia: docs/deploy/banco-protecao-e-backup.md
set -Eeuo pipefail
umask 077

config_dir="/etc/cardapim-backup"
# shellcheck source=/dev/null
source "$config_dir/config"

: "${DESTINO:?Defina DESTINO em $config_dir/config}"
: "${SITE_DIR:=/home/escotilhaprodutora-cardapim/apps/cardapim}"
: "${LOCAL_DIR:=/var/backups/cardapim}"
: "${RETENCAO_REMOTA_DIAS:=35}"
: "${RETENCAO_LOCAL_DIAS:=3}"
: "${ALERTA_URL:=}"

export RCLONE_CONFIG="$config_dir/rclone.conf"
chave="$config_dir/chave"
backup_cnf="$config_dir/backup.cnf"
restauracao_cnf="$config_dir/restauracao.cnf"
banco="cardapim"
banco_teste="cardapim_restauracao_teste"
modo="${1:-}"

for f in "$chave" "$backup_cnf" "$RCLONE_CONFIG"; do
  [[ -s "$f" ]] || { echo "Arquivo ausente: $f"; exit 1; }
done
mkdir -p "$LOCAL_DIR"; chmod 700 "$LOCAL_DIR"

avisar() {
  # Aviso opcional para um monitor externo (ex.: healthchecks.io). $1 = "" (ok) ou "fail".
  [[ -z "$ALERTA_URL" ]] && return 0
  curl -fsS -m 10 --retry 3 "$ALERTA_URL${1:+/$1}" >/dev/null 2>&1 || true
}
trap 'echo "FALHA no backup ($modo), linha $LINENO"; avisar fail' ERR
teste_tmp=""
limpar_teste() {
  [[ -n "$teste_tmp" ]] || return 0
  rm -rf -- "$teste_tmp"
  mysql --defaults-extra-file="$restauracao_cnf" -e "DROP DATABASE IF EXISTS $banco_teste" 2>/dev/null || true
}
trap limpar_teste EXIT

cifrar()   { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$chave"; }
decifrar() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$chave"; }

enviar() { rclone copyto --s3-no-check-bucket "$1" "$DESTINO/$2"; }

backup_diario() {
  local ts banco_arq arquivos_arq
  ts="$(date -u +%Y%m%dT%H%M%SZ)"
  banco_arq="$LOCAL_DIR/cardapim-$ts.sql.gz.enc"
  arquivos_arq="$LOCAL_DIR/arquivos-$ts.tar.gz.enc"

  # Sem --databases: o arquivo nao contem "USE cardapim", entao pode ser restaurado em outro nome.
  mysqldump --defaults-extra-file="$backup_cnf" --single-transaction --quick --no-tablespaces \
    --skip-lock-tables --set-charset --triggers --events --hex-blob "$banco" \
    | gzip -c | cifrar > "$banco_arq.tmp"
  decifrar < "$banco_arq.tmp" | gzip -t
  [[ "$(decifrar < "$banco_arq.tmp" | gzip -dc | tail -n1)" == *"Dump completed"* ]] \
    || { echo "Dump incompleto"; exit 1; }
  mv -- "$banco_arq.tmp" "$banco_arq"

  # .env (inclui APP_KEY), chaves de criptografia e uploads (logos, marca).
  # tar sai com 1 quando um arquivo muda durante a leitura (upload no meio): isso nao e falha.
  { tar -C "$SITE_DIR/shared" --ignore-failed-read --warning=no-file-changed \
      -czf - .env storage/keys storage/uploads 2>/dev/null || [[ $? -eq 1 ]]; } \
    | cifrar > "$arquivos_arq.tmp"
  decifrar < "$arquivos_arq.tmp" | gzip -t
  mv -- "$arquivos_arq.tmp" "$arquivos_arq"

  enviar "$banco_arq" "diario/$(basename "$banco_arq")"
  enviar "$arquivos_arq" "diario/$(basename "$arquivos_arq")"

  rclone delete --min-age "${RETENCAO_REMOTA_DIAS}d" "$DESTINO/diario"
  find "$LOCAL_DIR" -maxdepth 1 -type f -name '*.enc' -mtime +"$RETENCAO_LOCAL_DIAS" -delete
  echo "Backup diario enviado: $(basename "$banco_arq") ($(du -h "$banco_arq" | cut -f1))"
}

backup_binlogs() {
  local base dir enviados arquivos ultimo f nome
  base="$(mysql --defaults-extra-file="$backup_cnf" -N -B -e 'SELECT IF(@@log_bin, @@log_bin_basename, "")')"
  if [[ -z "$base" ]]; then echo "Binary log desligado no MySQL; nada a enviar."; return 0; fi
  dir="$(dirname "$base")"
  enviados="$LOCAL_DIR/binlogs-enviados.txt"; touch "$enviados"
  mapfile -t arquivos < <(find "$dir" -maxdepth 1 -type f -regex "$base\.[0-9]+" | sort)
  (( ${#arquivos[@]} > 1 )) || { echo "Nenhum binary log fechado ainda."; return 0; }
  ultimo="${arquivos[-1]}"   # o arquivo em uso continua aberto; vai na proxima rodada
  for f in "${arquivos[@]}"; do
    [[ "$f" == "$ultimo" ]] && continue
    nome="$(basename "$f")"
    grep -qxF "$nome" "$enviados" && continue
    cifrar < "$f" > "$LOCAL_DIR/$nome.enc.tmp"
    enviar "$LOCAL_DIR/$nome.enc.tmp" "binlogs/$nome.enc"
    rm -f -- "$LOCAL_DIR/$nome.enc.tmp"
    echo "$nome" >> "$enviados"
    echo "Binary log enviado: $nome"
  done
  rclone delete --min-age "${RETENCAO_REMOTA_DIAS}d" "$DESTINO/binlogs"
}

testar_restauracao() {
  local ultimo tabelas_prod tabelas_teste restaurantes
  [[ -s "$restauracao_cnf" ]] || { echo "Arquivo ausente: $restauracao_cnf"; exit 1; }
  ultimo="$(rclone lsf "$DESTINO/diario/" --include 'cardapim-*.sql.gz.enc' | sort | tail -n1)"
  [[ -n "$ultimo" ]] || { echo "Nenhum backup encontrado no destino."; exit 1; }
  teste_tmp="$(mktemp -d "$LOCAL_DIR/teste-XXXXXX")"
  rclone copyto "$DESTINO/diario/$ultimo" "$teste_tmp/$ultimo"

  mysql --defaults-extra-file="$restauracao_cnf" -e "DROP DATABASE IF EXISTS $banco_teste; CREATE DATABASE $banco_teste CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  decifrar < "$teste_tmp/$ultimo" | gzip -dc | mysql --defaults-extra-file="$restauracao_cnf" "$banco_teste"

  conta_tabelas() { mysql --defaults-extra-file="$1" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$2'"; }
  tabelas_prod="$(conta_tabelas "$backup_cnf" "$banco")"
  tabelas_teste="$(conta_tabelas "$restauracao_cnf" "$banco_teste")"
  restaurantes="$(mysql --defaults-extra-file="$restauracao_cnf" -N -B -e "SELECT COUNT(*) FROM $banco_teste.restaurantes")"
  echo "Restaurado: $ultimo | tabelas: $tabelas_teste (producao: $tabelas_prod) | restaurantes: $restaurantes"
  (( tabelas_teste > 0 && tabelas_teste >= tabelas_prod - 5 && restaurantes > 0 )) \
    || { echo "Restauracao com diferenca inesperada."; exit 1; }
  echo "Teste de restauracao OK."
}

case "$modo" in
  diario)  backup_diario ;;
  binlogs) backup_binlogs ;;
  testar)  testar_restauracao ;;
  *) sed -n '2,10p' "$0"; exit 2 ;;
esac
# Os binlogs rodam de hora em hora: so avisam o monitor quando falham.
[[ "$modo" == "binlogs" ]] || avisar ""
