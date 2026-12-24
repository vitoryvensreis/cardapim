#!/usr/bin/env bash
# Teste HTTP de Google e redes sociais: titulo, descricao, imagem do link (Open Graph e Twitter Card), endereco oficial,
# dados estruturados, robots.txt, sitemap.xml, imagens automaticas dos links e a tela do adm_master que edita tudo.
# Uso: bash tests/http/seo.sh <base>
set -Eeuo pipefail
base="$1"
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
  curl -s -o /dev/null -c "$1" -b "$1" -w '%{redirect_url}' --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$3" "$base/login"
}
enviar() { # jar url campos... -> "codigo location"
  local jar="$1" url="$2" t args=(); shift 2
  t="$(token "$jar" "$p/configuracoes")"
  for campo in "$@"; do args+=(--data-urlencode "$campo"); done
  curl -s -o "$tmp/resp.html" -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"
}
pagina() { curl -s -o "$tmp/pagina.html" -b "$1" -c "$1" -w '%{http_code}' "$2"; }
meta() { php -r '$h = file_get_contents($argv[1]); if (preg_match("~<meta (?:property|name)=\"" . preg_quote($argv[2], "~") . "\" content=\"([^\"]*)\"~", $h, $m)) echo html_entity_decode($m[1], ENT_QUOTES);' "$1" "$2"; }
# Endereco completo (APP_URL) -> caminho local, para baixar a imagem do servidor de teste.
local_de() { php -r '$u = parse_url($argv[1]); echo ($u["path"] ?? "/") . (isset($u["query"]) ? "?" . $u["query"] : "");' "$1"; }
tamanho_jpg() { php -r '$i = @getimagesize($argv[1]); echo $i ? $i[0] . "x" . $i[1] . " " . $i["mime"] : "invalida";' "$1"; }

aj="$tmp/adm"; gj="$tmp/gerente"
login "$aj" ci_master "$senha" >/dev/null
slug="$(login "$gj" ci_gerente "$senha" | sed -E 's~^https?://[^/]+~~; s~^/([^/]+)/.*~\1~')"
[[ -n "$slug" ]] && ok "restaurante do gerente: $slug" || falha "nao achou o restaurante do gerente"
# Comeca dos textos padrao.
enviar "$aj" "$p/configuracoes/seo" seo_titulo= seo_descricao= seo_palavras_chave= frase_compartilhamento= google_verificacao= >/dev/null
enviar "$aj" "$p/configuracoes/compartilhamento/padrao" >/dev/null

echo "Pagina inicial"
curl -s "$base/" > "$tmp/home.html"
# A antiga secao "Para quem e" foi removida de forma completa.
nao_contem "home sem secao de publicos" "$tmp/home.html" 'id="para-quem"'
nao_contem "home sem cards da secao removida" "$tmp/home.html" 'class="audience-card"'
nao_contem "home sem menu para secao removida" "$tmp/home.html" 'href="/#para-quem"'
contem "home preserva planos" "$tmp/home.html" 'id="planos"'
contem "home preserva como funciona" "$tmp/home.html" 'id="como-funciona"'
contem "headline nova e curta" "$tmp/home.html" 'Seu restaurante cresce.'
contem "headline apresenta a marca" "$tmp/home.html" 'Deliveryzim acompanha.'
nao_contem "texto anterior removido" "$tmp/home.html" 'A bagunça não precisa acompanhar.'
# Landing nova: layout proprio (layouts/home.php), identidade isolada em css/home.css e animacoes em js/home-*.js.
contem "layout proprio da home" "$tmp/home.html" 'class="page-marketing page-home"'
contem "CSS da home carregado" "$tmp/home.html" '/assets/css/home.css'
contem "animacao da impressora carregada" "$tmp/home.html" '/assets/js/home-impressora.js'
contem "animacao das mesas carregada" "$tmp/home.html" '/assets/js/home-tempo-real.js'
contem "animacao do link de pedido carregada" "$tmp/home.html" '/assets/js/home-link-demo.js'
nao_contem "demo antiga fora da home" "$tmp/home.html" 'data-hero-demo'
nao_contem "CSS da demo antiga fora da home" "$tmp/home.html" '/assets/css/site-demo.css'
nao_contem "home sem FAQ" "$tmp/home.html" 'id="faq"'
contem "impressora de pedidos na hero" "$tmp/home.html" 'data-impressora'
contem "botoes de canal na impressora" "$tmp/home.html" 'data-canal="ifood"'
contem "faixa de canais" "$tmp/home.html" 'class="section canais"'
contem "WhatsApp pela API oficial" "$tmp/home.html" 'API oficial da Meta'
contem "recursos aponta o tempo real" "$tmp/home.html" 'class="section tempo-real" id="recursos"'
contem "mesas clicaveis" "$tmp/home.html" 'class="tr-mesa" data-mesa="8"'
contem "como funciona aponta o link de pedido" "$tmp/home.html" 'class="section link-pedido" id="como-funciona"'
contem "demonstracao do link de pedido" "$tmp/home.html" 'data-link-demo'
contem "demo preserva dados ilustrativos" "$tmp/home.html" 'Restaurante Modelo'
contem "planos apontam a secao de assinatura" "$tmp/home.html" 'class="section oferta" id="planos"'
contem "funcoes iguais em todos os planos" "$tmp/home.html" 'Tudo isso em todos os planos'
contem "modulo fiscal listado" "$tmp/home.html" 'Módulo fiscal (NFC-e)'
contem "agente de IA disponivel" "$tmp/home.html" 'Agente de IA no WhatsApp <em>Novo</em>'
contem "desconto de energia na lista" "$tmp/home.html" 'Até 20% de desconto na conta de energia'
contem "plano leva ao cadastro" "$tmp/home.html" '/cadastro?plano_id='
contem "chamada final" "$tmp/home.html" 'a partir de hoje.'
contem "icones do sprite oficial" "$tmp/home.html" '/assets/icons/lucide.svg'
nao_contem "sem caminhos do pacote estatico" "$tmp/home.html" '../_comum'
# Ordem das secoes.
if php -r '
  $html = file_get_contents($argv[1]);
  $ordem = ["<section class=\"hero\"", "<section class=\"section canais\"", "id=\"recursos\"", "id=\"como-funciona\"", "id=\"planos\"", "class=\"section planos-final\""];
  $anterior = -1;
  foreach ($ordem as $token) {
    $atual = strpos($html, $token);
    if ($atual === false || $atual <= $anterior) exit(1);
    $anterior = $atual;
  }
' "$tmp/home.html"; then ok "ordem: hero, canais, tempo real, link de pedido, planos, chamada final"; else falha "ordem das secoes da home alterada"; fi
curl -s "$base/assets/css/home.css" > "$tmp/home.css"
curl -s "$base/assets/js/home-tempo-real.js" > "$tmp/home-tempo-real.js"
curl -s "$base/assets/js/home-link-demo.js" > "$tmp/home-link-demo.js"
contem "identidade isolada na home" "$tmp/home.css" '.page-home {'
# As fontes da home valem para o sistema todo: @font-face em core.css, que a home carrega antes de home.css.
curl -s "$base/assets/css/core.css" > "$tmp/core.css"
contem "fonte local DM Sans" "$tmp/core.css" '../fonts/DMSans-Regular.ttf'
contem "fonte local Novecento" "$tmp/core.css" '../fonts/Novecentosans-UltraBold.otf'
contem "home carrega core.css" "$tmp/home.html" '/assets/css/core.css'
esperar "fonte DM Sans publicada" "$(curl -s -o /dev/null -w '%{http_code}' "$base/assets/fonts/DMSans-Regular.ttf")" "200"
esperar "fonte Novecento publicada" "$(curl -s -o /dev/null -w '%{http_code}' "$base/assets/fonts/Novecentosans-UltraBold.otf")" "200"
contem "home respeita reducao de movimento (CSS)" "$tmp/home.css" 'prefers-reduced-motion'
contem "mesas respeitam reducao de movimento" "$tmp/home-tempo-real.js" 'prefers-reduced-motion'
contem "link de pedido respeita reducao de movimento" "$tmp/home-link-demo.js" 'prefers-reduced-motion'
nao_contem "animacao sem API real" "$tmp/home-link-demo.js" 'fetch('
contem "titulo padrao da pagina inicial" "$tmp/home.html" '<title>[^<]*Sistema para restaurantes, bares e delivery</title>'
contem "descricao padrao" "$tmp/home.html" 'name="description" content="Organize pedidos, mesas, comandas'
contem "og:locale pt_BR" "$tmp/home.html" 'property="og:locale" content="pt_BR"'
contem "cartao grande no X/Twitter" "$tmp/home.html" 'name="twitter:card" content="summary_large_image"'
contem "endereco oficial (canonical)" "$tmp/home.html" '<link rel="canonical" href="http'
contem "og:url" "$tmp/home.html" 'property="og:url" content="http'
contem "tamanho da imagem informado" "$tmp/home.html" 'property="og:image:width" content="1200"'
contem "dados estruturados da organizacao" "$tmp/home.html" '"@type":"Organization"'
contem "dados estruturados do site" "$tmp/home.html" '"@type":"WebSite"'
contem "icone PNG para buscadores" "$tmp/home.html" 'rel="icon" type="image/png" sizes="192x192"'
contem "icone do iPhone em toda pagina publica" "$tmp/home.html" 'rel="apple-touch-icon"'
img="$(meta "$tmp/home.html" og:image)"
[[ "$img" == http*://*/midia/cartao\?v=* ]] && ok "imagem automatica com endereco completo" || falha "og:image inesperada: $img"
esperar "imagem automatica abre" "$(curl -s -o "$tmp/cartao.jpg" -D "$tmp/h.txt" -w '%{http_code}' "$base$(local_de "$img")")" "200"
esperar "imagem automatica em JPG 1200x630" "$(tamanho_jpg "$tmp/cartao.jpg")" "1200x630 image/jpeg"
contem "imagem com cache publico" "$tmp/h.txt" 'public, max-age'
[[ "$(stat -c %s "$tmp/cartao.jpg")" -lt 300000 ]] && ok "imagem leve (WhatsApp)" || falha "imagem pesada demais"

echo "Cardapio do restaurante"
curl -s "$base/$slug?mesa=1" > "$tmp/cardapio.html"
contem "titulo com o nome do restaurante" "$tmp/cardapio.html" '<title>[^<]*Cardápio online'
contem "og:type de restaurante" "$tmp/cardapio.html" 'property="og:type" content="restaurant.restaurant"'
contem "canonical sem parametros" "$tmp/cardapio.html" "<link rel=\"canonical\" href=\"http[^\"]*/$slug\">"
contem "dados estruturados do restaurante" "$tmp/cardapio.html" '"@type":"Restaurant"'
contem "cardapio nos dados estruturados" "$tmp/cardapio.html" '"hasMenu":"http'
imgr="$(meta "$tmp/cardapio.html" og:image)"
[[ "$imgr" == *"/midia/cartao/$slug?v="* ]] && ok "imagem propria do restaurante" || falha "og:image do restaurante: $imgr"
esperar "imagem do restaurante abre" "$(curl -s -o "$tmp/rest.jpg" -w '%{http_code}' "$base$(local_de "$imgr")")" "200"
esperar "imagem do restaurante em JPG 1200x630" "$(tamanho_jpg "$tmp/rest.jpg")" "1200x630 image/jpeg"
esperar "restaurante inexistente: 404" "$(curl -s -o /dev/null -w '%{http_code}' "$base/midia/cartao/nao-existe-$RANDOM")" "404"
esperar "endereco invalido: 404" "$(curl -s -o /dev/null -w '%{http_code}' "$base/midia/cartao/..%2Fetc")" "404"

echo "Paginas fora do Google"
curl -s "$base/login" > "$tmp/login.html"
contem "login fora do Google" "$tmp/login.html" 'content="noindex, nofollow"'
nao_contem "login sem canonical" "$tmp/login.html" 'rel="canonical"'
nao_contem "keywords somente na pagina inicial" "$tmp/login.html" 'name="keywords"'
contem "login ainda tem imagem do link" "$tmp/login.html" 'property="og:image" content="http'

echo "robots.txt e sitemap.xml"
esperar "robots.txt abre" "$(curl -s -o "$tmp/robots.txt" -D "$tmp/h.txt" -w '%{http_code}' "$base/robots.txt")" "200"
contem "robots em texto" "$tmp/h.txt" 'text/plain'
contem "painel fora dos buscadores" "$tmp/robots.txt" 'Disallow: /painel'
contem "gerencia fora dos buscadores" "$tmp/robots.txt" 'Disallow: /\*/gerencia'
contem "robots aponta o sitemap" "$tmp/robots.txt" 'Sitemap: http.*/sitemap.xml'
esperar "sitemap abre" "$(curl -s -o "$tmp/sitemap.xml" -D "$tmp/h.txt" -w '%{http_code}' "$base/sitemap.xml")" "200"
contem "sitemap em XML" "$tmp/h.txt" 'application/xml'
esperar "sitemap e XML valido" "$(php -r 'echo @simplexml_load_file($argv[1]) ? "valido" : "invalido";' "$tmp/sitemap.xml")" "valido"
contem "sitemap tem o catalogo" "$tmp/sitemap.xml" '/catalogo</loc>'
contem "sitemap tem o restaurante" "$tmp/sitemap.xml" "/$slug</loc>"
nao_contem "sitemap sem o painel" "$tmp/sitemap.xml" '/painel'

echo "Painel: Google e redes sociais"
esperar "configuracoes abrem" "$(pagina "$aj" "$p/configuracoes")" "200"
contem "secao Google e redes sociais" "$tmp/pagina.html" 'Google e redes sociais'
contem "previa do link no WhatsApp" "$tmp/pagina.html" 'Assim o link aparece no WhatsApp'
contem "previa de pesquisa Google" "$tmp/pagina.html" 'Prévia da pesquisa no Google'
contem "editor de keywords" "$tmp/pagina.html" 'name="seo_palavras_chave"'
contem "previa usa a imagem automatica" "$tmp/pagina.html" 'src="/midia/cartao?v='
esperar "codigo do Google invalido recusado (422)" "$(enviar "$aj" "$p/configuracoes/seo" "google_verificacao=abc def" | cut -d' ' -f1)" "422"
contem "mensagem do codigo invalido" "$tmp/resp.html" 'Cole o código que o Google mostra'
esperar "titulo longo demais recusado (422)" "$(enviar "$aj" "$p/configuracoes/seo" "seo_titulo=$(printf 'x%.0s' {1..80})" | cut -d' ' -f1)" "422"
esperar "keywords acima do limite recusadas (422)" "$(enviar "$aj" "$p/configuracoes/seo" "seo_palavras_chave=$(printf 'x%.0s' {1..501})" | cut -d' ' -f1)" "422"
esperar "salvar textos" "$(enviar "$aj" "$p/configuracoes/seo" 'seo_titulo=Titulo CI <script>alert(1)</script>' 'seo_descricao=Descricao CI para o Google e as redes sociais.' 'seo_palavras_chave=cardápio digital, gestão para restaurantes, cardápio digital, pdv para delivery' 'frase_compartilhamento=Frase CI do cartao' 'google_verificacao=<meta name="google-site-verification" content="CodigoCI_123-abc" />' | cut -d'#' -f1)" "303 $p/configuracoes"
curl -s "$base/" > "$tmp/home2.html"
contem "titulo novo na pagina inicial" "$tmp/home2.html" '<title>Titulo CI &lt;script&gt;'
nao_contem "titulo escapado (sem script)" "$tmp/home2.html" '<script>alert(1)'
contem "descricao nova" "$tmp/home2.html" 'content="Descricao CI para o Google e as redes sociais."'
contem "keywords salvas como metadados na home, sem repeticoes" "$tmp/home2.html" 'name="keywords" content="cardápio digital, gestão para restaurantes, pdv para delivery"'
contem "verificacao do Google so com o codigo" "$tmp/home2.html" 'name="google-site-verification" content="CodigoCI_123-abc"'
img2="$(meta "$tmp/home2.html" og:image)"
[[ "$img2" != "$img" ]] && ok "imagem automatica muda com a frase (endereco novo)" || falha "endereco da imagem nao mudou"
esperar "gerente nao salva (403)" "$(enviar "$gj" "$p/configuracoes/seo" seo_titulo=Invasor | cut -d' ' -f1)" "403"

echo "Imagem do link enviada pelo adm"
php -r '$i = imagecreatetruecolor(1600, 900); imagefill($i, 0, 0, imagecolorallocate($i, 255, 88, 37)); imagepng($i, $argv[1]);' "$tmp/arte.png"
php -r '$i = imagecreatetruecolor(300, 200); imagepng($i, $argv[1]);' "$tmp/pequena.png"
printf 'nao sou imagem' > "$tmp/falsa.png"
envio() { local t; t="$(token "$aj" "$p/configuracoes")"; curl -s -o /dev/null -b "$aj" -c "$aj" -w '%{http_code}' -F "_csrf=$t" -F "arquivo=@$1;type=image/png" "$p/configuracoes/compartilhamento"; }
flash() { curl -s -b "$aj" -c "$aj" "$p/configuracoes" | grep -o 'painel-flash-[a-z]*' | head -1; }
esperar "imagem pequena recusada" "$(envio "$tmp/pequena.png")" "303"
esperar "aviso de imagem pequena" "$(flash)" "painel-flash-erro"
esperar "arquivo falso recusado" "$(envio "$tmp/falsa.png")" "303"
esperar "aviso de arquivo falso" "$(flash)" "painel-flash-erro"
esperar "enviar arte 1600x900" "$(envio "$tmp/arte.png")" "303"
esperar "arte enviada com sucesso" "$(flash)" "painel-flash-sucesso"
curl -s "$base/" > "$tmp/home3.html"
img3="$(meta "$tmp/home3.html" og:image)"
[[ "$img3" =~ /midia/marca/[a-f0-9]{32}-jpg$ ]] && ok "link usa a arte enviada (sem extensao no endereco)" || falha "og:image da arte: $img3"
curl -s -o "$tmp/arte.jpg" "$base$(local_de "$img3")"
esperar "arte recortada para 1200x630 em JPG" "$(tamanho_jpg "$tmp/arte.jpg")" "1200x630 image/jpeg"
esperar "endereco automatico leva a arte" "$(curl -s -o /dev/null -w '%{http_code}' "$base/midia/cartao")" "302"
imgr2="$(curl -s "$base/$slug" > "$tmp/cardapio2.html"; meta "$tmp/cardapio2.html" og:image)"
[[ "$imgr2" == *"/midia/cartao/$slug?v="* ]] && ok "restaurante continua com a imagem propria" || falha "og:image do restaurante mudou: $imgr2"
pagina "$aj" "$p/configuracoes" >/dev/null
contem "painel mostra que a imagem foi enviada" "$tmp/pagina.html" 'Imagem enviada por você'
esperar "voltar a imagem automatica" "$(enviar "$aj" "$p/configuracoes/compartilhamento/padrao" | cut -d'#' -f1)" "303 $p/configuracoes"
curl -s "$base/" > "$tmp/home4.html"
[[ "$(meta "$tmp/home4.html" og:image)" == *"/midia/cartao?v="* ]] && ok "imagem automatica de volta" || falha "nao voltou para a automatica"

# Deixa como estava (textos padrao).
enviar "$aj" "$p/configuracoes/seo" seo_titulo= seo_descricao= seo_palavras_chave= frase_compartilhamento= google_verificacao= >/dev/null
curl -s "$base/" > "$tmp/home5.html"
nao_contem "verificacao do Google some quando apagada" "$tmp/home5.html" 'google-site-verification'
nao_contem "meta keywords removida quando campo vazio" "$tmp/home5.html" 'name="keywords"'

echo
if (( falhas > 0 )); then
  echo "$falhas verificacao(oes) falharam."
  exit 1
fi
echo "Google e redes sociais: tudo certo."
