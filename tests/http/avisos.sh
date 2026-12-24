#!/usr/bin/env bash
# Teste HTTP dos AVISOS DO PEDIDO pelo WhatsApp DO RESTAURANTE (fila no banco, envio depois da resposta, sem repetir)
# e do menu do gerente sem Entregas/Mesas (ficam so no modo caixa).
# Usa o servidor FALSO tests/fakes/integracoes-fake.php (WAHA: WhatsApp da plataforma e do restaurante).
# Uso: bash tests/http/avisos.sh <base> <slug> <base-do-fake>
set -Eeuo pipefail
base="$1"
slug="$2"
fake="$3"
senha='Senha#CI2026'
c="$base/$slug/caixa"
g="$base/$slug/gerencia"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
falhas=0
pasta_fake="$(php -r 'echo sys_get_temp_dir();')/cardapim-fake-integracoes"

ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }
contem() { if grep -q -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
nao_contem() { if grep -q -- "$3" "$2"; then falha "$1 (texto presente: $3)"; else ok "$1"; fi; }
json() { php -r '$d = json_decode(file_get_contents($argv[1]), true); $v = $d; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null; } echo is_scalar($v) ? $v : json_encode($v);' "$1" "$2"; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
login_equipe() {
  local t; rm -f "$1"; t="$(token "$1" "$base/login")"
  curl -s -o /dev/null -c "$1" -b "$1" -w '%{http_code}' --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"
}
enviar() { # jar url pagina-do-token [campo=valor ...]
  local jar="$1" url="$2" origem="$3" t args=()
  shift 3
  t="$(token "$jar" "$origem")"
  for campo in "$@"; do args+=(--data-urlencode "$campo"); done
  curl -s -o "$tmp/resp.html" -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"
}
sessao() { curl -s -c "$1" -b "$1" -o "$tmp/sessao.json" "$base/api/v1/cliente"; json "$tmp/sessao.json" csrf; }
post() { curl -s -c "$1" -b "$1" -o "$tmp/r.json" -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $2" --data "$4" "$base$3"; }
chave() { php -r 'echo bin2hex(random_bytes(16));'; }
# Todas as mensagens que o WhatsApp falso recebeu (mensagens com varias linhas viram varias linhas do log).
mensagens() { curl -s "$fake/_teste/wpp-mensagens" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo implode("\n", $d["linhas"] ?? []);' > "$tmp/msgs.txt"; }
quantas() { mensagens; grep -c -- "$1" "$tmp/msgs.txt" || true; }
sessao_nova() { ls -t "$pasta_fake" | grep -o "wpp-$1[a-z0-9_]*" | head -1 | sed 's/^wpp-//'; }
ultimo_codigo() { mensagens; php -r '$l = file($argv[1], FILE_IGNORE_NEW_LINES); for ($i = count($l) - 1; $i >= 0; $i--) { if (strpos($l[$i], $argv[2]) !== false && preg_match("/\*(\d{6})\*/", $l[$i], $m)) { echo $m[1]; exit; } }' "$tmp/msgs.txt" "$1"; }

echo "Menu do gerente"
gj="$tmp/gerente"; cx="$tmp/caixa"; mj="$tmp/moto"; aj="$tmp/admin"
esperar "gerente entra" "$(login_equipe "$gj" ci_gerente)" "303"
esperar "caixa entra" "$(login_equipe "$cx" ci_caixa)" "303"
esperar "motoqueiro entra" "$(login_equipe "$mj" ci_motoqueiro)" "303"
curl -s -b "$gj" "$g/estoque" -o "$tmp/menu.html"
nao_contem "menu sem Entregas" "$tmp/menu.html" "href=\"/$slug/entregas\""
nao_contem "menu sem Mesas" "$tmp/menu.html" "href=\"/$slug/gerencia/mesas\""
contem "menu continua com o Caixa" "$tmp/menu.html" "href=\"/$slug/caixa\""
esperar "endereco antigo de mesas ainda leva ao caixa" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' "$g/mesas")" "303"

echo "Preparar restaurante e WhatsApps"
t="$(token "$gj" "$g/entrega-pagamento")"
curl -s -o /dev/null -b "$gj" -c "$gj" --data-urlencode "_csrf=$t" -d aceita_entrega=1 -d aceita_retirada=1 -d pag_dinheiro=1 -d pag_debito=1 "$g/entrega-pagamento"
t="$(token "$gj" "$g/entrega-pagamento")"
curl -s -o /dev/null -b "$gj" -c "$gj" --data-urlencode "_csrf=$t" -d tipo=bairro --data-urlencode "bairro=Cerqueira César" --data-urlencode "cidade=São Paulo" -d taxa=6,00 "$g/entrega-pagamento/areas"
login_equipe "$aj" ci_master >/dev/null
t="$(token "$aj" "$base/painel/integracoes/whatsapp")"
curl -s -o /dev/null -c "$aj" -b "$aj" --data-urlencode "_csrf=$t" "$base/painel/integracoes/whatsapp/conectar"
plat="$(sessao_nova deliveryzim_plataforma_)"
curl -s "$fake/_teste/wpp-conectar/$plat" >/dev/null
curl -s -b "$aj" "$base/painel/integracoes/whatsapp/estado" >/dev/null
esperar "WhatsApp do restaurante: conectar" "$(enviar "$gj" "$g/integracoes/whatsapp/conectar" "$g/integracoes/whatsapp" | cut -d' ' -f1)" "303"
loja="$(sessao_nova deliveryzim_r)"
curl -s "$fake/_teste/wpp-conectar/$loja" >/dev/null
curl -s -b "$gj" "$g/integracoes/whatsapp/estado" -o "$tmp/estado.json"
esperar "WhatsApp do restaurante conectado" "$(json "$tmp/estado.json" estado)" "conectado"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "tela mostra os avisos automaticos" "$tmp/wpp.html" 'Avisos automáticos para os clientes'
contem "loja nova avisa a saida para entrega" "$tmp/wpp.html" 'value="saiu_entrega" checked'
nao_contem "loja nova manda menos avisos" "$tmp/wpp.html" 'value="em_preparo" checked'
enviar "$gj" "$g/integracoes/whatsapp/avisos" "$g/integracoes/whatsapp" avisos[]=recebido avisos[]=agendado avisos[]=em_preparo avisos[]=pronto avisos[]=saiu_entrega avisos[]=concluido avisos[]=cancelado >/dev/null
esperar "codigo de conexao exige a sessao (CSRF)" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' -d telefone=85988811631 "$g/integracoes/whatsapp/codigo")" "401"
esperar "codigo de conexao: sessao ja conectada recusa com aviso" "$(enviar "$gj" "$g/integracoes/whatsapp/codigo" "$g/integracoes/whatsapp" telefone=85988811631 | cut -d' ' -f1)" "422"
contem "codigo de conexao: orienta gerar novo QR Code" "$tmp/resp.html" 'QR Code'
curl -s -b "$gj" "$g" -o "$tmp/vg.html"
nao_contem "visao geral sem alerta de WhatsApp com a loja conectada" "$tmp/vg.html" 'WhatsApp precisa de atenção'

echo "Saudacao diaria pelo WhatsApp do restaurante"
contem "configuracao de saudacao na tela" "$tmp/wpp.html" "Mensagem de boas-vindas"
# O usuario de teste pode ter horarios do perfil; abrir 24h temporariamente.
sempre_antes="$(php -r 'require "bootstrap/app.php"; echo \Cardapim\Core\Database::connect()->query("SELECT sempre_aberto FROM restaurantes WHERE slug = '\''restaurante-modelo-cardapim'\''")->fetchColumn();')"
esperar "horario de teste sempre aberto" "$(enviar "$gj" "$g/perfil/horarios" "$g/perfil" modo=sempre | cut -d' ' -f1)" "303"
esperar "gerente ativa a saudacao" "$(enviar "$gj" "$g/integracoes/whatsapp/saudacao" "$g/integracoes/whatsapp" saudacao_ativo=1 'saudacao_mensagem=Bem-vindo ao {{restaurante}}! Cardápio {{cardapio}}' | cut -d' ' -f1)" "303"
# Ambos os WhatsApps conectados, loja aberta: o vigia nao pode produzir mensagens de teste.
antes_vigia="$(curl -fsS "$fake/_teste/wpp-mensagens")"
WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-vigia.php
depois_vigia="$(curl -fsS "$fake/_teste/wpp-mensagens")"
esperar "vigia nao envia mensagens periodicas com loja aberta" "$depois_vigia" "$antes_vigia"
for slot in 0 1 2 3; do
    REDIS_HOST=127.0.0.1 REDIS_PORT=6379 WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-fila.php "$slot" --once
done
esperar "workers nao geram mensagens artificiais" "$(curl -fsS "$fake/_teste/wpp-mensagens")" "$antes_vigia"
t_evento="$(date +%s)"
# Webhook do WAHA: protegido pelo segredo da URL + assinatura HMAC-SHA512 com o token da loja (gravado na sessao).
wpp_callback="$base/webhooks/waha/$WAHA_WEBHOOK_TOKEN"
tok_loja="$(curl -s "$fake/_teste/wpp-token/$loja" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"] ?? "";')"
[[ ${#tok_loja} -eq 64 ]] && ok "sessao da loja criada com webhook assinado" || falha "token do webhook ausente na sessao"
waha() { printf '{"id":"evt_ci%s","event":"message","session":"%s","payload":{"id":"CI%s","from":"%s","fromMe":false,"timestamp":%s,"body":"%s"}}' "$RANDOM" "$loja" "$RANDOM" "$1" "$t_evento" "${2:-oi}"; }
assinar() { printf %s "$1" | openssl dgst -sha512 -hmac "$2" | sed 's/^.* //'; }
postar() { curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -H "X-Webhook-Hmac: $(assinar "$1" "${2:-$tok_loja}")" -H 'X-Webhook-Hmac-Algorithm: sha512' --data-binary "$1" "$wpp_callback"; }
esperar "segredo incorreto bloqueado" "$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data-binary '{}' "$base/webhooks/waha/invalido")" "401"
cod_evo="$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data-binary '{}' "$base/webhooks/evolution/qualquer")"
[[ "$cod_evo" == 404 || "$cod_evo" == 405 ]] && ok "endereco antigo da Evolution nao existe mais" || falha "webhook da Evolution ainda responde ($cod_evo)"
evento="$(waha 5585999990001@c.us)"
esperar "sem assinatura bloqueado" "$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data-binary "$evento" "$wpp_callback")" "401"
esperar "assinatura de outra loja bloqueada" "$(postar "$evento" tok-outra)" "401"
esperar "evento que nao e mensagem e ignorado" "$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data-binary "{\"event\":\"session.status\",\"session\":\"$loja\",\"payload\":{}}" "$wpp_callback")" "200"
esperar "recebe mensagem" "$(postar "$evento")" "200"
sleep 1
esperar "primeira saudacao enviada" "$(quantas 'Bem-vindo ao.* Cardápio')" "1"
mensagens
contem "saudacao contem link exclusivo da loja" "$tmp/msgs.txt" "/$slug"
esperar "webhook duplicado" "$(postar "$evento")" "200"
sleep 1
esperar "uma unica saudacao por dia" "$(quantas 'Bem-vindo ao.* Cardápio')" "1"
# Endereco LID e opaco: manter @lid e nao tentar converter para um telefone.
lid='1234567890123456@lid'
esperar "webhook recebe contato LID" "$(postar "$(waha "$lid")")" "200"
sleep 1
esperar "saudacao LID enviada" "$(quantas 'Bem-vindo ao.* Cardápio')" "2"
mensagens
contem "resposta enderecada ao LID original" "$tmp/msgs.txt" "$loja|$lid|"
esperar "LID repetido responde HTTP 200" "$(postar "$(waha "$lid")")" "200"
sleep 1
esperar "LID sem duplicacao no dia" "$(quantas 'Bem-vindo ao.* Cardápio')" "2"
postar "$(waha 120363000000000000@g.us)" >/dev/null
esperar "grupo nao recebe saudacao" "$(quantas 'Bem-vindo ao.* Cardápio')" "2"
# Teste automatico (WhatsApp da plataforma -> loja): reconhecido pelo codigo, nunca vira boas-vindas.
esperar "mensagem de teste automatico aceita" "$(postar "$(waha 5585999990002@c.us 'Teste automático. Pode ignorar. DZT-ABC123')")" "200"
sleep 1
esperar "teste automatico nao recebe boas-vindas" "$(quantas 'Bem-vindo ao.* Cardápio')" "2"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "diagnostico mostra a saudacao enviada" "$tmp/wpp.html" 'Boas-vindas enviada'
contem "diagnostico mostra repetida no dia" "$tmp/wpp.html" 'Já recebeu as boas-vindas hoje'
contem "diagnostico mostra o grupo ignorado" "$tmp/wpp.html" 'Grupo, status ou número de fora do Brasil'
contem "webhook da sessao conferido" "$tmp/wpp.html" 'Webhook configurado'
contem "envio mostra so o final do numero" "$tmp/wpp.html" 'Final 0001'
# Sessao com o webhook apontando para outro lugar: a tela avisa e o botao corrige.
curl -s -o /dev/null -X PUT -H 'X-Api-Key: chave-waha-ci' -H 'Content-Type: application/json' --data "{\"name\":\"$loja\",\"config\":{\"webhooks\":[{\"url\":\"https://outro.exemplo/x\",\"events\":[\"message\"]}]}}" "$fake/waha/api/sessions/$loja"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "tela avisa webhook errado" "$tmp/wpp.html" 'não está avisando o sistema'
esperar "corrigir recebimento" "$(enviar "$gj" "$g/integracoes/whatsapp/saudacao/webhook" "$g/integracoes/whatsapp" | cut -d' ' -f1)" "303"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "webhook corrigido" "$tmp/wpp.html" 'Webhook configurado'
# Simula a presença do worker: webhook persiste sem enviar; o CLI retoma a fila.
id_loja="$(php -r 'require "bootstrap/app.php"; $q=\Cardapim\Core\Database::connect()->prepare("SELECT id FROM restaurantes WHERE slug=?"); $q->execute([$argv[1]]); echo $q->fetchColumn();' "$slug")"
slot=$((id_loja % 4))
heartbeat="storage/cache/whatsapp-fila-$slot.heartbeat"
mkdir -p storage/cache
touch "$heartbeat"
evento_worker="$(waha 5585999990003@c.us)"
evento_worker="$(printf '%s' "$evento_worker" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $d["payload"]["id"]="false_5585999990003@c.us_ABC123"; echo json_encode($d);')"
esperar "webhook com worker ativo aceita mensagem" "$(postar "$evento_worker")" "200"
esperar "webhook nao dispara diretamente com worker ativo" "$(quantas 'Bem-vindo ao.* Cardápio')" "2"
rm -f "$heartbeat"
sleep 3
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-fila.php "$slot" --once
esperar "worker entrega saudacao agendada" "$(quantas 'Bem-vindo ao.* Cardápio')" "3"
curl -fsS "$fake/_teste/wpp-sinais" > "$tmp/sinais.json"
contem "worker sinaliza processamento" "$tmp/sinais.json" 'startTyping'
contem "worker encerra digitacao" "$tmp/sinais.json" 'stopTyping'
contem "worker confirma somente mensagem atendida" "$tmp/sinais.json" 'false_5585999990003@c.us_ABC123'
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-fila.php "$slot" --once
esperar "worker nao repete saudacao" "$(quantas 'Bem-vindo ao.* Cardápio')" "3"
enviar "$gj" "$g/integracoes/whatsapp/saudacao" "$g/integracoes/whatsapp" 'saudacao_mensagem=Mensagem de teste' >/dev/null
# Restaurar somente modo 24h; os turnos originais foram preservados.
php -r 'require "bootstrap/app.php"; \Cardapim\Core\Database::connect()->prepare("UPDATE restaurantes SET sempre_aberto=? WHERE slug=?")->execute([(int)$argv[1],$argv[2]]);' "$sempre_antes" "$slug"

echo "Bot do WhatsApp"
bot_url="$g/integracoes/whatsapp/bot"
admin="$base/painel/integracoes/bot"
esperar "bot nasce sem contratacao" "$(curl -s -b "$gj" "$g/integracoes" | grep -c 'Não contratado')" "1"
enviar "$gj" "$bot_url/ativo" "$bot_url" ativo=1 >/dev/null
esperar "loja nao ativa sem liberacao" "$(curl -s -b "$gj" "$bot_url" | grep -c 'painel-flash-erro')" "1"
esperar "gerente nao abre as chaves da IA" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' "$admin")" "403"
enviar "$aj" "$admin" "$admin" gemini_chave=chave-gemini-valida-ci-0001 groq_chave=chave-groq-recusada-ci-01 >/dev/null
curl -s -b "$aj" "$admin" -o "$tmp/bot.html"
contem "chave salva mostra so o final" "$tmp/bot.html" 'final 0001'
esperar "chave inteira nunca aparece" "$(grep -c 'chave-gemini-valida' "$tmp/bot.html")" "0"
enviar "$aj" "$admin/testar" "$admin" >/dev/null
curl -s -b "$aj" "$admin" -o "$tmp/bot.html"
contem "teste da IA mostra qual falhou" "$tmp/bot.html" 'Groq recusou a chave'
enviar "$aj" "$admin/liberar" "$admin" "id=$id_loja" liberado=1 >/dev/null
esperar "loja ativa o bot" "$(enviar "$gj" "$bot_url/ativo" "$bot_url" ativo=1 | cut -d' ' -f1)" "303"
contem_bot() { curl -s -b "$gj" "$bot_url" -o "$tmp/bot.html"; contem "$1" "$tmp/bot.html" "$2"; }
contem_bot "tela mostra ativo" 'Desativar o bot'
contem_bot "tempo padrao de ate 3 minutos" 'value="180" selected'
enviar "$gj" "$bot_url" "$bot_url" espera_max=0 >/dev/null
contem_bot "loja muda o tempo de resposta" 'value="0" selected'
contem "bot recebe tambem o que a loja envia" <(curl -s -H 'X-Api-Key: chave-waha-ci' "$fake/waha/api/sessions/$loja") 'message.any'
saudacoes="$(quantas 'Bem-vindo ao.* Cardápio')"
com_id() { printf '%s' "$(waha "$1" "$2")" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $d["payload"]["id"]="false_".$argv[1]."_BOT".$argv[2]; echo json_encode($d);' "$1" "$RANDOM"; }
rodar_bot() { sleep 4; for s in 0 1; do REDIS_HOST=127.0.0.1 REDIS_PORT=6379 BOT_IA_URL_GEMINI="$fake/ia/gemini" BOT_IA_URL_GROQ="$fake/ia/groq" WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-bot.php "$s" --once; done; }
t_evento="$(date +%s)"
esperar "mensagem para o bot" "$(postar "$(com_id 5585999990044@c.us 'Oi, boa noite')")" "200"
rodar_bot
esperar "bot cumprimenta com o link" "$(quantas 'atendimento virtual')" "1"
esperar "boas-vindas nao sai junto" "$(quantas 'Bem-vindo ao.* Cardápio')" "$saudacoes"
t_evento="$(date +%s)"
postar "$(com_id 5585999990044@c.us 'tem pizza?')" >/dev/null
rodar_bot
esperar "bot responde com a IA" "$(quantas 'Quer que eu monte o pedido')" "1"
esperar "loja desativa o bot" "$(enviar "$gj" "$bot_url/ativo" "$bot_url" ativo=0 | cut -d' ' -f1)" "303"
t_evento="$(date +%s)"
postar "$(com_id 5585999990044@c.us 'e agora?')" >/dev/null
rodar_bot
esperar "desativado nao responde" "$(quantas 'Quer que eu monte o pedido')" "1"
enviar "$aj" "$admin/liberar" "$admin" "id=$id_loja" liberado=0 >/dev/null

entrar_cliente() { # jar telefone nome -> csrf
  local csrf
  csrf="$(sessao "$1")"
  post "$1" "$csrf" /api/v1/cliente/codigo "{\"telefone\":\"$2\"}" >/dev/null
  post "$1" "$csrf" /api/v1/cliente/entrar "{\"codigo\":\"$(ultimo_codigo "$plat|55$2|")\"}" >/dev/null
  csrf="$(json "$tmp/r.json" csrf)"
  if [[ "$(json "$tmp/r.json" etapa)" == "nome" ]]; then post "$1" "$csrf" /api/v1/cliente/cadastro "{\"nome\":\"$3\"}" >/dev/null; csrf="$(json "$tmp/r.json" csrf)"; fi
  echo "$csrf"
}
tel=85977772001
cj="$tmp/cliente"
ccsrf="$(entrar_cliente "$cj" "$tel" "Joana Avisos")"
curl -s "$base/$slug" -o "$tmp/cardapio.html"
produto="$(php -r 'preg_match_all("/<button[^>]*data-produto=\"(\d+)\"[^>]*>/s", file_get_contents($argv[1]), $m, PREG_SET_ORDER); foreach ($m as $p) { if (!str_contains($p[0], "disabled")) { echo $p[1]; exit; } }' "$tmp/cardapio.html")"
endereco='{"cep":"01414000","logradouro":"Rua Haddock Lobo","numero":"100","bairro":"Cerqueira César","cidade":"São Paulo","estado":"SP"}'
pedir() { post "$cj" "$ccsrf" "/api/v1/restaurantes/$slug/pedidos" "{\"chave\":\"$(chave)\",\"tipo\":\"entrega\",\"forma_pagamento\":\"dinheiro\",\"troco_para\":\"100,00\",\"itens\":[{\"id\":$produto,\"quantidade\":1}],\"endereco\":$endereco}"; }
para="$loja|55$tel|"

echo "Avisos ao longo do pedido"
touch "$heartbeat"
esperar "cliente faz o pedido" "$(pedir)" "201"
pedido="$(json "$tmp/r.json" pedido.id)"; numero="$(json "$tmp/r.json" pedido.numero)"
esperar "pedido persistido sem disparo no PHP HTTP" "$(quantas "Recebemos seu pedido \*#$numero\*")" "0"
rm -f "$heartbeat"
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-fila.php "$slot" --once
esperar "worker envia aviso do pedido" "$(quantas "Recebemos seu pedido \*#$numero\*")" "1"
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 WAHA_URL="$fake/waha" WAHA_API_KEY=chave-waha-ci APP_URL=https://cardapim.test php bin/whatsapp-fila.php "$slot" --once
esperar "worker nao repete aviso do pedido" "$(quantas "Recebemos seu pedido \*#$numero\*")" "1"
mensagens
contem "aviso de pedido recebido sai do WhatsApp do restaurante" "$tmp/msgs.txt" "${para}*"
contem "recebido cumprimenta e confirma o numero" "$tmp/msgs.txt" "Olá, Joana! Recebemos seu pedido \*#$numero\*"
contem "recebido traz o link para acompanhar" "$tmp/msgs.txt" "/$slug/pedido/$pedido"
nao_contem "nao sai pelo WhatsApp da plataforma" "$tmp/msgs.txt" "$plat|55$tel|\*Restaurante"
esperar "caixa aceita" "$(enviar "$cx" "$c/delivery/$pedido/aceitar" "$c/historico" | cut -d' ' -f1)" "303"
sleep 1
esperar "aviso de em preparo" "$(quantas "\*#$numero\* já está sendo preparado")" "1"
esperar "caixa marca pronto" "$(enviar "$cx" "$c/delivery/$pedido/pronto" "$c/historico" | cut -d' ' -f1)" "303"
sleep 1
esperar "aviso de pronto" "$(quantas "\*#$numero\* está pronto e já vai sair")" "1"
curl -s -b "$cx" "$c/delivery/$pedido" -o "$tmp/d.html"
entregador="$(php -r 'if (preg_match("~name=\"entregador\" value=\"(\d+)\"~", file_get_contents($argv[1]), $m)) echo $m[1];' "$tmp/d.html")"
enviar "$cx" "$c/delivery/$pedido/despachar" "$c/historico" entregador="$entregador" >/dev/null
sleep 1
esperar "aviso de saiu para entrega com o entregador" "$(quantas "\*#$numero\* saiu para entrega com CI")" "1"
mensagens
contem "saiu para entrega diz quanto pagar e o troco" "$tmp/msgs.txt" 'Pagamento na entrega: R\$ [0-9,]* (dinheiro, troco para R\$ 100,00).'
contem "saiu para entrega traz o link do mapa" "$tmp/msgs.txt" "Veja a moto chegando no mapa: .*/$slug/pedido/$pedido"
enviar "$cx" "$c/abrir" "$c/historico" valor_abertura=50,00 >/dev/null
enviar "$mj" "$base/$slug/entregas/$pedido/entregue" "$base/$slug/entregas" >/dev/null
sleep 1
esperar "aviso de entregue" "$(quantas "Pedido \*#$numero\* entregue")" "1"
esperar "recebido foi enviado uma vez so" "$(quantas "Recebemos seu pedido \*#$numero\*")" "1"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "ultimos avisos lista o pedido" "$tmp/wpp.html" "Pedido #$numero"
contem "ultimos avisos mostra enviado" "$tmp/wpp.html" 'Enviado'

echo "Escolher avisos e cancelamento"
esperar "gerente desliga o aviso de em preparo" "$(enviar "$gj" "$g/integracoes/whatsapp/avisos" "$g/integracoes/whatsapp" avisos[]=recebido avisos[]=pronto avisos[]=saiu_entrega avisos[]=concluido avisos[]=cancelado | cut -d' ' -f1)" "303"
curl -s -b "$gj" "$g/integracoes/whatsapp" -o "$tmp/wpp.html"
contem "aviso salvo com sucesso" "$tmp/wpp.html" 'Avisos salvos'
nao_contem "em preparo desmarcado" "$tmp/wpp.html" 'value="em_preparo" checked'
esperar "segundo pedido" "$(pedir)" "201"
p2="$(json "$tmp/r.json" pedido.id)"; n2="$(json "$tmp/r.json" pedido.numero)"
enviar "$cx" "$c/delivery/$p2/aceitar" "$c/historico" >/dev/null
sleep 1
esperar "em preparo desligado nao envia" "$(quantas "\*#$n2\* já está sendo preparado")" "0"
enviar "$cx" "$c/delivery/$p2/cancelar" "$c/historico" motivo="Acabou o gás" >/dev/null
sleep 1
esperar "aviso de cancelado" "$(quantas "\*#$n2\* foi cancelado")" "1"
contem "cancelado traz o motivo sem prefixo interno" "$tmp/msgs.txt" 'Motivo: Acabou o gás'

echo "WhatsApp do restaurante desconectado"
enviar "$gj" "$g/integracoes/whatsapp/desconectar" "$g/integracoes/whatsapp" >/dev/null
esperar "terceiro pedido" "$(pedir)" "201"
n3="$(json "$tmp/r.json" pedido.numero)"
sleep 1
esperar "sem WhatsApp conectado nada e enviado" "$(quantas "Recebemos seu pedido \*#$n3\*")" "0"
esperar "pagina continua abrindo" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' "$g/integracoes/whatsapp")" "200"

echo "Avisos da plataforma para as lojas (pop-up do gerente)"
esperar "lista de avisos abre" "$(curl -s -o "$tmp/avisos.html" -b "$aj" -w '%{http_code}' "$base/painel/avisos")" "200"
esperar "gerente nao acessa os avisos da plataforma" "$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' "$base/painel/avisos")" "403"
# O formulario interpreta as datas em America/Fortaleza (bootstrap/app.php).
# Usar o mesmo fuso evita agendar o aviso para o futuro entre 00h e 03h UTC.
hoje="$(TZ=America/Fortaleza date '+%Y-%m-%d')"
amanha="$(TZ=America/Fortaleza date -d '+1 day' '+%Y-%m-%d')"
esperar "aviso sem titulo recusado" "$(enviar "$aj" "$base/painel/avisos" "$base/painel/avisos/novo" titulo= "inicio=${hoje}T00:00" "fim=${amanha}T23:59" vezes_por_dia=1 | cut -d' ' -f1)" "422"
r="$(enviar "$aj" "$base/painel/avisos" "$base/painel/avisos/novo" 'titulo=Reconecte o WhatsApp CI' 'texto=Toque no botão e leia o QR Code.' botao_destino=whatsapp 'botao_texto=Reconectar agora' "inicio=${hoje}T00:00" "fim=${amanha}T23:59" vezes_por_dia=1)"
esperar "aviso criado" "$(cut -d' ' -f1 <<<"$r")" "303"
curl -s -b "$aj" "$base/painel/avisos" -o "$tmp/avisos.html"
aviso="$(grep -o 'id="aviso-[0-9]*"' "$tmp/avisos.html" | head -1 | grep -o '[0-9]*')"
contem "aviso novo nasce pausado" "$tmp/avisos.html" 'Pausado'
# Imagem do aviso: o endereco sai SEM extensao no fim (o Nginx de producao responde 404 para .webp/.png).
php -r '$i = imagecreatetruecolor(400, 400); imagefill($i, 0, 0, imagecolorallocate($i, 255, 88, 37)); imagepng($i, $argv[1]);' "$tmp/aviso.png"
t="$(token "$aj" "$base/painel/avisos/$aviso")"
esperar "aviso com imagem salvo" "$(curl -s -o /dev/null -c "$aj" -b "$aj" -w '%{http_code}' --form-string "_csrf=$t" --form-string 'titulo=Reconecte o WhatsApp CI' \
  --form-string 'texto=Toque no botão e leia o QR Code.' --form-string botao_destino=whatsapp --form-string 'botao_texto=Reconectar agora' \
  --form-string "inicio=${hoje}T00:00" --form-string "fim=${amanha}T23:59" --form-string vezes_por_dia=1 -F "imagem=@$tmp/aviso.png;type=image/png" "$base/painel/avisos/$aviso")" "303"
curl -s -b "$aj" "$base/painel/avisos/$aviso" -o "$tmp/aviso-form.html"
img="$(grep -o 'data-previa-imagem src="/midia/popups/[a-f0-9]\{32\}-[a-z]*"' "$tmp/aviso-form.html" | grep -o '/midia/popups/[^"]*' || true)"
esperar "previa do aviso usa endereco sem extensao" "$([[ -n "$img" ]] && echo sim || echo nao)" "sim"
esperar "imagem do aviso abre" "$(curl -s -o /dev/null -w '%{http_code}' "$base$img")" "200"
curl -s -b "$gj" "$g/estoque" -o "$tmp/g1.html"
nao_contem "aviso pausado nao aparece" "$tmp/g1.html" 'Reconecte o WhatsApp CI'
esperar "ativar aviso" "$(enviar "$aj" "$base/painel/avisos/$aviso/ativo" "$base/painel/avisos" | cut -d' ' -f1)" "303"
curl -s -b "$gj" "$g/estoque" -o "$tmp/g2.html"
contem "gerente ve o aviso em qualquer tela" "$tmp/g2.html" 'Reconecte o WhatsApp CI'
contem "pop-up do gerente mostra a imagem pelo endereco sem extensao" "$tmp/g2.html" "src=\"$img\""
contem "botao leva para o WhatsApp da propria loja" "$tmp/g2.html" "href=\"/$slug/gerencia/integracoes/whatsapp\""
curl -s -b "$gj" "$g/financeiro" -o "$tmp/g3.html"
nao_contem "1 vez por dia: nao repete no mesmo dia" "$tmp/g3.html" 'Reconecte o WhatsApp CI'
curl -s -b "$cx" "$c" -o "$tmp/c1.html"
nao_contem "caixa nao ve o aviso" "$tmp/c1.html" 'Reconecte o WhatsApp CI'
esperar "clique no botao registrado" "$(enviar "$gj" "$g/avisos/$aviso/clique" "$g/estoque" | cut -d' ' -f1)" "200"
curl -s -b "$aj" "$base/painel/avisos" -o "$tmp/avisos.html"
contem "painel mostra que a loja viu e clicou" "$tmp/avisos.html" '1 clicou no botão'
esperar "excluir aviso" "$(enviar "$aj" "$base/painel/avisos/$aviso/excluir" "$base/painel/avisos" | cut -d' ' -f1)" "303"

echo "Limpeza"
enviar "$gj" "$g/integracoes/whatsapp/avisos" "$g/integracoes/whatsapp" avisos[]=recebido avisos[]=em_preparo avisos[]=pronto avisos[]=saiu_entrega avisos[]=concluido avisos[]=cancelado >/dev/null
if curl -s -b "$cx" "$c" | grep -q 'Caixa aberto'; then
  conta="$(curl -s -b "$cx" "$c" | php -r 'if (preg_match("~Dinheiro na gaveta</span>\s*<strong>R\\$ ([\d.,]+)</strong>~", stream_get_contents(STDIN), $m)) echo $m[1];')"
  enviar "$cx" "$c/fechar" "$c/historico" "dinheiro_contado=$conta" >/dev/null
fi
t="$(token "$aj" "$base/painel/integracoes/whatsapp")"
curl -s -o /dev/null -c "$aj" -b "$aj" --data-urlencode "_csrf=$t" "$base/painel/integracoes/whatsapp/desconectar"
ok "avisos religados, caixa fechado e WhatsApps de teste desligados"

if [[ "$falhas" -gt 0 ]]; then
  echo "$falhas falha(s) nos avisos."
  exit 1
fi
echo "OK: avisos do pedido pelo WhatsApp do restaurante e menu do gerente."
