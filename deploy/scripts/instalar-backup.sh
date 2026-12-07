#!/usr/bin/env bash
# Instala (ou atualiza) o backup diario do Cardapim. Rodar como root na VPS:
#   bash /home/escotilhaprodutora-cardapim/apps/cardapim/current/deploy/scripts/instalar-backup.sh
#
# Copia o script para uma pasta do root (/usr/local/lib/cardapim-backup), para que a conta do site
# nao consiga alterar um script que roda como root. Cria a chave de cifra se ainda nao existir.
# Os timers so sao ligados quando config, rclone.conf e as contas do banco estiverem prontos.
# Guia: docs/deploy/banco-protecao-e-backup.md
set -Eeuo pipefail
umask 077

[[ "$(id -u)" == "0" ]] || { echo "Rode como root."; exit 1; }
origem="$(cd "$(dirname "$0")/../backup" && pwd)"
lib="/usr/local/lib/cardapim-backup"
config_dir="/etc/cardapim-backup"

if ! command -v rclone >/dev/null; then
  echo "Instalando rclone..."
  apt-get update -qq && apt-get install -y -qq rclone
fi

install -d -m 755 -o root -g root "$lib"
install -m 755 -o root -g root "$origem/backup.sh" "$lib/backup.sh"
install -d -m 700 -o root -g root "$config_dir" /var/backups/cardapim

[[ -f "$config_dir/config" ]] || install -m 600 "$origem/config.example" "$config_dir/config"
[[ -f "$config_dir/rclone.conf" ]] || install -m 600 "$origem/rclone.conf.example" "$config_dir/rclone.conf"

chave_nova=0
if [[ ! -s "$config_dir/chave" ]]; then
  openssl rand -base64 48 > "$config_dir/chave"
  chmod 600 "$config_dir/chave"
  chave_nova=1
fi

for u in cardapim-backup@.service cardapim-backup-diario.timer cardapim-backup-binlogs.timer cardapim-backup-testar.timer; do
  install -m 644 "$origem/$u" "/etc/systemd/system/$u"
done
systemctl daemon-reload
echo "Script e timers instalados."

pendente=()
# shellcheck source=/dev/null
DESTINO=""; source "$config_dir/config"
[[ -n "$DESTINO" ]] || pendente+=("Preencher DESTINO em $config_dir/config")
grep -q 'COLE_AQUI' "$config_dir/rclone.conf" && pendente+=("Preencher as chaves do R2 em $config_dir/rclone.conf")
[[ -s "$config_dir/backup.cnf" ]] || pendente+=("Criar as contas do banco: deploy/scripts/banco-usuarios.sh --criar")

if (( chave_nova )); then
  echo
  echo "=========================================================================="
  echo " CHAVE DOS BACKUPS CRIADA. Guarde agora no seu gerenciador de senhas,"
  echo " junto com a APP_KEY do .env. Sem ela os backups NAO podem ser abertos."
  echo " Para ver a chave: cat $config_dir/chave"
  echo "=========================================================================="
fi

if (( ${#pendente[@]} )); then
  echo
  echo "Falta antes de ligar os timers:"
  printf '  - %s\n' "${pendente[@]}"
  echo "Depois rode este instalador de novo."
  exit 0
fi

RCLONE_CONFIG="$config_dir/rclone.conf" rclone lsf --s3-no-check-bucket "$DESTINO" >/dev/null \
  || { echo "Nao consegui acessar $DESTINO. Confira o rclone.conf."; exit 1; }

echo "Rodando o primeiro backup agora..."
systemctl start cardapim-backup@diario.service
systemctl enable --now cardapim-backup-diario.timer cardapim-backup-binlogs.timer cardapim-backup-testar.timer
echo
journalctl -u cardapim-backup@diario.service -n 5 --no-pager
echo
systemctl list-timers 'cardapim-backup*' --no-pager
echo "Backup instalado e ligado."
