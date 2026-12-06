#!/usr/bin/env bash
# Gera as linhas de IP real do Cloudflare para o Nginx a partir da lista oficial.
# Uso (como root, na VPS):
#   bash deploy/scripts/gerar-nginx-cloudflare-ips.sh > /etc/nginx/conf.d/cardapim-cloudflare-ips.conf
#   nginx -t && systemctl reload nginx
# Rodar de novo de tempos em tempos (o Cloudflare raramente muda as faixas).
set -euo pipefail
v4="$(curl -fsS --max-time 20 https://www.cloudflare.com/ips-v4)"
v6="$(curl -fsS --max-time 20 https://www.cloudflare.com/ips-v6)"
valida='^[0-9a-fA-F:.]+/[0-9]{1,3}$'
total=0
echo "# Gerado em $(date -u +%Y-%m-%dT%H:%M:%SZ) por deploy/scripts/gerar-nginx-cloudflare-ips.sh"
for faixa in $v4 $v6; do
  [[ "$faixa" =~ $valida ]] || { echo "Faixa inesperada: $faixa" >&2; exit 1; }
  echo "set_real_ip_from $faixa;"
  total=$((total + 1))
done
[[ "$total" -ge 10 ]] || { echo "Lista do Cloudflare veio incompleta ($total faixas)" >&2; exit 1; }
echo "real_ip_header CF-Connecting-IP;"
echo "real_ip_recursive on;"
