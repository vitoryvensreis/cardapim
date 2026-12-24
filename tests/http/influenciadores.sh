#!/usr/bin/env bash
# Teste HTTP: programa de influenciadores (site dos parceiros, gerente e adm): fluxo, permissoes, CSRF e isolamento.
# As contas de dinheiro ficam em tests/integration/influenciadores.php.
# Uso: bash tests/http/influenciadores.sh <base> <slug>
set -Eeuo pipefail
base="$1"; slug="$2"; p="$base/parceiros"; g="$base/$slug/gerencia"; a="$base/painel/influenciadores"; senha='Senha#CI2026'
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT; falhas=0
r="$(printf '%05d' $((RANDOM % 100000)))"
ok() { printf '  ok  %s\n' "$1"; }
falha() { printf '  FALHOU %s\n' "$1"; falhas=$((falhas + 1)); }
esperar() { if [[ "$2" == "$3" ]]; then ok "$1"; else falha "$1 (obtido: $2, esperado: $3)"; fi; }
contem() { if grep -q -- "$3" "$2"; then ok "$1"; else falha "$1 (texto ausente: $3)"; fi; }
sem() { if grep -q -- "$3" "$2"; then falha "$1 (apareceu: $3)"; else ok "$1"; fi; }
token() { curl -s -c "$1" -b "$1" "$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
ver() { curl -s -b "$1" -c "$1" -o "$tmp/p.html" -w '%{http_code}' "$2"; }
enviar() { local jar="$1" pag="$2" url="$3" t args=(); shift 3; t="$(token "$jar" "$pag")"; for c in "$@"; do args+=(--data-urlencode "$c"); done
  curl -s -o "$tmp/p.html" -c "$jar" -b "$jar" -w '%{http_code}' --data-urlencode "_csrf=$t" "${args[@]}" "$url"; }
equipe() { local t; t="$(token "$1" "$base/login")"; curl -s -o /dev/null -c "$1" -b "$1" --data-urlencode "_csrf=$t" --data-urlencode "identificacao=$2" --data-urlencode "senha=$senha" "$base/login"; }
sql() { php -r 'require "bootstrap/app.php"; $q = \Cardapim\Core\Database::connect()->query($argv[1]); echo $q->columnCount() > 0 ? $q->fetchColumn() : "";' "$1"; }
[[ "$(sql 'SELECT DATABASE()')" == cardapim_ci ]] || { echo "Somente no banco de CI"; exit 1; }
cpf() { php -r '$n = str_pad((string) random_int(1, 999999999), 9, "0", STR_PAD_LEFT); for ($t = 9; $t < 11; $t++) { $s = 0; for ($i = 0; $i < $t; $i++) $s += $n[$i] * ($t + 1 - $i); $n .= ($s * 10) % 11 % 10; } echo $n;'; }

echo "Site dos parceiros"
v="$tmp/vazio"
esperar "apresentacao abre" "$(ver "$v" "$p")" 200
esperar "termos abrem" "$(ver "$v" "$p/termos")" 200
for u in inicio restaurantes financeiro conta; do esperar "/$u exige entrar" "$(ver "$v" "$p/$u")" 303; done
x="$tmp/ana"
dados=(nome="Ana Teste <b>x</b>" usuario="ana$r" email="ana$r@exemplo.com" senha=segredo-forte-1 senha_confirmacao=segredo-forte-1 cpf="$(cpf)" nascimento=1995-03-10 whatsapp="859$r"111 rede=@ana cep=60000000 logradouro="Rua A" numero=1 bairro=Centro cidade=Fortaleza estado=CE)
esperar "sem aceitar os termos recusa (422)" "$(enviar "$x" "$p/cadastro" "$p/cadastro" "${dados[@]}")" 422
sem "senha nao volta para a tela" "$tmp/p.html" 'segredo-forte-1'
esperar "cadastro sem CSRF recusado (419)" "$(curl -s -o /dev/null -w '%{http_code}' -b "$x" --data "nome=x" "$p/cadastro")" 419
esperar "cadastro completo" "$(enviar "$x" "$p/cadastro" "$p/cadastro" "${dados[@]}" termos=1)" 303
esperar "ja entra no painel" "$(ver "$x" "$p/inicio")" 200
contem "pede para confirmar o e-mail" "$tmp/p.html" 'Confirme seu e-mail'
sem "nome com HTML nao vira HTML" "$tmp/p.html" '<b>x</b>'
esperar "conta de parceiro nao abre o painel do adm" "$(ver "$x" "$base/painel")" 302
esperar "conta de parceiro nao abre a gerencia" "$(ver "$x" "$g")" 302
y="$tmp/errado"
esperar "senha errada (401)" "$(enviar "$y" "$p/entrar" "$p/entrar" identificacao="ana$r" senha=errada)" 401
contem "mensagem nao diz o que errou" "$tmp/p.html" 'Usuário, e-mail ou senha incorretos.'
enviar "$y" "$p/recuperar-senha" "$p/recuperar-senha" identificacao=naoexiste >/dev/null; ver "$y" "$p/recuperar-senha" >/dev/null
contem "recuperar senha responde igual sem cadastro" "$tmp/p.html" 'Se existe uma conta'
esperar "link de senha falso recusado" "$(ver "$y" "$p/nova-senha/1.$(($(date +%s) + 600)).$(printf 'a%.0s' {1..64})")" 303

echo "Adm"
m="$tmp/adm"; equipe "$m" ci_master; gj="$tmp/gerente"; equipe "$gj" ci_gerente; oj="$tmp/outro"; equipe "$oj" ci_outro_gerente
for aba in resumo cadastros restaurantes parcerias vendas faturas repasses regras; do esperar "aba $aba" "$(ver "$m" "$a?aba=$aba")" 200; done
esperar "gerente nao abre o painel do adm" "$(ver "$gj" "$a")" 403
id="$(sql "SELECT id FROM influenciadores WHERE usuario = 'ana$r'")"
rid="$(sql "SELECT id FROM restaurantes WHERE slug = '$slug'")"
sql "UPDATE influenciadores SET email_confirmado_em = NOW() WHERE id = $id" >/dev/null
esperar "ficha do influenciador" "$(ver "$m" "$a/pessoas/$id")" 200
enviar "$m" "$a/pessoas/$id" "$a/pessoas/$id/aprovar" >/dev/null
esperar "aprovado" "$(sql "SELECT status FROM influenciadores WHERE id = $id")" aprovado
enviar "$m" "$a/pessoas/$id" "$a/pessoas/$id/corrigir" nome="Ana Outra Pessoa" email="ana$r@exemplo.com" senha_adm=errada >/dev/null
esperar "corrigir cadastro exige a senha do adm" "$(sql "SELECT nome LIKE 'Ana Teste%' FROM influenciadores WHERE id = $id")" 1
esperar "gerente nao aprova influenciador" "$(enviar "$gj" "$g/cupons" "$a/pessoas/$id/bloquear" motivo=x)" 403

echo "Gerente"
enviar "$m" "$a?aba=restaurantes" "$a/restaurantes/$rid/liberacao" liberacao=bloqueado >/dev/null
ver "$gj" "$g/cupons" >/dev/null; sem "bloqueado: sem destaque no menu" "$tmp/p.html" 'influ-destaque'
enviar "$m" "$a?aba=restaurantes" "$a/restaurantes/$rid/liberacao" liberacao=liberado >/dev/null
sql "UPDATE influenciador_programas SET ativo = 0 WHERE id_restaurante = $rid" >/dev/null
ver "$gj" "$g/cupons" >/dev/null; contem "liberado: destaque Venda muito mais" "$tmp/p.html" 'Venda muito mais'
esperar "tela abre" "$(ver "$gj" "$g/influenciadores")" 200
contem "mostra a simulacao" "$tmp/p.html" 'Quanto vai custar'
esperar "gerente de outro restaurante nao abre (403)" "$(ver "$oj" "$g/influenciadores")" 403
of=(desconto_tipo=percentual desconto_valor=10 comissao_tipo=percentual comissao_valor=5 vale_online=1 vale_loja=1 forma_cobranca=pix sim_vendas=50 sim_ticket=60,00)
esperar "ligar sem aceitar os termos (422)" "$(enviar "$gj" "$g/influenciadores" "$g/influenciadores" "${of[@]}")" 422
esperar "liga o programa" "$(enviar "$gj" "$g/influenciadores" "$g/influenciadores" "${of[@]}" termos=1)" 303
esperar "influenciador ve o restaurante" "$(ver "$x" "$p/restaurantes")" 200
contem "com a comissao" "$tmp/p.html" 'de comissão por venda'
enviar "$x" "$p/restaurantes" "$p/parcerias" restaurante="$rid" codigo="ANA$r" >/dev/null
pid="$(sql "SELECT id FROM influenciador_parcerias WHERE id_influenciador = $id")"
[[ -n "$pid" ]] && ok "pedido de parceria ($pid)" || falha "pedido de parceria"
ver "$gj" "$g/influenciadores" >/dev/null; contem "gerente ve o pedido" "$tmp/p.html" 'Querem divulgar você'
sem "nome do influenciador e tratado" "$tmp/p.html" '<b>x</b>'
esperar "aprova a parceria" "$(enviar "$gj" "$g/influenciadores/$pid" "$g/influenciadores/$pid" codigo="ANA$r" "${of[@]}")" 303
esperar "parceria ativa" "$(sql "SELECT status FROM influenciador_parcerias WHERE id = $pid")" ativa
ver "$x" "$p/inicio" >/dev/null; contem "influenciador ve o link com o cupom" "$tmp/p.html" "?cupom=ANA$r"
ver "$gj" "$g/cupons" >/dev/null; contem "cupom marcado na lista do gerente" "$tmp/p.html" '<span>Influenciador</span>'
enviar "$m" "$a/parcerias/$pid" "$a/parcerias/$pid/ajuste" sinal=mais valor=10,00 motivo="teste de ajuste" senha_adm=errada >/dev/null
esperar "ajuste exige a senha do adm" "$(sql "SELECT COUNT(*) FROM influenciador_lancamentos WHERE id_parceria = $pid")" 0
enviar "$m" "$a/parcerias/$pid" "$a/parcerias/$pid/ajuste" sinal=mais valor=10,00 motivo="teste de ajuste" senha_adm="$senha" >/dev/null
esperar "ajuste registrado" "$(sql "SELECT valor FROM influenciador_lancamentos WHERE id_parceria = $pid")" 10.00
for t in vendas faturas repasses; do esperar "planilha de $t" "$(ver "$m" "$a/exportar/$t")" 200; done
esperar "extrato do influenciador" "$(ver "$x" "$p/financeiro")" 200
contem "mostra o ajuste" "$tmp/p.html" 'teste de ajuste'
esperar "minha conta" "$(ver "$x" "$p/conta")" 200

echo "Isolamento entre influenciadores"
z="$tmp/bia"
enviar "$z" "$p/cadastro" "$p/cadastro" nome="Bia Teste Lima" usuario="bia$r" email="bia$r@exemplo.com" senha=segredo-forte-1 senha_confirmacao=segredo-forte-1 cpf="$(cpf)" nascimento=1995-03-10 whatsapp="859$r"222 rede=@bia cep=60000000 logradouro=A numero=1 bairro=B cidade=C estado=CE termos=1 >/dev/null
enviar "$z" "$p/inicio" "$p/parcerias/$pid/sair" >/dev/null
esperar "Bia nao encerra a parceria da Ana" "$(sql "SELECT status FROM influenciador_parcerias WHERE id = $pid")" ativa
ver "$z" "$p/financeiro" >/dev/null; sem "Bia nao ve o extrato da Ana" "$tmp/p.html" 'teste de ajuste'
esperar "sair" "$(enviar "$x" "$p/inicio" "$p/sair")" 303
esperar "entra e mantem conectado" "$(enviar "$x" "$p/entrar" "$p/entrar" identificacao="ana$r" senha=segredo-forte-1 lembrar=1)" 303
sed -i '/cardapim_sessao/d' "$x"; cp "$x" "$tmp/aba"
esperar "sessao vencida: continua conectado" "$(ver "$x" "$p/inicio")" 200
esperar "segunda aba na mesma hora tambem" "$(ver "$tmp/aba" "$p/inicio")" 200
cp "$x" "$tmp/lembrado"; enviar "$x" "$p/inicio" "$p/sair" >/dev/null; sed -i '/cardapim_sessao/d' "$tmp/lembrado"
esperar "sair encerra o acesso lembrado" "$(ver "$tmp/lembrado" "$p/inicio")" 303
esperar "depois de sair, precisa entrar" "$(ver "$x" "$p/inicio")" 303

echo "Limpeza"
sql "DELETE FROM influenciador_lancamentos WHERE id_parceria = $pid" >/dev/null; sql "DELETE FROM influenciador_valores WHERE id_parceria = $pid" >/dev/null
sql "DELETE FROM influenciador_parcerias WHERE id = $pid" >/dev/null; sql "DELETE FROM cupons WHERE codigo = 'ANA$r'" >/dev/null
sql "DELETE FROM influenciadores WHERE usuario IN ('ana$r', 'bia$r')" >/dev/null; sql "DELETE FROM influenciador_programas WHERE id_restaurante = $rid" >/dev/null
echo
if [[ "$falhas" -gt 0 ]]; then echo "FALHOU: $falhas verificacao(oes) do programa de influenciadores."; exit 1; fi
echo "OK: programa de influenciadores (site dos parceiros, gerente e adm)."
