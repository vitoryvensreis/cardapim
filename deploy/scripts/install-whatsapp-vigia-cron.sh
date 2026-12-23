#!/usr/bin/env bash
# Registra o vigia, os quatro workers de envio e os dois do bot no crontab do usuario do site, sem sudo.
set -euo pipefail
root="${1:?Informe a pasta raiz de releases}"
[[ "$root" =~ ^/home/[A-Za-z0-9._-]+/apps/cardapim$ ]] || { echo "Diretorio inseguro"; exit 1; }
[[ "$EUID" -ne 0 ]] || { echo "Execute com o usuario nao-root do site"; exit 1; }
command -v crontab >/dev/null || { echo "crontab indisponivel"; exit 1; }
php_bin="$(command -v php8.4 || true)"
[[ -n "$php_bin" && -f "$root/current/bin/whatsapp-vigia.php" && -f "$root/current/bin/whatsapp-fila.php" ]] || { echo "PHP 8.4 ou rotina ausente"; exit 1; }
mkdir -p "$root/shared/storage/logs"

marker="# cardapim-whatsapp-vigia"
linha="* * * * * $php_bin $root/current/bin/whatsapp-vigia.php >> $root/shared/storage/logs/whatsapp-vigia.log 2>&1 $marker"
atual="$(crontab -l 2>/dev/null || true)"
# Remove somente a entrada identificada; preserva todas as outras tarefas do site.
sem_antiga="$(printf '%s\n' "$atual" | grep -vF "$marker" | grep -vF '# cardapim-whatsapp-fila-' | grep -vF '# cardapim-whatsapp-bot-' || true)"
workers=()
for slot in 0 1 2 3; do
  workers+=("* * * * * test ! -f $root/current/bin/whatsapp-fila.php || $php_bin $root/current/bin/whatsapp-fila.php $slot >> $root/shared/storage/logs/whatsapp-fila.log 2>&1 # cardapim-whatsapp-fila-$slot")
done
# Bot do WhatsApp: dois workers proprios (a IA demora e nao pode atrasar os avisos). Sem loja com o bot ligado, nao fazem nada.
for slot in 0 1; do
  workers+=("* * * * * test ! -f $root/current/bin/whatsapp-bot.php || $php_bin $root/current/bin/whatsapp-bot.php $slot >> $root/shared/storage/logs/whatsapp-bot.log 2>&1 # cardapim-whatsapp-bot-$slot")
done
{ printf '%s\n' "$sem_antiga"; printf '%s\n' "$linha"; printf '%s\n' "${workers[@]}"; } | sed '/^[[:space:]]*$/d' | crontab -
crontab -l | grep -Fq "$linha" || { echo "Nao foi possivel confirmar a tarefa agendada"; exit 1; }
for worker in "${workers[@]}"; do
  crontab -l | grep -Fq "$worker" || { echo "Worker WhatsApp não confirmado"; exit 1; }
done
echo "Cron do vigia do WhatsApp, quatro workers de envio e dois do bot ativos (a cada minuto)."
