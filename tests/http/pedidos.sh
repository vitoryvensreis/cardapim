#!/usr/bin/env bash
# Teste HTTP de ponta a ponta: aba Entrega e pagamento (gerente), finalizacao do pedido pelo cliente
# (entrega por bairro/raio, retirada, dinheiro com troco, Pix pelo Asaas com aviso e consulta) e acompanhamento.
# Usa o servidor FALSO tests/fakes/integracoes-fake.php (Asaas, WAHA, CEP e mapa).
# Uso: bash tests/http/pedidos.sh <base> <slug> <base-do-fake>
set -Eeuo pipefail
base="$1"
slug="$2"
fake="$3"
senha='Senha#CI2026'
g="$base/$slug/gerencia"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
falhas=0

ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }
contem() { if grep -q -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
json() { php -r '$d = json_decode(file_get_contents($argv[1]), true); $v = $d; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null; } echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : ($v === null ? "null" : json_encode($v)));' "$1" "$2"; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
login_equipe() {
  local t; rm -f "$1"; t="$(token "$1" "$base/login")"
  curl -s -o /dev/null -c "$1" -b "$1" -w '%{http_code}' --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"
}
enviar() { # jar url [campo=valor ...] -> "codigo location"
  local jar="$1" url="$2" t args=()
  shift 2
  t="$(token "$jar" "$g/entrega-pagamento")"
  for campo in "$@"; do args+=(--data-urlencode "$campo"); done
  curl -s -o "$tmp/resp.html" -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"
}
sessao() { curl -s -c "$1" -b "$1" -o "$tmp/sessao.json" "$base/api/v1/cliente"; json "$tmp/sessao.json" csrf; }
post() { # jar csrf caminho json -> codigo http (corpo em $tmp/r.json)
  curl -s -c "$1" -b "$1" -o "$tmp/r.json" -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $2" --data "$4" "$base$3"
}
get() { curl -s -c "$1" -b "$1" -o "$tmp/r.json" -w '%{http_code}' "$base$2"; }
ultimo_codigo() { curl -s "$fake/_teste/wpp-mensagens" | php -r '$d = json_decode(stream_get_contents(STDIN), true); $l = $d["linhas"] ?? []; for ($i = count($l) - 1; $i >= 0; $i--) { if (strpos($l[$i], $argv[1]) !== false && preg_match("/\*(\d{6})\*/", $l[$i], $m)) { echo $m[1]; exit; } }' "$1"; }
chave() { php -r 'echo bin2hex(random_bytes(16));'; }

echo "Gerente: Entrega e pagamento"
gj="$tmp/gerente"
esperar "gerente entra" "$(login_equipe "$gj" ci_gerente)" "303"
esperar "aba abre" "$(curl -s -o "$tmp/aba.html" -b "$gj" -w '%{http_code}' "$g/entrega-pagamento")" "200"
contem "aba tem formas de pagamento" "$tmp/aba.html" 'name="pag_dinheiro"'
contem "Pix pelo app bloqueado sem Asaas" "$tmp/aba.html" 'Precisa da sua conta Asaas conectada'
contem "menu mostra a aba" "$tmp/aba.html" '/gerencia/entrega-pagamento'
oj="$tmp/outro"
login_equipe "$oj" ci_outro_gerente >/dev/null
esperar "gerente de outro restaurante nao abre (403)" "$(curl -s -o /dev/null -b "$oj" -w '%{http_code}' "$g/entrega-pagamento")" "403"
esperar "gerente de outro restaurante nao salva (403)" "$(curl -s -o /dev/null -b "$oj" -w '%{http_code}' -X POST "$g/entrega-pagamento/areas")" "403"
esperar "POST sem CSRF volta com erro" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' -X POST "$g/entrega-pagamento")" "303"
esperar "horario: sempre aberto (para o teste)" "$(enviar "$gj" "$g/perfil/horarios" modo=sempre | cut -d' ' -f1)" "303"
esperar "Pix pelo app sem Asaas recusado (422)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 pag_pix_online=1 | cut -d' ' -f1)" "422"
esperar "modo sem forma de pagamento recusado (422)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 | cut -d' ' -f1)" "422"
esperar "salvar entrega, retirada e formas" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 entrega_minutos_min=30 entrega_minutos_max=50 retirada_minutos=20 pag_pix_entrega=1 pag_debito=1 pag_credito=1 pag_dinheiro=1)" "303 $g/entrega-pagamento"
esperar "localizacao pelo aparelho" "$(enviar "$gj" "$g/entrega-pagamento/localizacao" origem=aparelho latitude=-23.5614 longitude=-46.6559 | cut -d' ' -f1)" "303"
esperar "localizacao invalida recusada" "$(enviar "$gj" "$g/entrega-pagamento/localizacao" origem=aparelho latitude=abc longitude=1 | cut -d' ' -f1)" "303"
esperar "faixa ate 3 km por R\$ 7,50 (minimo R\$ 10)" "$(enviar "$gj" "$g/entrega-pagamento/areas" tipo=raio raio_km=3 taxa=7,50 pedido_minimo=10,00 | cut -d' ' -f1)" "303"
esperar "faixa repetida recusada (422)" "$(enviar "$gj" "$g/entrega-pagamento/areas" tipo=raio raio_km=3,0 taxa=1 | cut -d' ' -f1)" "422"
esperar "bairro Pinheiros por R\$ 9,00" "$(enviar "$gj" "$g/entrega-pagamento/areas" tipo=bairro bairro=Pinheiros cidade='São Paulo' taxa=9,00 | cut -d' ' -f1)" "303"
esperar "bairro sem nome recusado (422)" "$(enviar "$gj" "$g/entrega-pagamento/areas" tipo=bairro bairro= cidade='São Paulo' | cut -d' ' -f1)" "422"
curl -s -b "$gj" "$g/entrega-pagamento" -o "$tmp/aba.html"
contem "lista mostra a faixa" "$tmp/aba.html" 'Até 3 km'
contem "lista mostra o bairro" "$tmp/aba.html" 'Pinheiros'
contem "localizacao definida" "$tmp/aba.html" 'Localização do restaurante definida'
curl -s -b "$gj" "$g/entrega-pagamento/testar?cep=01414000&numero=10" -o "$tmp/teste.html"
contem "testar endereco: dentro do raio" "$tmp/teste.html" 'Entrega disponível'
curl -s -b "$gj" "$g/entrega-pagamento/testar?cep=04538133&numero=10" -o "$tmp/teste.html"
contem "testar endereco: fora do raio" "$tmp/teste.html" 'Fora da área de entrega'

echo "Cliente entra pelo WhatsApp da plataforma"
aj="$tmp/admin"
esperar "administrador entra" "$(login_equipe "$aj" ci_master)" "303"
t="$(token "$aj" "$base/painel/integracoes/whatsapp")"
curl -s -o /dev/null -c "$aj" -b "$aj" --data-urlencode "_csrf=$t" "$base/painel/integracoes/whatsapp/conectar"
sessao_wpp="$(ls -t "$(php -r 'echo sys_get_temp_dir();')/cardapim-fake-integracoes" | grep -o 'wpp-deliveryzim_plataforma_[a-f0-9]*' | head -1 | sed 's/^wpp-//')"
curl -s "$fake/_teste/wpp-conectar/$sessao_wpp" >/dev/null
curl -s -b "$aj" "$base/painel/integracoes/whatsapp/estado" | grep -q '"estado":"conectado"' && ok "WhatsApp da plataforma conectado" || falha "WhatsApp da plataforma nao conectou"
entrar_cliente() { # jar telefone nome
  local c csrf
  csrf="$(sessao "$1")"
  post "$1" "$csrf" /api/v1/cliente/codigo "{\"telefone\":\"$2\"}" >/dev/null
  c="$(ultimo_codigo "$sessao_wpp|55$2|")"
  post "$1" "$csrf" /api/v1/cliente/entrar "{\"codigo\":\"$c\"}" >/dev/null
  csrf="$(json "$tmp/r.json" csrf)"
  if [[ "$(json "$tmp/r.json" etapa)" == "nome" ]]; then post "$1" "$csrf" /api/v1/cliente/cadastro "{\"nome\":\"$3\"}" >/dev/null; fi
  json "$tmp/r.json" cliente.primeiro_nome
}
cj="$tmp/cliente"
esperar "cliente 1 conectado" "$(entrar_cliente "$cj" 85977776666 'Pedido Teste CI')" "Pedido"
cj2="$tmp/cliente2"
sleep 1
esperar "cliente 2 conectado" "$(entrar_cliente "$cj2" 85966665555 'Outra Pessoa CI')" "Outra"
csrf="$(sessao "$cj")"

echo "CEP, entrega e paginas"
esperar "CEP encontrado" "$(get "$cj" /api/v1/cep/01414000)" "200"
esperar "rua do CEP" "$(json "$tmp/r.json" logradouro)" "Rua Haddock Lobo"
esperar "CEP inexistente" "$(get "$cj" /api/v1/cep/99999999)" "404"
dentro='{"cep":"01414000","logradouro":"Rua Haddock Lobo","numero":"100","bairro":"Cerqueira César","cidade":"São Paulo","estado":"SP"}'
bairro='{"cep":"05422000","logradouro":"Rua dos Pinheiros","numero":"50","bairro":"Pinheiros","cidade":"São Paulo","estado":"SP"}'
fora='{"cep":"04538133","logradouro":"Avenida Brigadeiro Faria Lima","numero":"3000","bairro":"Itaim Bibi","cidade":"São Paulo","estado":"SP"}'
esperar "entrega sem CSRF (419)" "$(curl -s -o /dev/null -w '%{http_code}' -b "$cj" -H 'Content-Type: application/json' --data "{\"endereco\":$dentro}" "$base/api/v1/restaurantes/$slug/entrega")" "419"
esperar "conferir entrega (dentro do raio)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/entrega" "{\"endereco\":$dentro}")" "200"
esperar "entrega disponivel" "$(json "$tmp/r.json" entrega)" "true"
esperar "taxa da faixa de km" "$(json "$tmp/r.json" taxa_centavos)" "750"
esperar "pedido minimo da faixa" "$(json "$tmp/r.json" pedido_minimo_centavos)" "1000"
post "$cj" "$csrf" "/api/v1/restaurantes/$slug/entrega" "{\"endereco\":$bairro}" >/dev/null
esperar "bairro cadastrado tem prioridade sobre o raio" "$(json "$tmp/r.json" taxa_centavos)" "900"
post "$cj" "$csrf" "/api/v1/restaurantes/$slug/entrega" "{\"endereco\":$fora}" >/dev/null
esperar "fora do raio" "$(json "$tmp/r.json" entrega)" "false"
contem "mensagem diz a distancia" "$tmp/r.json" 'entregamos at'
esperar "endereco incompleto (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/entrega" '{"endereco":{"bairro":"x"}}')" "422"
esperar "pagina finalizar" "$(curl -s -o "$tmp/f.html" -w '%{http_code}' "$base/$slug/finalizar")" "200"
contem "finalizar tem o formulario" "$tmp/f.html" 'data-ck-form'
contem "finalizar carrega o script" "$tmp/f.html" '/assets/js/checkout.js'
esperar "pagina do pedido" "$(curl -s -o "$tmp/p.html" -w '%{http_code}' "$base/$slug/pedido/1")" "200"
esperar "pagina do pedido com id invalido (404)" "$(curl -s -o /dev/null -w '%{http_code}' "$base/$slug/pedido/abc")" "404"

echo "Pedido com entrega e dinheiro"
curl -s "$base/$slug" -o "$tmp/cardapio.html"
# Produto com bastante estoque (a cerveja do cardapio de exemplo); senao, o primeiro disponivel.
php -r 'preg_match_all("/<button[^>]*data-produto=\"(\d+)\"[^>]*data-nome=\"([^\"]*)\"[^>]*data-centavos=\"(\d+)\"[^>]*>/s", file_get_contents($argv[1]), $m, PREG_SET_ORDER); $ok = array_values(array_filter($m, fn ($p) => !str_contains($p[0], "disabled"))); usort($ok, fn ($a, $b) => (int) str_contains($b[2], "Cerveja") <=> (int) str_contains($a[2], "Cerveja")); if ($ok) { echo $ok[0][1], " ", $ok[0][3], "\n"; }' "$tmp/cardapio.html" > "$tmp/produto.txt"
read -r produto preco < "$tmp/produto.txt" || true
[[ -n "${produto:-}" ]] && ok "produto disponivel encontrado ($produto)" || falha "nenhum produto disponivel no cardapio"
sub=$((preco * 2)); total=$((sub + 750))
k1="$(chave)"
corpo="{\"chave\":\"$k1\",\"tipo\":\"entrega\",\"forma_pagamento\":\"dinheiro\",\"troco_para\":\"1000,00\",\"observacao\":\"Interfone 12\",\"itens\":[{\"id\":$produto,\"quantidade\":2,\"observacao\":\"sem cebola\"}],\"endereco\":$dentro}"
anon="$tmp/anonimo"
csrf_anon="$(sessao "$anon")"
esperar "sem login (401)" "$(post "$anon" "$csrf_anon" "/api/v1/restaurantes/$slug/pedidos" "$corpo")" "401"
esperar "sem CSRF (419)" "$(curl -s -o /dev/null -w '%{http_code}' -b "$cj" -H 'Content-Type: application/json' --data "$corpo" "$base/api/v1/restaurantes/$slug/pedidos")" "419"
esperar "troco menor que o total (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "${corpo/1000,00/1,00}")" "422"
esperar "forma nao aceita (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "${corpo/\"dinheiro\"/\"pix_online\"}")" "422"
esperar "fora da area (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"entrega\",\"forma_pagamento\":\"debito\",\"itens\":[{\"id\":$produto,\"quantidade\":1}],\"endereco\":$fora}")" "422"
esperar "produto inexistente (409)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"debito\",\"itens\":[{\"id\":999999,\"quantidade\":1}]}")" "409"
esperar "criar pedido" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "$corpo")" "201"
pedido1="$(json "$tmp/r.json" pedido.id)"
numero1="$(json "$tmp/r.json" pedido.numero)"
[[ "$pedido1" =~ ^[0-9]+$ ]] && ok "pedido criado (#$numero1)" || falha "pedido sem id"
esperar "mesmo envio repetido nao duplica" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "$corpo")" "200"
esperar "repetido devolve o mesmo pedido" "$(json "$tmp/r.json" pedido.id)" "$pedido1"
esperar "acompanhar pedido" "$(get "$cj" "/api/v1/pedidos/$pedido1")" "200"
esperar "status recebido" "$(json "$tmp/r.json" status)" "recebido"
esperar "total calculado no servidor" "$(json "$tmp/r.json" total_centavos)" "$total"
esperar "taxa no pedido" "$(json "$tmp/r.json" taxa_centavos)" "750"
esperar "troco guardado" "$(json "$tmp/r.json" troco_para_centavos)" "100000"
contem "observacao do item" "$tmp/r.json" 'sem cebola'
contem "endereco no pedido" "$tmp/r.json" 'Rua Haddock Lobo'
esperar "outro cliente nao ve o pedido (404)" "$(get "$cj2" "/api/v1/pedidos/$pedido1")" "404"
esperar "sem login nao ve o pedido (401)" "$(get "$anon" "/api/v1/pedidos/$pedido1")" "401"
esperar "endereco lembrado para o proximo pedido" "$(get "$cj" /api/v1/cliente/endereco)" "200"
esperar "rua lembrada" "$(json "$tmp/r.json" endereco.logradouro)" "Rua Haddock Lobo"
esperar "sacola vazia (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"entrega\",\"forma_pagamento\":\"debito\",\"itens\":[],\"endereco\":$dentro}")" "422"

echo "Retirada com cartao"
esperar "pedido para retirar" "$(post "$cj2" "$(sessao "$cj2")" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"credito\",\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pedido2="$(json "$tmp/r.json" pedido.id)"
esperar "numero seguinte" "$(json "$tmp/r.json" pedido.numero)" "$((numero1 + 1))"
get "$cj2" "/api/v1/pedidos/$pedido2" >/dev/null
esperar "retirada sem taxa" "$(json "$tmp/r.json" taxa_centavos)" "0"
contem "forma na retirada" "$tmp/r.json" 'na retirada'

echo "Taxa por forma de pagamento"
esperar "taxa invalida recusada (422)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_entrega=1 pag_debito=1 pag_credito=1 pag_dinheiro=1 taxas_enviado=1 'taxa_tipo[credito]=percentual' 'taxa_valor[credito]=25' | cut -d' ' -f1)" "422"
contem "erro da taxa na tela" "$tmp/resp.html" 'A porcentagem precisa ser de 0,01% a 20%.'
esperar "salvar 10% no credito e R\$ 1,50 no debito" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_entrega=1 pag_debito=1 pag_credito=1 pag_dinheiro=1 taxas_enviado=1 'taxa_tipo[credito]=percentual' 'taxa_valor[credito]=10' 'taxa_tipo[debito]=fixo' 'taxa_valor[debito]=1,50' 'taxa_tipo[dinheiro]=fixo' 'taxa_valor[dinheiro]=9' | cut -d' ' -f1)" "303"
curl -s -b "$gj" "$g/entrega-pagamento" -o "$tmp/aba.html"
contem "aba mostra a taxa salva" "$tmp/aba.html" 'id="taxa-credito-valor" name="taxa_valor.credito." value="10"'
contem "dinheiro nao tem campo de taxa" "$tmp/aba.html" 'Dinheiro nunca tem taxa'
curl -s "$base/$slug/finalizar" -o "$tmp/f.html"
contem "checkout mostra a taxa do credito" "$tmp/f.html" '+ 10%'
contem "checkout mostra a taxa do debito" "$tmp/f.html" '+ R$ 1,50'
taxa_cred=$(( (preco * 1000 + 5000) / 10000 ))
cj3="$tmp/cliente3"
sleep 1
esperar "cliente 3 conectado" "$(entrar_cliente "$cj3" 85955554444 'Taxa Teste CI')" "Taxa"
csrf3="$(sessao "$cj3")"
esperar "taxa diferente da tela (409)" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"credito\",\"taxa_pagamento_centavos\":1,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "409"
esperar "409 aponta a forma de pagamento" "$(json "$tmp/r.json" campo)" "forma_pagamento"
esperar "pedido no credito com taxa" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"credito\",\"taxa_pagamento_centavos\":$taxa_cred,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pedido_taxa="$(json "$tmp/r.json" pedido.id)"
get "$cj3" "/api/v1/pedidos/$pedido_taxa" >/dev/null
esperar "taxa do credito no pedido" "$(json "$tmp/r.json" taxa_pagamento_centavos)" "$taxa_cred"
esperar "total com a taxa" "$(json "$tmp/r.json" total_centavos)" "$((preco + taxa_cred))"
esperar "rotulo da taxa" "$(json "$tmp/r.json" taxa_pagamento_rotulo)" "Taxa do crédito (10%)"
esperar "taxa fixa sem confirmacao (409)" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"debito\",\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "409"
esperar "pedido no debito com taxa fixa" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"debito\",\"taxa_pagamento_centavos\":150,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
get "$cj3" "/api/v1/pedidos/$(json "$tmp/r.json" pedido.id)" >/dev/null
esperar "total com R\$ 1,50" "$(json "$tmp/r.json" total_centavos)" "$((preco + 150))"
esperar "pedido em dinheiro sem taxa" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"dinheiro\",\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
get "$cj3" "/api/v1/pedidos/$(json "$tmp/r.json" pedido.id)" >/dev/null
esperar "dinheiro nunca tem taxa" "$(json "$tmp/r.json" taxa_pagamento_centavos)" "0"
curl -s -b "$gj" "$base/$slug/caixa/delivery/$pedido_taxa" -o "$tmp/cx.html"
contem "caixa mostra a taxa" "$tmp/cx.html" 'Taxa do crédito (10%)'
esperar "tirar as taxas" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_entrega=1 pag_debito=1 pag_credito=1 pag_dinheiro=1 taxas_enviado=1 | cut -d' ' -f1)" "303"
curl -s "$base/$slug/finalizar" -o "$tmp/f.html"
if grep -q '+ 10%' "$tmp/f.html"; then falha "checkout ainda mostra a taxa"; else ok "checkout sem taxa depois de tirar"; fi

echo "Pix pelo app (Asaas do restaurante)"
esperar "conectar Asaas (fake)" "$(enviar "$gj" "$g/integracoes/asaas" ambiente=sandbox chave='$aact_ci_valida_1234567890abcdef' email_avisos=financeiro@example.test | cut -d' ' -f1)" "303"
esperar "ligar Pix pelo app" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_online=1 pag_dinheiro=1 pag_debito=1 pag_credito=1 pag_pix_entrega=1 taxas_enviado=1 'taxa_tipo[pix_online]=fixo' 'taxa_valor[pix_online]=2,00' | cut -d' ' -f1)" "303"
curl -s -b "$gj" "$g/entrega-pagamento" > "$tmp/pagina.html"
contem "Pix na entrega desligado com o Pix pelo app" "$tmp/pagina.html" 'Desligado porque o Pix com QR Code está ligado.'
pix_entrega="{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_entrega\",\"itens\":[{\"id\":$produto,\"quantidade\":1}]}"
esperar "Pix na entrega recusado com o Pix pelo app ligado" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "$pix_entrega")" "422"
pix="{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_online\",\"taxa_pagamento_centavos\":200,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}"
esperar "Pix sem CPF (422)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "$pix")" "422"
esperar "erro aponta o CPF" "$(json "$tmp/r.json" campo)" "cpf"
pix="${pix%\}},\"cpf\":\"529.982.247-25\"}"
esperar "pedido com Pix" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "$pix")" "201"
pedido3="$(json "$tmp/r.json" pedido.id)"
get "$cj" "/api/v1/pedidos/$pedido3" >/dev/null
esperar "aguardando pagamento" "$(json "$tmp/r.json" status)" "aguardando_pagamento"
esperar "taxa do Pix no pedido" "$(json "$tmp/r.json" taxa_pagamento_centavos)" "200"
esperar "total do Pix inclui taxa" "$(json "$tmp/r.json" total_centavos)" "$((preco + 200))"
contem "codigo Pix copia e cola" "$tmp/r.json" '"copia_cola":"000201'
curl -s "$fake/_teste/asaas-cobrancas" > "$tmp/cob.json"
cobranca="$(php -r '$d = json_decode(file_get_contents($argv[1]), true); foreach ($d as $c) { if ($c["externalReference"] === "pedido:" . $argv[2]) { echo $c["id"]; } }' "$tmp/cob.json" "$pedido3")"
[[ -n "$cobranca" ]] && ok "cobranca criada no Asaas com a referencia do pedido" || falha "cobranca nao criada"
valor_cobrado="$(php -r '$d = json_decode(file_get_contents($argv[1]), true); foreach ($d as $c) { if ($c["id"] === $argv[2]) { echo (int) round((float) $c["value"] * 100); break; } }' "$tmp/cob.json" "$cobranca")"
esperar "Asaas recebe o total com a taxa do Pix" "$valor_cobrado" "$((preco + 200))"
curl -s "$fake/_teste/asaas-pagar/$cobranca" > "$tmp/pago.json"
valor="$(json "$tmp/pago.json" value)"
curl -s "$fake/_teste/asaas-webhook" > "$tmp/wh.json"
tk="$(json "$tmp/wh.json" authToken)"
caminho_wh="$(json "$tmp/wh.json" url | sed 's~^https\?://[^/]*~~')"
evento="{\"id\":\"evt_ci_$pedido3\",\"event\":\"PAYMENT_RECEIVED\",\"payment\":{\"id\":\"$cobranca\",\"value\":$valor,\"externalReference\":\"pedido:$pedido3\",\"billingType\":\"PIX\"}}"
esperar "aviso do Asaas aceito" "$(curl -s -o /dev/null -w '%{http_code}' -H "asaas-access-token: $tk" -H 'Content-Type: application/json' --data "$evento" "$base$caminho_wh")" "200"
esperar "aviso repetido nao quebra" "$(curl -s -o /dev/null -w '%{http_code}' -H "asaas-access-token: $tk" -H 'Content-Type: application/json' --data "$evento" "$base$caminho_wh")" "200"
get "$cj" "/api/v1/pedidos/$pedido3" >/dev/null
esperar "Pix confirmado: pedido recebido" "$(json "$tmp/r.json" status)" "recebido"
esperar "pagamento pago" "$(json "$tmp/r.json" pagamento_status)" "pago"
esperar "sem codigo Pix depois de pago" "$(json "$tmp/r.json" pix)" "null"

echo "Pix confirmado pela consulta (sem aviso)"
esperar "outro pedido com Pix (CPF ja guardado)" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_online\",\"taxa_pagamento_centavos\":200,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pedido4="$(json "$tmp/r.json" pedido.id)"
get "$cj" "/api/v1/pedidos/$pedido4" >/dev/null
cobranca4="$(curl -s "$fake/_teste/asaas-cobrancas" | php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach ($d as $c) { if ($c["externalReference"] === "pedido:" . $argv[1]) { echo $c["id"]; } }' "$pedido4")"
curl -s "$fake/_teste/asaas-pagar/$cobranca4" >/dev/null
sleep 9
get "$cj" "/api/v1/pedidos/$pedido4" >/dev/null
esperar "consulta ao Asaas confirma o Pix" "$(json "$tmp/r.json" status)" "recebido"

echo "Pix pela chave do restaurante (um Pix por vez, comprovante pelo WhatsApp)"
banco() { php -r 'require "bootstrap/app.php"; $d = \Cardapim\Core\Database::connect(); $q = $d->prepare($argv[1]); $q->execute(array_slice($argv, 2)); echo implode("|", (array) $q->fetch(PDO::FETCH_NUM));' "$@"; }
cx="$base/$slug/caixa"
# Encomenda Asaas: confirmação antecipada, sem caixa aberto obrigatório, taxa congelada e sem duplicidade.
echo "Recebimento antecipado da encomenda Asaas"
esperar "Pix normal mantém lançamento na conclusão" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido = ?' "$pedido3")" "0"
read -r asaasAgendaProduto asaasAgendaInsumo < <(php tests/http/agendamento-ci.php "$slug" pix-asaas)
asaasAgendaData="$(php -r 'echo date("Y-m-d", strtotime("+2 days"));')"T12:00
esperar "cria encomenda Asaas" "$(post "$cj" "$csrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_online\",\"taxa_pagamento_centavos\":200,\"itens\":[{\"id\":$asaasAgendaProduto,\"quantidade\":1,\"agendamento\":\"$asaasAgendaData\"}]}")" "201"
asaasAgenda="$(json "$tmp/r.json" pedido.id)"
esperar "sem recebimento antes do aceite" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido = ?' "$asaasAgenda")" "0"
enviar "$gj" "$cx/delivery/$asaasAgenda/aceitar" >/dev/null
cobrancaAgenda="$(banco 'SELECT pix_cobranca_id FROM pedidos WHERE id = ?' "$asaasAgenda")"
[[ -n "$cobrancaAgenda" ]] && ok "cobrança da encomenda criada" || falha "cobrança da encomenda ausente"
esperar "aceite não lança recebimento" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido = ?' "$asaasAgenda")" "0"
curl -s "$fake/_teste/asaas-pagar/$cobrancaAgenda" >/dev/null
eventoAgenda="{\"id\":\"evt_ci_agenda_$asaasAgenda\",\"event\":\"PAYMENT_RECEIVED\",\"payment\":{\"id\":\"$cobrancaAgenda\",\"value\":12.00,\"externalReference\":\"pedido:$asaasAgenda\",\"billingType\":\"PIX\"}}"
esperar "webhook confirma encomenda" "$(curl -s -o /dev/null -w '%{http_code}' -H "asaas-access-token: $tk" -H 'Content-Type: application/json' --data "$eventoAgenda" "$base$caminho_wh")" "200"
esperar "webhook repetido aceito" "$(curl -s -o /dev/null -w '%{http_code}' -H "asaas-access-token: $tk" -H 'Content-Type: application/json' --data "$eventoAgenda" "$base$caminho_wh")" "200"
esperar "recebimento Asaas antecipado com data, taxa e sem caixa" "$(banco 'SELECT p.status,p.pagamento_status,pg.forma,pg.valor,pg.taxa,pg.id_caixa IS NULL,pg.criado_em=p.pago_em,p.total,p.consumo_estoque IS NULL FROM pedidos p JOIN pedido_pagamentos pg ON pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante WHERE p.id=?' "$asaasAgenda")" "agendado|pago|pix_online|12.00|2.00|1|1|12.00|1"
esperar "Asaas idempotente" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido = ?' "$asaasAgenda")" "1"
esperar "estoque não muda ao receber Pix Asaas" "$(banco 'SELECT estoque_atual FROM insumos WHERE id = ?' "$asaasAgendaInsumo")" "0.000"
get "$cj" "/api/v1/pedidos/$asaasAgenda" >/dev/null
esperar "cliente acompanha encomenda Asaas paga" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pagamento_status)|$(json "$tmp/r.json" pix)" "agendado|pago|null"
# Simula que o Pix entrou no dia anterior à retirada. Somente os registros recém-criados no CI.
banco 'UPDATE pedidos SET pago_em = DATE_SUB(pago_em, INTERVAL 1 DAY) WHERE id = ?' "$asaasAgenda" >/dev/null
banco 'UPDATE pedido_pagamentos SET criado_em = DATE_SUB(criado_em, INTERVAL 1 DAY) WHERE id_pedido = ?' "$asaasAgenda" >/dev/null
recebimentoAgenda="$(banco 'SELECT id,criado_em,valor FROM pedido_pagamentos WHERE id_pedido=?' "$asaasAgenda")"
banco 'UPDATE insumos SET estoque_atual=5 WHERE id = ?' "$asaasAgendaInsumo" >/dev/null
enviar "$gj" "$cx/delivery/$asaasAgenda/liberar-agendamento" >/dev/null
enviar "$gj" "$cx/delivery/$asaasAgenda/pronto" >/dev/null
enviar "$gj" "$cx/delivery/$asaasAgenda/concluir" >/dev/null
esperar "retirada Asaas preserva data, total e caixa externo" "$(banco 'SELECT status,pagamento_status,id_caixa IS NULL,DATE(pago_em)<DATE(concluido_em) FROM pedidos WHERE id=?' "$asaasAgenda")" "concluido|pago|1|1"
esperar "retirada Asaas não cria outro lançamento" "$(banco 'SELECT id,criado_em,valor FROM pedido_pagamentos WHERE id_pedido=?' "$asaasAgenda")" "$recebimentoAgenda"
banco 'UPDATE produtos SET disponivel=0 WHERE id = ?' "$asaasAgendaProduto" >/dev/null

chave_ok=(pix_chave_enviado=1 pix_chave_tipo=email pix_chave=Pix@Restaurante.test "pix_recebedor=Restaurante Modelo São" "pix_cidade=São Paulo" "pix_whatsapp=(85) 98888-7777")
esperar "Asaas e chave juntos recusado (422)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_online=1 pag_pix_comprovante=1 pag_dinheiro=1 "${chave_ok[@]}" | cut -d' ' -f1)" "422"
contem "aviso de um Pix por vez" "$tmp/resp.html" 'Você só pode usar um tipo de Pix por vez'
esperar "chave invalida recusada (422)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_comprovante=1 pag_dinheiro=1 pix_chave_enviado=1 pix_chave_tipo=cpf pix_chave=123 pix_recebedor=Loja pix_cidade=Fortaleza | cut -d' ' -f1)" "422"
contem "erro aponta a chave" "$tmp/resp.html" 'Digite um CPF válido'
t="$(token "$gj" "$g/entrega-pagamento")"
campos_teste=(); for f in "${chave_ok[@]}"; do campos_teste+=(--data-urlencode "$f"); done
esperar "Ver como fica gera o QR de R\$ 1,00" "$(curl -s -o "$tmp/teste.json" -b "$gj" -w '%{http_code}' -H 'Accept: application/json' --data-urlencode "_csrf=$t" "${campos_teste[@]}" "$g/entrega-pagamento/pix-teste")" "200"
contem "codigo de teste com R\$ 1,00" "$tmp/teste.json" '54041.00'
contem "codigo de teste com a chave" "$tmp/teste.json" 'pix@restaurante.test'
esperar "nada gravado pelo teste" "$(banco 'SELECT pix_chave IS NULL FROM restaurante_entrega_pagamento WHERE id_restaurante = (SELECT id FROM restaurantes WHERE slug = ?)' "$slug")" "1"
esperar "ligar o Pix pela chave (desliga o Asaas)" "$(enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_pix_comprovante=1 pag_pix_entrega=1 pag_dinheiro=1 "${chave_ok[@]}" taxas_enviado=1 'taxa_tipo[pix_comprovante]=fixo' 'taxa_valor[pix_comprovante]=1,00' | cut -d' ' -f1)" "303"
esperar "chave guardada no padrao do banco" "$(banco 'SELECT pag_pix_online, pag_pix_comprovante, pag_pix_entrega, pix_chave_tipo, pix_chave, pix_recebedor, pix_cidade, pix_whatsapp FROM restaurante_entrega_pagamento WHERE id_restaurante = (SELECT id FROM restaurantes WHERE slug = ?)' "$slug")" "0|1|0|email|pix@restaurante.test|Restaurante Modelo Sao|Sao Paulo|85988887777"
curl -s -b "$gj" "$g/entrega-pagamento" > "$tmp/pagina.html"
contem "aviso de que o sistema nao confirma" "$tmp/pagina.html" 'não confirma pagamentos feitos pela chave'
curl -s "$base/$slug/finalizar" -o "$tmp/f.html"
contem "checkout oferece o Pix pela chave" "$tmp/f.html" 'value="pix_comprovante"'
contem "checkout explica o comprovante" "$tmp/f.html" 'envia o comprovante pelo WhatsApp'
cj3="$tmp/cliente3"
esperar "cliente do Pix pela chave conectado" "$(entrar_cliente "$cj3" 85944443333 'Pix Chave CI')" "Pix"
csrf3="$(sessao "$cj3")"
esperar "Pix na entrega recusado com a chave ligada" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_entrega\",\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "422"
esperar "pedido com Pix pela chave" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_comprovante\",\"taxa_pagamento_centavos\":100,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pc1="$(json "$tmp/r.json" pedido.id)"
get "$cj3" "/api/v1/pedidos/$pc1" >/dev/null
esperar "Pix pela chave vai na hora para o restaurante" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pagamento_status)" "recebido|pendente"
esperar "cliente fica na tela do QR (modo chave)" "$(json "$tmp/r.json" pix.modo)" "chave"
esperar "Pix pela chave sem prazo" "$(json "$tmp/r.json" pix.expira_em_segundos)" "null"
esperar "total com a taxa do Pix pela chave" "$(json "$tmp/r.json" total_centavos)" "$((preco + 100))"
contem "copia e cola com a chave do restaurante" "$tmp/r.json" '0014br.gov.bcb.pix0120pix@restaurante.test'
contem "link do WhatsApp do comprovante" "$tmp/r.json" 'wa.me.\{1,2\}5585988887777?text=Ol'
esperar "restaurante ja ve o pedido" "$(banco 'SELECT status, pix_expira_em IS NULL FROM pedidos WHERE id = ?' "$pc1")" "recebido|1"
esperar "linha do tempo pede o comprovante" "$(banco "SELECT COUNT(*) FROM pedido_eventos WHERE id_pedido = ? AND descricao LIKE '%solicitar o comprovante%'" "$pc1")" "1"
curl -s -b "$gj" "$cx/delivery/$pc1" -o "$tmp/cx.html"
contem "caixa ve Pix a confirmar" "$tmp/cx.html" 'Pix a confirmar'
contem "caixa pode aceitar antes de confirmar o Pix" "$tmp/cx.html" 'Aceitar e preparar'
contem "botao para confirmar o Pix" "$tmp/cx.html" 'Confirmar pagamento Pix'
esperar "outro cliente nao envia comprovante do pedido (404)" "$(post "$cj2" "$(sessao "$cj2")" "/api/v1/pedidos/$pc1/comprovante" '{}')" "404"
esperar "enviar comprovante" "$(post "$cj3" "$csrf3" "/api/v1/pedidos/$pc1/comprovante" '{}')" "200"
contem "comprovante devolve o WhatsApp" "$tmp/r.json" 'wa.me'
esperar "enviar de novo nao duplica" "$(post "$cj3" "$csrf3" "/api/v1/pedidos/$pc1/comprovante" '{}')" "200"
esperar "um aviso de comprovante so" "$(banco "SELECT COUNT(*) FROM pedido_eventos WHERE id_pedido = ? AND descricao LIKE 'Cliente avisou que mandou o comprovante%'" "$pc1")" "1"
get "$cj3" "/api/v1/pedidos/$pc1" >/dev/null
esperar "comprovante enviado, ainda na tela do QR" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" comprovante.enviado)|$(json "$tmp/r.json" pix.modo)" "recebido|true|chave"
aceite="$(enviar "$gj" "$cx/delivery/$pc1/aceitar")"
esperar "Aceitar com o Pix a confirmar: em preparo" "$(banco 'SELECT status, pagamento_status FROM pedidos WHERE id = ?' "$pc1")" "em_preparo|pendente"
esperar "depois do aceite abre a confirmacao do Pix" "$(echo "$aceite" | grep -c 'confirmar-pix=1')" "1"
curl -s -b "$gj" "$cx/delivery/$pc1?confirmar-pix=1" -o "$tmp/cx.html"
contem "popup Confirmar pagamento Pix aberto" "$tmp/cx.html" 'data-confirmar-pix data-abrir'
contem "popup com Pix nao recebido" "$tmp/cx.html" 'Pix não recebido'
get "$cj3" "/api/v1/pedidos/$pc1" >/dev/null
esperar "cliente continua no QR ate confirmar" "$(json "$tmp/r.json" pix.modo)" "chave"
esperar "concluir sem confirmar o Pix recusado" "$(enviar "$gj" "$cx/delivery/$pc1/concluir" >/dev/null; banco 'SELECT status FROM pedidos WHERE id = ?' "$pc1")" "em_preparo"
enviar "$gj" "$cx/delivery/$pc1/confirmar-pix" >/dev/null
esperar "Recebi o comprovante: pago, continua em preparo" "$(banco 'SELECT status, pagamento_status FROM pedidos WHERE id = ?' "$pc1")" "em_preparo|pago"
esperar "Pix pela chave normal mantém lançamento na conclusão" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido=?' "$pc1")" "0"
get "$cj3" "/api/v1/pedidos/$pc1" >/dev/null
esperar "cliente vai para o acompanhamento" "$(json "$tmp/r.json" pix)|$(json "$tmp/r.json" status)" "null|em_preparo"
esperar "confirmar de novo nao muda nada" "$(enviar "$gj" "$cx/delivery/$pc1/confirmar-pix" | cut -d' ' -f1)" "303"
esperar "pedido para o Pix nao recebido" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_comprovante\",\"taxa_pagamento_centavos\":100,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pc2="$(json "$tmp/r.json" pedido.id)"
enviar "$gj" "$cx/delivery/$pc2/aceitar" >/dev/null
enviar "$gj" "$cx/delivery/$pc2/cancelar" "motivo=Pix não recebido. Pagamento não confirmado." >/dev/null
esperar "Pix nao recebido cancela o pedido" "$(banco 'SELECT status FROM pedidos WHERE id = ?' "$pc2")" "cancelado"
get "$cj3" "/api/v1/pedidos/$pc2" >/dev/null
esperar "cliente ve o cancelamento (sem o QR)" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pix)" "cancelado|null"
contem "cliente ve o motivo" "$tmp/r.json" 'Pix n'
esperar "pedido antigo aguardando o Pix" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_comprovante\",\"taxa_pagamento_centavos\":100,\"itens\":[{\"id\":$produto,\"quantidade\":1}]}")" "201"
pc3="$(json "$tmp/r.json" pedido.id)"
# Pedido de antes desta regra (nascia "aguardando pagamento" com prazo): o prazo vencido ainda cancela.
php -r 'require "bootstrap/app.php"; \Cardapim\Core\Database::connect()->prepare("UPDATE pedidos SET status = ?, pix_expira_em = ? WHERE id = ?")->execute(["aguardando_pagamento", date("Y-m-d H:i:s", time() - 60), $argv[1]]);' "$pc3"
esperar "comprovante depois do prazo recusado (409)" "$(post "$cj3" "$csrf3" "/api/v1/pedidos/$pc3/comprovante" '{}')" "409"
esperar "prazo vencido cancela o pedido antigo" "$(banco 'SELECT status FROM pedidos WHERE id = ?' "$pc3")" "cancelado"

echo "Agendamentos online: estoque zerado, aceite, agenda, preparo e devolução"
read -r agendaProduto agendaInsumo < <(php tests/http/agendamento-ci.php "$slug" online)
agendaData="$(php -r 'echo date("Y-m-d", strtotime("+2 days"));')"
agendaQuando="$agendaData"T12:00
php -r 'require "bootstrap/app.php"; \Cardapim\Core\RateLimiter::padrao(15,3600)->limpar("pedido-ip|127.0.0.1");'
esperar "sacola mista recusada" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"dinheiro\",\"itens\":[{\"id\":$agendaProduto,\"quantidade\":2,\"agendamento\":\"$agendaQuando\"},{\"id\":$produto,\"quantidade\":1}]}")" "422"
esperar "encomenda sem saldo criada" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"dinheiro\",\"itens\":[{\"id\":$agendaProduto,\"quantidade\":2,\"agendamento\":\"$agendaQuando\"}]}")" "201"
agp="$(json "$tmp/r.json" pedido.id)"
esperar "encomenda aguarda aceite sem baixa" "$(banco 'SELECT status, consumo_estoque IS NULL, agendado_para FROM pedidos WHERE id = ?' "$agp")" "recebido|1|$agendaData 12:00:00"
esperar "aceite sem saldo" "$(enviar "$gj" "$cx/delivery/$agp/aceitar" | cut -d' ' -f1)" "303"
esperar "aceite não inicia produção" "$(banco 'SELECT status, consumo_estoque IS NULL FROM pedidos WHERE id = ?' "$agp")" "agendado|1"
esperar "calendário mensal padrão" "$(curl -s -b "$gj" -o "$tmp/agenda.html" -w '%{http_code}' "$g/agendamentos?data=$agendaData")" "200"
contem "calendário encontra encomenda" "$tmp/agenda.html" "/caixa/delivery/$agp"
enviar "$gj" "$cx/delivery/$agp/liberar-agendamento" >/dev/null
esperar "não libera sem insumos" "$(banco 'SELECT status FROM pedidos WHERE id = ?' "$agp")" "agendado"
banco 'UPDATE insumos SET estoque_atual=5 WHERE id = ?' "$agendaInsumo" >/dev/null
enviar "$gj" "$cx/delivery/$agp/liberar-agendamento" >/dev/null
esperar "liberação inicia preparo" "$(banco 'SELECT status FROM pedidos WHERE id = ?' "$agp")" "em_preparo"
esperar "baixa somente na liberação" "$(banco 'SELECT estoque_atual FROM insumos WHERE id = ?' "$agendaInsumo")" "3.000"
enviar "$gj" "$cx/delivery/$agp/liberar-agendamento" >/dev/null
esperar "liberação repetida não baixa de novo" "$(banco 'SELECT estoque_atual FROM insumos WHERE id = ?' "$agendaInsumo")" "3.000"
enviar "$gj" "$cx/delivery/$agp/cancelar" "motivo=Teste encomenda cancelada" >/dev/null
esperar "cancelamento devolve o saldo" "$(banco 'SELECT estoque_atual FROM insumos WHERE id = ?' "$agendaInsumo")" "5.000"
banco 'UPDATE produtos SET disponivel=0 WHERE id = ?' "$agendaProduto" >/dev/null

echo "Encomenda Pix pela chave: QR somente após aceite e acompanhamento após confirmação"
read -r pixAgendaProduto pixAgendaInsumo < <(php tests/http/agendamento-ci.php "$slug" pix-chave)
esperar "solicitação de encomenda com Pix" "$(post "$cj3" "$csrf3" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"retirada\",\"forma_pagamento\":\"pix_comprovante\",\"taxa_pagamento_centavos\":100,\"itens\":[{\"id\":$pixAgendaProduto,\"quantidade\":1,\"agendamento\":\"$agendaQuando\"}]}")" "201"
pixAgenda="$(json "$tmp/r.json" pedido.id)"
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "antes do aceite sem Pix ou comprovante" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pix)|$(json "$tmp/r.json" comprovante)" "recebido|null|null"
esperar "antes do aceite não gera QR" "$(banco 'SELECT pix_copia_cola IS NULL FROM pedidos WHERE id = ?' "$pixAgenda")" "1"
esperar "antes do aceite não envia comprovante" "$(post "$cj3" "$csrf3" "/api/v1/pedidos/$pixAgenda/comprovante" '{}')" "409"
enviar "$gj" "$cx/delivery/$pixAgenda/aceitar" >/dev/null
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "aceite disponibiliza o Pix pela chave" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pagamento_status)|$(json "$tmp/r.json" pix.modo)" "agendado|pendente|chave"
contem "QR usa a chave do restaurante" "$tmp/r.json" '0014br.gov.bcb.pix0120pix@restaurante.test'
contem "link de envio de comprovante disponível" "$tmp/r.json" 'wa.me'
codigoAgenda="$(json "$tmp/r.json" pix.copia_cola)"
# Simula uma encomenda aceita com o codigo ausente (fixture isolada do CI).
banco 'UPDATE pedidos SET pix_copia_cola = NULL WHERE id = ?' "$pixAgenda" >/dev/null
get "$cj2" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "outro cliente não gera QR da encomenda" "$(banco 'SELECT pix_copia_cola IS NULL FROM pedidos WHERE id = ?' "$pixAgenda")" "1"
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "acompanhamento recupera o QR ausente" "$(json "$tmp/r.json" pix.copia_cola)" "$codigoAgenda"
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "consultas repetidas preservam QR" "$(json "$tmp/r.json" pix.copia_cola)" "$codigoAgenda"
esperar "enviar comprovante da encomenda" "$(post "$cj3" "$csrf3" "/api/v1/pedidos/$pixAgenda/comprovante" '{}')" "200"
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "comprovante enviado mantém QR até conferência" "$(json "$tmp/r.json" comprovante.enviado)|$(json "$tmp/r.json" pix.modo)" "true|chave"
enviar "$gj" "$cx/delivery/$pixAgenda/confirmar-pix" >/dev/null
get "$cj3" "/api/v1/pedidos/$pixAgenda" >/dev/null
esperar "Pix confirmado volta à agenda sem QR" "$(json "$tmp/r.json" status)|$(json "$tmp/r.json" pagamento_status)|$(json "$tmp/r.json" pix)" "agendado|pago|null"
esperar "pagamento não inicia preparo ou baixa estoque" "$(banco 'SELECT status, consumo_estoque IS NULL FROM pedidos WHERE id = ?' "$pixAgenda")" "agendado|1"
esperar "estoque permanece zerado" "$(banco 'SELECT estoque_atual FROM insumos WHERE id = ?' "$pixAgendaInsumo")" "0.000"
esperar "Pix pela chave lança recebimento imediatamente com taxa" "$(banco 'SELECT pg.forma,pg.valor,pg.taxa,pg.id_caixa IS NULL,pg.id_user IS NOT NULL,pg.criado_em=p.pago_em,p.total FROM pedidos p JOIN pedido_pagamentos pg ON pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante WHERE p.id=?' "$pixAgenda")" "pix|11.00|1.00|1|1|1|11.00"
pixRegistro="$(banco 'SELECT id,criado_em,valor FROM pedido_pagamentos WHERE id_pedido=?' "$pixAgenda")"
enviar "$gj" "$cx/delivery/$pixAgenda/confirmar-pix" >/dev/null
esperar "confirmar Pix novamente preserva lançamento" "$(banco 'SELECT id,criado_em,valor FROM pedido_pagamentos WHERE id_pedido=?' "$pixAgenda")" "$pixRegistro"
esperar "apenas um lançamento pela chave" "$(banco 'SELECT COUNT(*) FROM pedido_pagamentos WHERE id_pedido=?' "$pixAgenda")" "1"
banco 'UPDATE insumos SET estoque_atual=5 WHERE id = ?' "$pixAgendaInsumo" >/dev/null
enviar "$gj" "$cx/delivery/$pixAgenda/liberar-agendamento" >/dev/null
enviar "$gj" "$cx/delivery/$pixAgenda/pronto" >/dev/null
enviar "$gj" "$cx/delivery/$pixAgenda/concluir" >/dev/null
esperar "retirada pela chave não muda caixa do recebimento" "$(banco 'SELECT status,pagamento_status,id_caixa IS NULL FROM pedidos WHERE id=?' "$pixAgenda")" "concluido|pago|1"
esperar "retirada pela chave não duplica lançamento" "$(banco 'SELECT id,criado_em,valor FROM pedido_pagamentos WHERE id_pedido=?' "$pixAgenda")" "$pixRegistro"
banco 'UPDATE produtos SET disponivel=0 WHERE id = ?' "$pixAgendaProduto" >/dev/null

echo "Limpeza"
enviar "$gj" "$g/integracoes/asaas/desconectar" >/dev/null
enviar "$gj" "$g/entrega-pagamento" aceita_entrega=1 aceita_retirada=1 pag_dinheiro=1 pag_debito=1 pag_credito=1 pag_pix_entrega=1 taxas_enviado=1 >/dev/null
t="$(token "$aj" "$base/painel/integracoes/whatsapp")"
curl -s -o /dev/null -c "$aj" -b "$aj" --data-urlencode "_csrf=$t" "$base/painel/integracoes/whatsapp/desconectar"
ok "integracoes de teste desligadas"

if [[ "$falhas" -gt 0 ]]; then
  echo "$falhas falha(s) nos pedidos."
  exit 1
fi
echo "OK: entrega e pagamento, finalizacao do pedido (entrega, retirada, Pix) e acompanhamento."
