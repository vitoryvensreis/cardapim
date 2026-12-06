#!/usr/bin/env bash
# Isolamento entre restaurantes por ID (IDOR): o gerente do "CI Outro Restaurante", dentro do PROPRIO painel,
# troca o {id} da URL pelo de um registro do Restaurante Modelo. Nada pode aparecer nem mudar.
# Uso: bash tests/http/isolamento.sh http://127.0.0.1:18080
# Requer as contas ci_* (tests/http/criar-contas-ci.php). Somente banco de CI/local.
set -Eeuo pipefail
base="$1"
outro="$base/ci-outro-restaurante"
senha='Senha#CI2026'
raiz="$(cd "$(dirname "$0")/../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
falhas=0

ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }

token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | sed -n '1{s/.*value="//; s/"$//; p;}'; }
login() { # jar usuario -> "codigo"
  local t
  rm -f "$1"
  t="$(token "$1" "$base/login")"
  curl -s -o /dev/null -c "$1" -b "$1" -w '%{http_code}' \
    --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"
}

declare -A alvo
while IFS='=' read -r chave valor; do alvo["$chave"]="$valor"; done < <(php "$raiz/tests/http/isolamento-ci.php" alvos)

oj="$tmp/outro"
esperar "gerente do outro restaurante entra" "$(login "$oj" ci_outro_gerente)" "303"
csrf="$(token "$oj" "$outro/gerencia/estoque/categorias")"
[[ -n "$csrf" ]] || { echo "Sem token CSRF do outro restaurante"; exit 1; }

# GET com ID alheio: nunca 200 e nunca o nome do registro na resposta.
ver() { # rotulo chave caminho_com_ID
  local rotulo="$1" chave="$2" caminho="$3" id="${alvo[${2}_id]:-}" nome="${alvo[${2}_nome]:-}" codigo
  if [[ -z "$id" ]]; then ok "$rotulo (sem registro de teste; pulado)"; return; fi
  codigo="$(curl -s -o "$tmp/resp.html" -b "$oj" -w '%{http_code}' "$outro${caminho//\{id\}/$id}")"
  if [[ "$codigo" == "200" ]]; then
    falha "$rotulo devolveu 200 para ID de outro restaurante ($caminho, id $id)"
  elif [[ -n "$nome" && ! "$nome" =~ ^[0-9]+$ ]] && grep -qF -- "$nome" "$tmp/resp.html"; then
    falha "$rotulo mostrou '$nome' do outro restaurante"
  else
    ok "$rotulo bloqueado ($codigo)"
  fi
}

echo "Leitura com ID de outro restaurante"
ver "produto" produto "/gerencia/estoque/produtos/{id}"
ver "insumo" insumo "/gerencia/estoque/insumos/{id}"
ver "grupo de complementos" grupo "/gerencia/estoque/complementos/{id}"
ver "cupom" cupom "/gerencia/cupons/{id}"
ver "pessoa da equipe" equipe "/gerencia/equipe/{id}"
ver "comanda no caixa" comanda "/caixa/comandas/{id}"
ver "historico da comanda" comanda "/caixa/comandas/{id}/detalhes"
ver "pagar comanda" comanda "/caixa/comandas/{id}/pagar"
ver "comanda no garcom" comanda "/garcom/comandas/{id}"
ver "conta no garcom" comanda "/garcom/comandas/{id}/conta"
ver "pedido do delivery" delivery "/caixa/delivery/{id}"

echo "Alteracao com ID de outro restaurante"
antes="$(php "$raiz/tests/http/isolamento-ci.php" estado)"
mudar() { # chave caminho_com_ID [campo=valor ...]
  local chave="$1" caminho="$2" id="${alvo[${1}_id]:-}" args=()
  shift 2
  [[ -n "$id" ]] || return 0
  for campo in "$@"; do args+=(--data-urlencode "$campo"); done
  curl -s -o /dev/null -b "$oj" -c "$oj" --data-urlencode "_csrf=$csrf" "${args[@]}" "$outro${caminho//\{id\}/$id}" || true
}
mudar produto "/gerencia/estoque/produtos/{id}/pausar"
mudar produto "/gerencia/estoque/produtos/{id}/excluir"
mudar insumo "/gerencia/estoque/insumos/{id}/pausar"
mudar insumo "/gerencia/estoque/insumos/{id}/excluir"
mudar grupo "/gerencia/estoque/complementos/{id}/excluir"
mudar cupom "/gerencia/cupons/{id}/pausar"
mudar cupom "/gerencia/cupons/{id}/excluir"
mudar equipe "/gerencia/equipe/{id}/acesso"
mudar equipe "/gerencia/equipe/{id}/senha" "senha=OutraSenha#2026" "senha_confirmacao=OutraSenha#2026"
mudar equipe "/gerencia/equipe/{id}/excluir"
mudar comanda "/caixa/comandas/{id}/nome" "nome=Invasor"
mudar comanda "/caixa/comandas/{id}/cancelar" "motivo=teste de isolamento"
mudar comanda "/garcom/comandas/{id}/nome" "nome=Invasor"
mudar comanda "/garcom/comandas/{id}/cancelar" "motivo=teste de isolamento"
mudar delivery "/caixa/delivery/{id}/cancelar" "motivo=teste de isolamento"
depois="$(php "$raiz/tests/http/isolamento-ci.php" estado)"
esperar "nenhum registro do Restaurante Modelo mudou" "$depois" "$antes"

echo "Gerente do Restaurante Modelo continua entrando"
mj="$tmp/modelo"
esperar "ci_gerente entra" "$(login "$mj" ci_gerente)" "303"
codigo_ok="$(curl -s -o /dev/null -b "$mj" -w '%{http_code}' "$base/restaurante-modelo-cardapim/gerencia/estoque/produtos")"
esperar "lista de produtos do proprio restaurante abre" "$codigo_ok" "200"

if [[ "$falhas" -gt 0 ]]; then
  echo "Isolamento: $falhas falha(s)."
  exit 1
fi
echo "Isolamento entre restaurantes por ID: OK"
