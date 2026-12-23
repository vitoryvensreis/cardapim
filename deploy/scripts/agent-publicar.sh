#!/usr/bin/env bash
# Publica o instalador do Agent para Windows em /assets/agent/ (enviado pelo CI para shared/agent/novo.exe).
# Args: pasta raiz, versao (X.Y.Z), SHA-256. Nome com a versao: cada versao tem o seu endereco e nunca muda de conteudo.
# versao.json e o que o Agent le para se atualizar e o que os botoes de baixar usam.
set -Eeuo pipefail
umask 022

root="$1"; versao="$2"; sha="$3"
[[ "$root" =~ ^/home/[A-Za-z0-9._-]+/apps/cardapim$ ]] || { echo "Diretorio inseguro"; exit 1; }
[[ "$versao" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$sha" =~ ^[0-9a-f]{64}$ ]] || { echo "Versao ou SHA-256 invalido"; exit 1; }
[[ "$EUID" -ne 0 ]] || { echo "Execute com o usuario nao-root do site"; exit 1; }
pasta="$root/shared/agent"
novo="$pasta/novo.exe"
nome="Deliveryzim-Agent-Setup-$versao.exe"
site="$(sed -n 's/^APP_URL=//p' "$root/shared/.env" | tr -d '"'"'"'\r' | head -n 1)"
site="${site%/}"
[[ "$site" =~ ^https://[A-Za-z0-9.-]+$ ]] || { echo "APP_URL invalida em shared/.env"; exit 1; }

[[ -f "$novo" ]] || { echo "Instalador nao recebido"; exit 1; }
[[ "$(sha256sum "$novo" | cut -d' ' -f1)" == "$sha" ]] || { echo "Instalador corrompido no envio"; exit 1; }
[[ "$(head -c 2 "$novo")" == "MZ" ]] || { echo "Nao e um executavel do Windows"; exit 1; }

atual="$(sed -n 's/.*"versao":"\([0-9.]*\)".*/\1/p' "$pasta/versao.json" 2>/dev/null || true)"
if [[ -n "$atual" && "$(printf '%s\n%s\n' "$atual" "$versao" | sort -V | tail -n 1)" == "$atual" ]]; then
  rm -f -- "$novo"
  echo "A versao $atual ja esta publicada: nada muda (para publicar, aumente __version__ do Agent)."
  exit 0
fi
chmod 644 "$novo"
mv -f "$novo" "$pasta/$nome"

# Link fisico nas releases mais novas (a atual e, se houver um deploy no meio, a que esta entrando). As proximas recebem
# em activate-release.sh.
ligar() {
  local release
  for release in $(ls -dt "$root"/releases/*/ | head -n 3) "$(readlink -f "$root/current")/"; do
    [[ -d "${release}public/assets" ]] || continue
    mkdir -p "${release}public/assets/agent"
    chmod 755 "${release}public/assets/agent"
    ln -f "$pasta/$1" "${release}public/assets/agent/$1"
  done
}

# So anuncia a versao depois que o endereco publico entrega o instalador inteiro.
ligar "$nome"
recebido="$(curl -fsS --max-time 120 "$site/assets/agent/$nome" | sha256sum | cut -d' ' -f1)"
[[ "$recebido" == "$sha" ]] || { echo "O site nao entregou o instalador inteiro: a versao nao foi anunciada"; exit 1; }
printf '{"versao":"%s","url":"%s/assets/agent/%s","sha256":"%s","tamanho":%s}\n' \
  "$versao" "$site" "$nome" "$sha" "$(stat -c %s "$pasta/$nome")" > "$pasta/versao.json.novo"
mv -f "$pasta/versao.json.novo" "$pasta/versao.json"
ligar versao.json
curl -fsS --max-time 20 "$site/assets/agent/versao.json?t=$(date +%s)" | grep -Fq "\"$versao\"" || { echo "O site nao entregou a versao nova"; exit 1; }
echo "Agent $versao no ar: $site/assets/agent/$nome"
