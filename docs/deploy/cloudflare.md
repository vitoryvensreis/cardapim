# Cloudflare na frente do Cardapim

Objetivo: absorver inundacoes de requisicoes (DDoS) antes da VPS, sem quebrar login, webhooks, agente do Windows nem tempo real.
Fazer num horario sem lojas funcionando. Ordem importa: o passo 3 precisa estar pronto antes de o trafego passar pelo Cloudflare.

## 1. Painel do Cloudflare

- DNS: registro do dominio com a nuvem laranja (proxied).
- SSL/TLS: modo **Full (strict)** (o certificado da VPS continua valendo). "Always Use HTTPS" ligado.
- Network: **WebSockets** ligado (o `/ws` do KDS, garcom e caixa).
- Security > WAF > Custom rules: regra **Skip** (pular Bot Fight / desafios) para:
  - `starts_with(http.request.uri.path, "/webhooks/")` (Asaas, Meta, WAHA);
  - `starts_with(http.request.uri.path, "/api/v1/desktop/")` (agente local do Windows);
  - `http.request.uri.path eq "/ws"`.
- Security > WAF > Rate limiting rules (o plano gratuito permite poucas regras; priorizar):
  1. `/login`, `/recuperar-senha`, `/api/v1/cliente/codigo`: poucas requisicoes por minuto por IP.
  2. `/api/v1/` como um todo, com limite folgado.
- Caching: nao cachear HTML (o sistema ja manda `no-store` nas areas logadas). Imagens em `/midia/` e `/assets/` podem ser cacheadas.

## 2. Nginx: IP real

Sem isto o PHP enxerga o IP do Cloudflare em toda requisicao e o limite de tentativas bloqueia todo mundo junto.

```bash
bash deploy/scripts/gerar-nginx-cloudflare-ips.sh > /etc/nginx/conf.d/cardapim-cloudflare-ips.conf
nginx -t && systemctl reload nginx
```

## 3. Nginx: limites e firewall

Seguir `deploy/nginx/cloudflare.conf.example` (partes 1, 2 e 3). Os limites sao folgados para uso normal
(uma pagina do cardapio com fotos fica bem abaixo de 30 requisicoes por segundo).

## 4. Conferir

- Login de um usuario de teste; em Plataforma > Logs o IP registrado deve ser o do celular/computador, nao do Cloudflare.
- Pedido de teste no cardapio online ate o acompanhamento.
- KDS e garcom recebendo pedido em tempo real.
- Webhook do Asaas: em Integracoes, "chegou aviso" apos um Pix de teste.
- Agente do Windows imprimindo.

## Cabecalhos de seguranca e CSP

O PHP ja envia `X-Frame-Options`, `HSTS` (so em HTTPS), `Referrer-Policy`, `Permissions-Policy` e a politica de conteudo (CSP)
em modo de observacao (`Content-Security-Policy-Report-Only`), que nao bloqueia nada: so registra no log do PHP linhas
`[Cardapim][CSP]`. Depois de alguns dias, se os avisos forem so de dominios conhecidos e ja liberados, trocar no `shared/.env`:

```
CSP_MODO=bloquear
```

`CSP_MODO=desligado` remove a CSP (uso emergencial). Classe: `app/Core/CabecalhosSeguranca.php`.
