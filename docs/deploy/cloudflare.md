# Cloudflare na frente do Cardapim

Objetivo: absorver inundacoes de requisicoes (DDoS) antes da VPS, sem quebrar login, webhooks, agente do Windows nem tempo real.
Fazer num horario sem lojas funcionando. Ordem importa: o passo 3 precisa estar pronto antes de o trafego passar pelo Cloudflare.

Estado em producao (aplicado em 07/12/2026): `deliveryzim.com.br` e `deliveryzim.com` no Cloudflare (plano Free),
nameservers trocados na Hostinger, nuvem laranja nos dois, `.com` redirecionando para o `.com.br`.

## 1. Painel do Cloudflare (por dominio)

1. **Add a domain** > plano Free > importacao automatica. Conferir os registros (A, CNAME `www`, MX, SPF, DKIM, DMARC).
   Deixar o A e o `www` em **DNS only** (nuvem cinza) ate o passo 3 estar pronto.
2. Trocar os nameservers no registrador (Hostinger > Dominios > DNS / Nameservers) pelos dois que o Cloudflare mostrar.
   Conferir antes que o DNSSEC esta desligado.
3. **Overview > Manage AI bot access**: desligar **Bot Preference Sync** (ele altera o `robots.txt` gerado pelo sistema).
4. **SSL/TLS > Overview > Configure > Custom SSL/TLS > Full (Strict)**. O certificado do CloudPanel cobre
   `deliveryzim.com.br`, `www.deliveryzim.com.br`, `deliveryzim.com` e `www.deliveryzim.com`.
5. **Network**: WebSockets ligado (o `/ws` do KDS, garcom e caixa).
6. **Security > Security rules > Custom rule** `Deliveryzim - integracoes`, acao **Skip**:
   ```
   (starts_with(http.request.uri.path, "/webhooks/")) or (starts_with(http.request.uri.path, "/api/v1/desktop/")) or (http.request.uri.path eq "/ws")
   ```
   Marcar: all remaining custom rules, rate limiting rules, managed rules, Super Bot Fight Mode e, em
   "More components to skip", Browser Integrity Check, Security Level e User Agent Blocking.
   **Nao** marcar "All remaining custom rules in this phase" junto (o Cloudflare recusa: phase e ruleset juntos).
   No plano Free o **Bot Fight Mode** nao e pulado por regra: manter desligado em Security > Settings.
7. **Security > Security rules > Rate limiting rule** (o Free permite 1 regra, periodo e bloqueio de 10 s, por IP):
   ```
   (http.request.method eq "POST" and http.request.uri.path in {"/login" "/login/verificacao" "/recuperar-senha" "/api/v1/cliente/codigo"})
   ```
   5 requisicoes em 10 segundos > Block por 10 segundos.
8. So entao: nuvem **laranja** no A e no `www`.

## 2. Nginx (CloudPanel): IP real do visitante

O CloudPanel **nao** carrega `/etc/nginx/conf.d/`. A configuracao de IP real fica no bloco `http` de
`/etc/nginx/nginx.conf`, que vem de fabrica com `set_real_ip_from 0.0.0.0/0` e `real_ip_header` desligado.
Isso, alem de mostrar o IP do Cloudflare, deixava qualquer um forjar o proprio IP com o cabecalho `X-Real-IP`
(driblando o limite de tentativas e sujando a auditoria). Correcao aplicada, como root:

```bash
cp /etc/nginx/nginx.conf /etc/nginx/nginx.conf.bak-$(date +%Y%m%d%H%M)
bash CAMINHO/current/deploy/scripts/gerar-nginx-cloudflare-ips.sh --apenas-faixas > /etc/nginx/cloudflare-real-ip.conf
sed -i 's|^\(\s*\)set_real_ip_from 0\.0\.0\.0/0;|\1#set_real_ip_from 0.0.0.0/0;|' /etc/nginx/nginx.conf
sed -i 's|^\(\s*\)#real_ip_header X-Forwarded-For;|\1real_ip_header X-Forwarded-For;\n\1include /etc/nginx/cloudflare-real-ip.conf;|' /etc/nginx/nginx.conf
nginx -t && systemctl reload nginx
```

Resultado no bloco `http` (mantem `real_ip_recursive on`, 127.0.0.1 e as redes internas, porque o vhost do
CloudPanel repassa da porta 443 para a 8080 com `X-Forwarded-For`):

```
real_ip_recursive on;
set_real_ip_from 127.0.0.1;
set_real_ip_from 10.0.0.0/8;
set_real_ip_from 172.16.0.0/12;
set_real_ip_from 192.168.0.0/16;
#set_real_ip_from 0.0.0.0/0;
real_ip_header X-Forwarded-For;
include /etc/nginx/cloudflare-real-ip.conf;
```

Desfazer: `cp /etc/nginx/nginx.conf.bak-AAAAMMDDHHMM /etc/nginx/nginx.conf && nginx -t && systemctl reload nginx`.

Atencao: uma atualizacao do CloudPanel pode reescrever o `nginx.conf`. Depois de cada atualizacao, conferir em
Plataforma > Logs de auditoria se o IP do login e o da internet do usuario (e nao 104.x, 172.64-71.x ou 162.158.x).
Atualizar as faixas de vez em quando rodando de novo o gerador com `--apenas-faixas`.

## 3. Limites no Nginx e firewall (opcional)

Exemplo em `deploy/nginx/cloudflare.conf.example`. Cuidado: a mesma VPS serve outros sites e o servidor de e-mail;
restringir as portas 80/443 so ao Cloudflare derruba qualquer site que nao esteja atras dele.

## 4. Conferir

- Login de um usuario de teste; em Plataforma > Logs o IP registrado deve ser o do celular/computador, nao do Cloudflare.
- Pedido de teste no cardapio online ate o acompanhamento.
- KDS e garcom recebendo pedido em tempo real.
- Webhook do Asaas: em Integracoes, "chegou aviso" apos um Pix de teste.
- Agente do Windows imprimindo.
- Se algo falhar: voltar o A e o `www` para nuvem cinza (efeito em segundos).

## Cabecalhos de seguranca e CSP

O PHP ja envia `X-Frame-Options`, `HSTS` (so em HTTPS), `Referrer-Policy`, `Permissions-Policy` e a politica de conteudo (CSP)
em modo de observacao (`Content-Security-Policy-Report-Only`), que nao bloqueia nada: so registra no log do PHP linhas
`[Cardapim][CSP]`. Depois de alguns dias, se os avisos forem so de dominios conhecidos e ja liberados, trocar no `shared/.env`:

```
CSP_MODO=bloquear
```

`CSP_MODO=desligado` remove a CSP (uso emergencial). Classe: `app/Core/CabecalhosSeguranca.php`.
