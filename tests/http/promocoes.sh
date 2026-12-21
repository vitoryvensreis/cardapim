#!/usr/bin/env bash
# Teste HTTP das PROMOCOES (painel da plataforma) e do CUPOM no cadastro, de ponta a ponta com o Asaas falso:
# criar (validacoes, codigo unico, minimo de R$ 5), link ?promo=, cupom aplicado no cadastro, dias gratis da promocao,
# desconto na 1a fatura (PUT /payments no Asaas), limite de usos, cupom de outro plano, pausar e excluir.
# Roda depois de tests/http/planos-cadastro.sh (Asaas da plataforma ja conectado em sandbox).
# Uso: bash tests/http/promocoes.sh <base> <slug-do-restaurante-modelo> <base-do-fake>
set -Eeuo pipefail
base="$1"
fake="$3"
senha='Senha#CI2026'
p="$base/painel"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
falhas=0

ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }
contem() { if grep -q -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
nao_contem() { if grep -q -- "$3" "$2"; then falha "$1 (texto presente: $3)"; else ok "$1"; fi; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
login() {
  local t; rm -f "$1"; t="$(token "$1" "$base/login")"
  curl -s -o /dev/null -c "$1" -b "$1" -w '%{http_code}' --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$3" "$base/login"
}
enviar() { # jar url-completa pagina-do-token campos... -> "codigo location"
  local jar="$1" url="$2" origem="$3" t args=(); shift 3
  t="$(token "$jar" "$origem")"
  for campo in "$@"; do args+=(--data-urlencode "$campo"); done
  curl -s -o "$tmp/resp.html" -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"
}
pagina() { curl -s -o "$tmp/pagina.html" -b "$1" -c "$1" -w '%{http_code}' "$2"; }
cnpj() { php -r '$b = str_pad((string) random_int(10000000, 99999999), 8, "0") . "0001"; $c = static function (string $s, array $p): int { $t = 0; foreach ($p as $i => $w) { $t += (int) $s[$i] * $w; } $r = $t % 11; return $r < 2 ? 0 : 11 - $r; }; $b .= $c($b, [5,4,3,2,9,8,7,6,5,4,3,2]); $b .= $c($b, [6,5,4,3,2,9,8,7,6,5,4,3,2]); echo $b;'; }
cpf() { php -r 'do { $b = (string) random_int(100000000, 999999999); } while (count(array_unique(str_split($b))) === 1); foreach ([10, 11] as $n) { $t = 0; for ($i = 0; $i < $n - 1; $i++) { $t += (int) $b[$i] * ($n - $i); } $r = ($t * 10) % 11; $b .= $r === 10 ? 0 : $r; } echo $b;'; }
sql() { php -r 'require "bootstrap/app.php"; $q = \Cardapim\Core\Database::connect()->prepare($argv[1]); $q->execute(array_slice($argv, 2)); echo implode("|", array_map("strval", $q->fetch(PDO::FETCH_NUM) ?: []));' "$@"; }
id=$(date +%s)$RANDOM
cadastrar() { # jar nome usuario plano_id cupom -> "codigo location"
  local jar="$1" t; rm -f "$jar"
  t="$(token "$jar" "$base/cadastro")"
  curl -s -o "$tmp/cad.html" -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" --data-urlencode "plano_id=$4" --data-urlencode "cupom=$5" \
    --data-urlencode "nome=Teste" --data-urlencode "sobrenome=Promocao" --data-urlencode "cpf=$(cpf)" --data-urlencode "whatsapp=(85) 99876-5432" \
    --data-urlencode "nome_restaurante=$2" --data-urlencode "cnpj=$(cnpj)" --data-urlencode "usuario=$3" --data-urlencode "email=$3@example.test" \
    --data-urlencode "senha=Senha-1234-ok" --data-urlencode "aceite_termos=1" "$base/cadastro"
}

aj="$tmp/adm"; gj="$tmp/ger"
esperar "administrador entra" "$(login "$aj" ci_master "$senha")" "303"
login "$gj" ci_gerente "$senha" >/dev/null

echo "Aba Promoções"
esperar "lista de promoções abre" "$(pagina "$aj" "$p/promocoes")" "200"
contem "menu com Promoções" "$tmp/pagina.html" 'href="/painel/promocoes"'
esperar "gerente não abre promoções (403)" "$(pagina "$gj" "$p/promocoes")" "403"
esperar "formulário abre" "$(pagina "$aj" "$p/promocoes/nova")" "200"
contem "formulário com prévia" "$tmp/pagina.html" 'data-previa'
esperar "POST sem CSRF recusado" "$(curl -s -o /dev/null -b "$aj" -w '%{http_code} %{redirect_url}' --data 'nome=x' "$p/promocoes")" "303 $p"

# Planos pagos para o teste (R$ 100,00 e R$ 60,00 por mes).
r="$(enviar "$aj" "$p/planos" "$p/planos/novo" "nome=Promo Cem $id" periodo=mensal valor=100,00 visibilidade=publico ativo=1)"; cem="${r##*#plano-}"
r="$(enviar "$aj" "$p/planos" "$p/planos/novo" "nome=Promo Sessenta $id" periodo=mensal valor=60,00 visibilidade=publico ativo=1)"; sessenta="${r##*#plano-}"
[[ "$cem" =~ ^[0-9]+$ && "$sessenta" =~ ^[0-9]+$ ]] && ok "planos de teste criados" || falha "planos de teste não criados"

esperar "sem benefício recusado (422)" "$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Vazia $id" dias_gratis=0 desconto_tipo=nenhum planos_modo=todos ativo=1 | cut -d' ' -f1)" "422"
contem "pede um benefício" "$tmp/resp.html" 'Escolha pelo menos um benefício'
esperar "desconto deixando cobrança abaixo de R\$ 5 recusado" "$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Demais $id" dias_gratis=0 desconto_tipo=valor desconto_reais=58,00 desconto_faturas=1 planos_modo=todos ativo=1 | cut -d' ' -f1)" "422"
contem "explica o mínimo do Asaas" "$tmp/resp.html" 'mínimo do Asaas'
esperar "percentual acima de 90% recusado" "$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Muito $id" dias_gratis=0 desconto_tipo=percentual desconto_percentual=95 desconto_faturas=1 planos_modo=todos ativo=1 | cut -d' ' -f1)" "422"

codigo="NATAL$id"
r="$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Natal $id" "codigo=natal $id" dias_gratis=outro dias_outro=10 desconto_tipo=percentual desconto_percentual=50 desconto_faturas=2 \
  planos_modo=escolher "planos[]=$cem" limite_usos=1 ativo=1)"
esperar "criar promoção" "${r%%#*}" "303 $p/promocoes"
promo="${r##*#promocao-}"
esperar "código repetido recusado (422)" "$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Outra $id" "codigo=$codigo" dias_gratis=7 desconto_tipo=nenhum planos_modo=todos ativo=1 | cut -d' ' -f1)" "422"
pagina "$aj" "$p/promocoes" >/dev/null
contem "código normalizado na lista" "$tmp/pagina.html" "$codigo"
contem "benefício em uma frase" "$tmp/pagina.html" '10 dias grátis + 50% de desconto nas 2 primeiras cobranças'
contem "link com o cupom" "$tmp/pagina.html" "/cadastro?promo=$codigo"
contem "vale só para o plano escolhido" "$tmp/pagina.html" "Promo Cem $id mensal"
esperar "edição abre" "$(pagina "$aj" "$p/promocoes/$promo")" "200"
contem "edição mantém os dias" "$tmp/pagina.html" 'value="outro" checked'

echo "Cupom no cadastro"
curl -s "$base/cadastro?promo=$codigo&plano_id=$cem" > "$tmp/cad-link.html"
contem "link aplica o cupom" "$tmp/cad-link.html" "Cupom $codigo aplicado"
curl -s "$base/cadastro?promo=NAOEXISTE$id" > "$tmp/cad-invalido.html"
contem "cupom inexistente avisa" "$tmp/cad-invalido.html" 'Cupom inválido ou expirado'
r="$(cadastrar "$tmp/r1" "Promo Outro Plano $id" "promoa$id" "$sessenta" "$codigo")"
esperar "cupom de outro plano recusado (422)" "${r%% *}" "422"
contem "diz para quais planos vale" "$tmp/cad.html" 'Ele vale para: Promo Cem'

r="$(cadastrar "$tmp/r2" "Promo CI $id" "promob$id" "$cem" "$codigo")"
slug="$(echo "${r#* }" | sed 's~.*/\([a-z0-9-]*\)/gerencia.*~\1~')"
esperar "cadastro com cupom vai para a Assinatura" "${r%% *} ${r#* }" "303 $base/$slug/gerencia/assinatura"
rid="$(sql 'SELECT id FROM restaurantes WHERE slug = ?' "$slug")"
esperar "restaurante já ativo pelos dias grátis" "$(sql 'SELECT status_rest FROM restaurantes WHERE id = ?' "$rid")" "ativo"
esperar "período grátis da promoção (10 dias)" "$(sql 'SELECT DATEDIFF(vence_em, inicio_em) FROM assinaturas WHERE id_restaurante = ? ORDER BY id DESC LIMIT 1' "$rid")" "10"
esperar "assinatura guarda a promoção" "$(sql 'SELECT id_promocao, promo_desconto_tipo, promo_desconto_faturas, promo_faturas_usadas FROM assinaturas WHERE id_restaurante = ? ORDER BY id DESC LIMIT 1' "$rid")" "$promo|percentual|2|1"
esperar "1ª fatura com 50% de desconto" "$(sql 'SELECT valor, valor_original FROM assinatura_faturas WHERE id_restaurante = ? ORDER BY id LIMIT 1' "$rid")" "50.00|100.00"
fatura="$(sql 'SELECT asaas_id FROM assinatura_faturas WHERE id_restaurante = ? ORDER BY id LIMIT 1' "$rid")"
esperar "valor alterado no Asaas" "$(curl -s "$fake/_teste/asaas-cobrancas" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo number_format((float) ($d[$argv[1]]["value"] ?? 0), 2, ".", "");' "$fatura")" "50.00"
esperar "assinatura no Asaas continua com o valor cheio" "$(curl -s "$fake/_teste/asaas-assinaturas" | php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach ($d as $s) { if (($s["externalReference"] ?? "") === $argv[1]) { echo number_format((float) $s["value"], 2, ".", ""); } }' "assinatura:$(sql 'SELECT id FROM assinaturas WHERE id_restaurante = ? ORDER BY id DESC LIMIT 1' "$rid")")" "100.00"
pagina "$tmp/r2" "$base/$slug/gerencia/assinatura" >/dev/null
contem "gerente vê o cupom usado" "$tmp/pagina.html" 'Conta criada com o cupom'
contem "gerente vê a fatura com desconto" "$tmp/pagina.html" 'Com desconto da promoção'
contem "gerente vê quanto falta" "$tmp/pagina.html" 'a próxima cobrança sai'
pagina "$aj" "$p/restaurantes/$rid" >/dev/null
contem "painel mostra a promoção do restaurante" "$tmp/pagina.html" "Entrou com a promoção"
pagina "$aj" "$p/faturas?ambiente=sandbox" >/dev/null
contem "faturas mostram o valor original" "$tmp/pagina.html" 'promoção: de'

r="$(cadastrar "$tmp/r3" "Promo Limite $id" "promoc$id" "$cem" "$codigo")"
esperar "limite de usos respeitado (422)" "${r%% *}" "422"
contem "explica que esgotou" "$tmp/cad.html" 'máximo de vezes'
pagina "$aj" "$p/promocoes" >/dev/null
contem "lista mostra esgotada" "$tmp/pagina.html" 'Esgotada'

echo "Pausar e excluir"
r="$(enviar "$aj" "$p/promocoes" "$p/promocoes/nova" "nome=Semana $id" dias_gratis=7 desconto_tipo=nenhum planos_modo=todos ativo=1)"
semana="${r##*#promocao-}"
esperar "pausar promoção" "$(enviar "$aj" "$p/promocoes/$semana/ativo" "$p/promocoes" | cut -d'#' -f1)" "303 $p/promocoes"
curl -s "$base/cadastro?promo=SEMANA$id" > "$tmp/cad-pausada.html"
contem "cupom pausado não vale" "$tmp/cad-pausada.html" 'Cupom inválido ou expirado'
esperar "promoção usada não é excluída" "$(enviar "$aj" "$p/promocoes/$promo/excluir" "$p/promocoes" | cut -d'#' -f1)" "303 $p/promocoes"
esperar "promoção usada continua no banco" "$(sql 'SELECT COUNT(*) FROM promocoes WHERE id = ?' "$promo")" "1"
esperar "excluir promoção sem uso" "$(enviar "$aj" "$p/promocoes/$semana/excluir" "$p/promocoes")" "303 $p/promocoes"
esperar "promoção sem uso apagada" "$(sql 'SELECT COUNT(*) FROM promocoes WHERE id = ?' "$semana")" "0"
esperar "auditoria registrou" "$(sql "SELECT COUNT(*) FROM log_user WHERE titulo IN ('Promoção criada', 'Promoção pausada', 'Promoção excluída') AND descricao LIKE ?" "%$id%")" "4"

# Planos de teste saem do site.
enviar "$aj" "$p/planos/$cem/ativo" "$p/planos" >/dev/null
enviar "$aj" "$p/planos/$sessenta/ativo" "$p/planos" >/dev/null

if (( falhas > 0 )); then
  echo "FALHOU: $falhas verificacao(oes) de promoções."
  exit 1
fi
echo "OK: promoções no painel, cupom no cadastro, dias grátis e desconto na 1ª fatura."
