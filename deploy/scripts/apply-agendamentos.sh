#!/usr/bin/env bash
# Backup completo antes da agendamentos (coluna nova em restaurante_entrega_pagamento).
set -Eeuo pipefail
umask 077
root="/home/escotilhaprodutora-cardapim/apps/cardapim"
app="$root/current"
backups="$root/shared/backups"
[[ "$(id -un)" == "escotilhaprodutora-cardapim" ]] || { echo "Usuario inesperado"; exit 1; }
test -f "$app/database/verify-agendamentos.php"
mkdir -p "$backups"
status="$(php8.4 "$app/database/migrate.php" --status)"
pending="$(printf '%s\n' "$status" | sed -n 's/^PENDENTE //p')"

if [[ -z "$pending" ]]; then php8.4 "$app/database/verify-agendamentos.php" --verify; exit 0; fi
while IFS= read -r migration; do
    case "$migration" in
        20261212100000_agendamento_produto.php|20261212110000_agendamento_pedidos.php) ;;
        *) echo "Migration inesperada; abortando."; exit 1 ;;
    esac
done <<< "$pending"
cnf="$(mktemp "$backups/.mysql-agendamentos-XXXXXXXX.cnf")"
temp=""
cleanup() { rm -f -- "$cnf"; [[ -z "$temp" || ! -e "$temp" ]] || rm -f -- "$temp"; }
trap cleanup EXIT
php8.4 "$app/database/write-backup-config.php" "$cnf"
backup="$backups/cardapim-before-agendamentos-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
temp="$backup.tmp"
mysqldump --defaults-extra-file="$cnf" --single-transaction --quick --no-tablespaces --skip-lock-tables --set-charset --databases cardapim | gzip -c > "$temp"
gzip -t "$temp"
test -s "$temp"
chmod 600 "$temp"
mv -- "$temp" "$backup"
temp=""
echo "Backup validado para a agendamentos."
php8.4 "$app/database/migrate.php" --apply
php8.4 "$app/database/verify-agendamentos.php" --verify
echo "Agendamentos aplicados."
