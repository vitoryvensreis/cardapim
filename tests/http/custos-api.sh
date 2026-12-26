#!/usr/bin/env bash
# Teste HTTP: Painel > Custos das APIs: permissoes, CSRF, telas, precos, limites e planilha.
# As contas ficam em tests/integration/custos-api.php.
# Uso: bash tests/http/custos-api.sh <base> <slug>
set -Eeuo pipefail
base="$1"; slug="$2"; u="$base/painel/custos"; senha='Senha#CI2026'
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT; falhas=0
ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }
contem() { if grep -qF -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
sem() { if grep -qF -- "$3" "$2"; then falha "$1 (apareceu: $3)"; else ok "$1"; fi; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
ver() { curl -s -b "$1" -c "$1" -o "$tmp/p.html" -w '%{http_code}' "$2"; }
enviar() { local jar="$1" pag="$2" url="$3" t args=(); shift 3; t="$(token "$jar" "$pag")"; for c in "$@"; do args+=(--data-urlencode "$c"); done
  curl -s -o "$tmp/p.html" -c "$jar" -b "$jar" -w '%{http_code}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"; }
entrar() { local t; t="$(token "$1" "$base/login")"; curl -s -o /dev/null -c "$1" -b "$1" --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"; }
sql() { php -r 'require "bootstrap/app.php"; $q = \Cardapim\Core\Database::connect()->query($argv[1]); echo $q->columnCount() > 0 ? $q->fetchColumn() : "";' "$1"; }
[[ "$(sql 'SELECT DATABASE()')" == cardapim_ci ]] || { echo "Somente no banco de CI"; exit 1; }
limpar() { sql 'DELETE FROM api_precos' >/dev/null; sql "DELETE FROM configuracoes WHERE chave IN ('api_custos','api_custos_avisos')" >/dev/null; sql "DELETE FROM api_uso WHERE recurso IN ('=modelo-ci','gemini-3.1-flash-lite')" >/dev/null; }
limpar
hoje="$(sql 'SELECT CURDATE()')"; loja="$(sql "SELECT id FROM restaurantes WHERE slug = '$slug'")"
sql "INSERT INTO api_uso (dia, api, recurso, loja, chamadas, entrada, saida) VALUES ('$hoje','gemini','gemini-3.1-flash-lite',$loja,12,4000000,200000),('$hoje','outras','=modelo-ci',0,1,0,0)" >/dev/null

echo "Permissoes"
esperar "sem login vai para o login" "$(ver "$tmp/v" "$u")" 302
g="$tmp/g"; entrar "$g" ci_gerente
esperar "gerente nao ve" "$(ver "$g" "$u")" 403
esperar "gerente nao exporta" "$(ver "$g" "$u/exportar")" 403
esperar "gerente nao muda limite" "$(curl -s -o /dev/null -w '%{http_code}' -b "$g" --data 'limite[total]=1' "$u/limites")" 403

echo "Telas"
a="$tmp/a"; entrar "$a" ci_master
for aba in resumo envios lojas limites precos; do
  esperar "aba $aba" "$(ver "$a" "$u?aba=$aba")" 200
  sem "aba $aba sem estilo inline" "$tmp/p.html" ' style="'
done
ver "$a" "$u" >/dev/null
contem "gasto em reais" "$tmp/p.html" 'R$ 7,35'
contem "com o que gastou" "$tmp/p.html" '4.000.000 tokens'
contem "por que gastou" "$tmp/p.html" 'Por que gastou'
contem "para que foi usado" "$tmp/p.html" 'Responder clientes com o bot'
contem "menu do painel" "$tmp/p.html" 'href="/painel/custos"'
ver "$a" "$u?aba=lojas" >/dev/null; contem "gasto por loja" "$tmp/p.html" 'Gemini R$ 7,35'
esperar "detalhe da API" "$(ver "$a" "$u/api/gemini")" 200
contem "modelo no detalhe" "$tmp/p.html" 'gemini-3.1-flash-lite'
esperar "API inexistente volta" "$(ver "$a" "$u/api/nada")" 303
esperar "mes invalido usa o atual" "$(ver "$a" "$u?mes=2026-99")" 200

echo "Envios"
sql "DELETE FROM mensagens_envios WHERE destino = '5585912345678'" >/dev/null
sql "INSERT INTO mensagens_envios (criado_em, atualizado_em, loja, canal, motivo, destino, situacao, cobranca, categoria) VALUES (NOW(), NOW(), $loja, 'oficial', 'aviso_pronto', '5585912345678', 4, 'regular', 'utility')" >/dev/null
esperar "gerente nao exporta envios" "$(ver "$g" "$u/envios/exportar")" 403
esperar "filtro por telefone" "$(ver "$a" "$u?aba=envios&telefone=912345678")" 200
contem "telefone escondido na lista" "$tmp/p.html" '(85) 9****-5678'
contem "motivo do envio" "$tmp/p.html" 'Pedido pronto'
contem "quem paga" "$tmp/p.html" 'A loja, direto à Meta'
ver "$a" "$u?aba=envios&telefone=912345678&canal=sms" >/dev/null; contem "sem resultado orienta" "$tmp/p.html" 'Nada com esses filtros'
esperar "filtro invalido nao quebra" "$(ver "$a" "$u?aba=envios&de=x&ate[]=1&loja=abc&pagina=99999999999")" 200
curl -s -b "$a" -o "$tmp/e.csv" "$u/envios/exportar?telefone=912345678"
contem "planilha com o telefone" "$tmp/e.csv" '(85) 91234-5678'
esperar "exportacao na auditoria" "$(sql "SELECT COUNT(*) > 0 FROM log_user WHERE titulo = 'Custos das APIs: envios exportados'")" 1
esperar "atualizar a Meta sem CSRF" "$(curl -s -o /dev/null -w '%{http_code}' -b "$g" -X POST "$u/meta/atualizar")" 403
esperar "atualizar a Meta sem configuracao" "$(enviar "$a" "$u/api/meta" "$u/meta/atualizar")" 303
sql "DELETE FROM mensagens_envios WHERE destino = '5585912345678'" >/dev/null

echo "Precos e limites"
esperar "sem CSRF nao salva" "$(curl -s -o /dev/null -w '%{http_code}' -b "$a" --data 'limite[total]=5' "$u/limites")" 303
esperar "nada gravado sem CSRF" "$(sql "SELECT COUNT(*) FROM configuracoes WHERE chave = 'api_custos'")" 0
esperar "preco invalido (422)" "$(enviar "$a" "$u?aba=precos" "$u/precos" 'p[gemini:gemini-3.1-flash-lite][valor]=abc')" 422
contem "mostra o que digitou" "$tmp/p.html" 'value="abc"'
esperar "salva o preco" "$(enviar "$a" "$u?aba=precos" "$u/precos" 'p[gemini:gemini-3.1-flash-lite][valor]=0,50' 'p[gemini:gemini-3.1-flash-lite][saida]=1,5' 'p[cambio][valor]=5')" 303
ver "$a" "$u" >/dev/null; contem "conta refeita com o preco novo" "$tmp/p.html" 'R$ 11,50'
esperar "salva os limites" "$(enviar "$a" "$u?aba=limites" "$u/limites" 'limite[gemini]=10' 'parar[gemini]=1' 'ligada[gemini]=1' 'ligada[groq]=1' 'ligada[audio]=1')" 303
ver "$a" "$u" >/dev/null
contem "aviso de limite" "$tmp/p.html" 'Limite atingido'
contem "Gemini parado" "$tmp/p.html" 'Parada no limite'
contem "Google desligado" "$tmp/p.html" 'Desligada'
esperar "limite da loja" "$(enviar "$a" "$u?aba=lojas" "$u/lojas/$loja" 'limite=50')" 303
ver "$a" "$u?aba=lojas" >/dev/null; contem "limite da loja na tela" "$tmp/p.html" 'de R$ 50,00'

echo "Planilha"
curl -s -b "$a" -o "$tmp/c.csv" -D "$tmp/h" "$u/exportar"
contem "e um CSV" "$tmp/h" 'text/csv'
contem "linha do Gemini" "$tmp/c.csv" 'gemini-3.1-flash-lite'
contem "formula neutralizada" "$tmp/c.csv" "'=modelo-ci"
esperar "auditoria registrada" "$(sql "SELECT COUNT(*) > 0 FROM log_user WHERE titulo LIKE 'Custos das APIs: limite%'")" 1
limpar
[[ $falhas -eq 0 ]] || { echo "FALHOU: $falhas verificacao(oes) dos custos das APIs."; exit 1; }
echo "OK: custos das APIs."
