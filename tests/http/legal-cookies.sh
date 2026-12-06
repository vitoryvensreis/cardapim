#!/usr/bin/env bash
# Teste HTTP das paginas legais (textos finais), do aviso de cookies (LGPD: Google Fonts so com aceite)
# e da 99Food "Em breve" na landing e em Gerencia > Integracoes.
# Uso: bash tests/http/legal-cookies.sh <base> <slug>
set -Eeuo pipefail
base="$1"
slug="$2"
senha='Senha#CI2026'
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
falhas=0

ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
contem() { if grep -q -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
nao_contem() { if grep -q -- "$3" "$2"; then falha "$1 (texto presente: $3)"; else ok "$1"; fi; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
login() {
  local t; rm -f "$1"; t="$(token "$1" "$base/login")"
  curl -s -o /dev/null -c "$1" -b "$1" --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"
}

echo "Paginas legais"
for caminho in /privacidade /termos-de-uso /cookies /exclusao-de-dados /tratamento-de-dados; do
  curl -s "$base$caminho" > "$tmp/l.html"
  contem "$caminho tem o resumo" "$tmp/l.html" 'Em poucas palavras'
  nao_contem "$caminho sem aviso de revisao" "$tmp/l.html" 'Documento em revisão'
  contem "$caminho mostra o canal do titular" "$tmp/l.html" 'mailto:privacidade@'
done
curl -s "$base/cookies" > "$tmp/c.html"
contem "cookies lista a sessao" "$tmp/c.html" 'cardapim_sessao'
contem "cookies lista o consentimento" "$tmp/c.html" 'cardapim_consentimento'
contem "cookies permite mudar a escolha" "$tmp/c.html" 'data-consentimento-abrir'
curl -s "$base/termos-de-uso" > "$tmp/t.html"
contem "termos explicam o cancelamento" "$tmp/t.html" 'sem multa'

echo "Aviso de cookies"
curl -s "$base/" > "$tmp/h.html"
contem "aviso aparece sem escolha" "$tmp/h.html" 'data-consentimento aria-labelledby="consentimento-titulo">'
nao_contem "sem escolha nao carrega Google Fonts" "$tmp/h.html" 'fonts.googleapis.com'
contem "script do aviso carregado" "$tmp/h.html" '/assets/js/consentimento.js'
contem "aviso explica modo avancado" "$tmp/h.html" 'sinais sem cookies'
nao_contem "tags desativadas nao carregam bootstrap" "$tmp/h.html" '/assets/js/rastreamento.js'
curl -s "$base/assets/css/core.css" > "$tmp/core.css"
contem "DM Sans na fonte global de titulos" "$tmp/core.css" '--f-head: "DM Sans"'
contem "DM Sans na fonte global de textos" "$tmp/core.css" '--f-body: "DM Sans"'
contem "Novecento nos titulos e numeros de destaque" "$tmp/core.css" '--f-display: "Novecento"'
contem "fontes locais, sem depender do aceite" "$tmp/core.css" 'url("../fonts/DMSans-Regular.ttf")'
contem "sem fonte sintetica" "$tmp/core.css" 'font-synthesis: none'
nao_contem "fontes antigas nao constam da tipografia global" "$tmp/core.css" 'Plus Jakarta Sans'
contem "rodape reabre as preferencias" "$tmp/h.html" 'Preferências de cookies'
# A opcao deve ficar logo abaixo de Cookies no bloco Legal (nao na faixa de copyright).
if php -r '
    $html = file_get_contents($argv[1]);
    $footer = strstr($html, "<footer class=\"site-footer\"");
    if ($footer === false) exit(1);
    $legal = strstr($footer, "aria-label=\"Legal\"");
    if ($legal === false) exit(1);
    $fim = strpos($legal, "</nav>");
    $legal = substr($legal, 0, $fim === false ? 0 : $fim);
    $posCookies = strpos($legal, ">Cookies</span>");
    $posPreferencias = strpos($legal, "data-consentimento-abrir");
    $posProximo = strpos($legal, ">Exclusão de Dados</span>");
    $rodapeInferior = strstr($footer, "class=\"footer-bottom\"");
    exit(
        $posCookies !== false && $posPreferencias !== false &&
        $posProximo !== false && $posCookies < $posPreferencias &&
        $posPreferencias < $posProximo &&
        substr_count($legal, "data-consentimento-abrir") === 1 &&
        $rodapeInferior !== false && !str_contains($rodapeInferior, "data-consentimento-abrir")
        ? 0 : 1
    );
' "$tmp/h.html"; then
  ok "preferencias ficam sob Cookies na coluna Legal e fora do copyright"
else
  falha "preferencias de cookies fora da coluna Legal ou duplicadas"
fi
curl -s -b 'cardapim_consentimento=todos.v2.20261112' "$base/" > "$tmp/h2.html"
contem "aceitou: carrega Google Fonts" "$tmp/h2.html" 'fonts.googleapis.com'
contem "aceitou: Google Sans Flex variável com os pesos disponíveis" "$tmp/h2.html" 'family=Google+Sans+Flex:wght@100..900'
nao_contem "fontes antigas nao sao carregadas" "$tmp/h2.html" 'family=DM+Sans'
contem "fonte principal definida para todos os layouts" "$tmp/h.html" '/assets/css/core.css'
contem "aceitou: aviso escondido" "$tmp/h2.html" 'aria-labelledby="consentimento-titulo" hidden'
curl -s -b 'cardapim_consentimento=necessarios.v2.20261112' "$base/" > "$tmp/h3.html"
nao_contem "so necessarios: sem Google Fonts" "$tmp/h3.html" 'fonts.googleapis.com'
contem "so necessarios: aviso escondido" "$tmp/h3.html" 'aria-labelledby="consentimento-titulo" hidden'
curl -s -b 'cardapim_consentimento=todos.20261112' "$base/" > "$tmp/h-antigo.html"
nao_contem "consentimento anterior nao libera opcionais" "$tmp/h-antigo.html" 'fonts.googleapis.com'
contem "consentimento anterior pede novo aceite" "$tmp/h-antigo.html" 'data-consentimento aria-labelledby="consentimento-titulo">'
curl -s -b 'cardapim_consentimento=<script>' "$base/" > "$tmp/h4.html"
nao_contem "cookie invalido nao libera fontes" "$tmp/h4.html" 'fonts.googleapis.com'
curl -s "$base/$slug" > "$tmp/cd.html"
contem "cardapio tambem tem o aviso" "$tmp/cd.html" 'data-consentimento '

echo "99Food em breve"
contem "landing mostra 99Food" "$tmp/h.html" '99Food'
gj="$tmp/g"; login "$gj" ci_gerente
curl -s -b "$gj" "$base/$slug/gerencia/integracoes" > "$tmp/i.html"
contem "integracoes mostra o cartao 99Food" "$tmp/i.html" 'is-99food'
contem "cartao 99Food sem link, botao desativado" "$tmp/i.html" 'Disponível em breve'
contem "painel tambem tem o aviso de cookies" "$tmp/i.html" 'data-consentimento '
code="$(curl -s -o /dev/null -b "$gj" -w '%{http_code}' "$base/cookies")"
if [[ "$code" == "200" ]]; then ok "equipe logada abre a politica de cookies"; else falha "equipe logada em /cookies (obtido: $code)"; fi

echo
if [[ "$falhas" -gt 0 ]]; then echo "FALHOU: $falhas verificacao(oes) de legal/cookies/99Food."; exit 1; fi
echo "OK: paginas legais, aviso de cookies e 99Food em breve."
