# Planos, cadastro e assinaturas

## Planos (`/painel/planos`, so adm_master)

- **Publico** (`visibilidade = 1`): aparece na pagina inicial, no cadastro e na troca de plano do gerente.
- **Privado** (`visibilidade = 0`): so pelo **link de convite** `/cadastro?convite=<codigo_convite>` (24 hex). "Trocar link"
  gera outro codigo e o antigo deixa de valer.
- **Vitalicio** (`periodo = 'vitalicio'`): sempre gratis (`CHECK valor = 0`), nunca gera cobranca. Ex.: loja parceira.
- **Pausado** (`ativo = 0`): ninguem novo assina (nem pelo convite); quem ja assinou continua.
- Mudar o preco nao muda quem ja assinou (a assinatura copia valor e periodo). Plano ja assinado nao pode ser excluido.
- Codigo: `PlanoService`, `PlanoRepository`, `Plataforma/PlanosController`, views `plataforma/planos/*`, `planos.js`.

## Cadastro (`GET/POST /cadastro`)

`CadastroRestaurante::cadastrar` valida tudo no servidor (CPF, WhatsApp, CNPJ, usuario, e-mail, senha, termos, plano) e,
em uma transacao, cria o restaurante (slug unico a partir do nome), o gerente, as 5 mesas e a assinatura. Depois entra
na conta (`Autenticacao::entrarAposCadastro`). Limite: 10 tentativas por IP por hora. Plano pago so com o Asaas da
plataforma conectado.

| Plano | Restaurante | Assinatura | Cobranca |
| --- | --- | --- | --- |
| Gratis (convite/vitalicio) | `ativo` | `ativa`, `vence_em` NULL | nenhuma |
| Pago com dias gratis (`teste_dias`) | `ativo` | `ativa` ate o 1o vencimento | 1a fatura no fim do teste |
| Pago sem teste | `pendente` (monta tudo, cardapio fora do ar) | `aguardando` | 1a fatura em `vencimento_dias` |

## Promocoes (cupons do cadastro)

Tela: `/painel/promocoes` (so adm_master). Codigo: `Controllers/Plataforma/PromocoesController`, `Services/Plataforma/PromocaoService`,
`Repositories/Plataforma/PromocaoRepository`, views `plataforma/promocoes/{lista,form}.php`, `promocoes.css`, `promocoes.js` (previa e campos).

Rotas: `GET /painel/promocoes`, `GET /painel/promocoes/nova`, `POST /painel/promocoes`, `GET|POST /painel/promocoes/{id}`,
`POST /painel/promocoes/{id}/ativo` (pausar/retomar), `POST /painel/promocoes/{id}/excluir` (so sem uso).

- **Beneficio**: dias gratis (0 a 365; 0 = usa o `teste_dias` padrao) e/ou desconto `percentual` (1% a 90%) ou `valor` (R$) nas
  `desconto_faturas` primeiras faturas (1 a 24). Pelo menos um beneficio. Desconto em R$ que deixaria algum plano elegivel abaixo
  de R$ 5,00 (minimo do Asaas) e recusado na tela.
- **Codigo**: letras e numeros, 3 a 30, maiusculas, unico (`uq_promocoes_codigo`). Em branco, vem do nome sem acentos.
- **Planos**: sem linhas em `promocao_planos` = todos os planos pagos (inclusive os criados depois). Plano gratis nunca usa cupom.
- **Validade e limite**: `valida_ate` (vale ate o fim do dia), `limite_usos` e `ativo`. Situacao na lista (Ativa, Pausada,
  Expirada, Esgotada) e calculada.
- **Cadastro**: `/cadastro?promo=CODIGO` (ou campo "Tenho um cupom"). `CadastroRestaurante` confere o cupom antes e de novo
  dentro da transacao com `SELECT ... FOR UPDATE` (`PromocaoService::reservarUso`), que tambem soma o uso: o limite nao estoura com
  cadastros simultaneos. Cada CNPJ usa no maximo um cupom (CNPJ unico em `restaurantes`).
- **Copia do beneficio**: `assinaturas.id_promocao`, `promo_desconto_tipo`, `promo_desconto_valor`, `promo_desconto_faturas` e
  `promo_faturas_usadas`. Editar a promocao so vale para os proximos cadastros. Trocar de plano cria outra assinatura local, sem desconto.
- **Desconto nas faturas** (`AssinaturaCobranca::aplicarDescontoPromocional`): a assinatura no Asaas fica com o valor cheio.
  Quando uma fatura em aberto chega (aviso `PAYMENT_CREATED`, sincronizacao ao gerar ou conciliacao a cada 15 min) e ainda ha
  desconto, o sistema reserva a fatura (`valor_original` = valor cheio, so uma chamada consegue), conta o uso e envia
  `PUT /payments/{id}` com o valor novo (`PromocaoService::valorComDesconto`, em centavos, minimo R$ 5,00). Se o Asaas recusar,
  a reserva e desfeita e a proxima passagem tenta de novo. Fatura paga nunca e alterada; se o cliente pagar antes do ajuste,
  paga o valor cheio (o desconto nao e consumido).
- **Onde aparece**: Faturas (valor original riscado), pagina do restaurante ("Entrou com a promocao X", cobrancas com desconto)
  e Assinatura do gerente ("as proximas N cobrancas saem por R$ X").
- **Exclusao**: promocao usada nao e apagada (FK `fk_assinaturas_promocao`), so pausada. Auditoria: `Promoção criada/alterada/
  pausada/retomada/excluída` e o cupom no log `Cadastro do restaurante`.
- Homologar no Sandbox do Asaas antes de divulgar promocoes com desconto: conferir que a fatura criada pela assinatura aceita
  `PUT /payments/{id}` com `value` e que o link da fatura mostra o valor novo.

## Cobranca no Asaas da plataforma (`AssinaturaCobranca`)

- `gerar`: cliente (`POST /customers`, CNPJ do restaurante, e-mail, celular; `notificationDisabled` conforme "Asaas envia a
  fatura") + assinatura (`POST /subscriptions`: `billingType`, `value`, `nextDueDate`, `cycle`, multa/juros/desconto das
  regras, `externalReference = assinatura:{id}`) e traz as faturas (`GET /subscriptions/{id}/payments`). Falha fica em
  `assinaturas.cobranca_erro` e o gerente ve "Gerar cobranca".
- **Aviso (webhook) da plataforma**: `PAYMENT_*` com `payment.subscription` (ou `externalReference`) grava a fatura em
  `assinatura_faturas` sem duplicar (`UNIQUE ambiente+asaas_id`); paga = estende `vence_em` (vencimento + periodo),
  `ultimo_pagamento` e libera o restaurante (`pendente`/`inadimplente` -> `ativo`). Fatura paga nunca volta a pendente.
- **Atraso**: fatura em aberto com vencimento + `tolerancia_dias` no passado -> restaurante `inadimplente`. Conferido ao
  abrir qualquer tela do restaurante, no cardapio publico e pela rotina `bin/cobranca-diaria.php` (cron diario opcional:
  `php8.4 /home/<usuario>/apps/cardapim/current/bin/cobranca-diaria.php`).
- **inadimplente**: o gerente entra, mas so na Assinatura (as outras abas redirecionam); caixa, garcom e entregador
  veem "acesso pausado"; o cardapio sai do ar. `suspenso`/`inativo` continuam sendo decisao da administracao.
- Troca de plano pago -> pago: `PUT /subscriptions/{id}` (novo valor/ciclo nas proximas faturas). Para gratis: remove a
  assinatura no Asaas. Cancelar: `DELETE /subscriptions/{id}`, usa ate `vence_em`; depois o restaurante fica
  `inadimplente` ate escolher um plano. Desfazer: nova assinatura a partir de `vence_em`.

## Retorno do pagamento hospedado

- Novas assinaturas enviam `callback.successUrl` (APP_URL HTTPS + /{slug}/gerencia/assinatura?retorno=asaas) e `autoRedirect: true`.
- A URL deve usar o domínio cadastrado na conta comercial Asaas. Pix e cartão podem retornar automaticamente; boleto pode confirmar depois. O retorno nunca prova pagamento.
- A tela autenticada consulta a recorrência da própria loja com limite de tentativas e mantém o webhook como confirmação principal.
- Assinaturas existentes precisam de atualização do callback via PUT /subscriptions/{id}; faturas já emitidas podem exigir PUT /payments/{id}, somente se elegíveis. Não recriar cobranças para alterar o retorno.
- Troca de plano não altera os valores das cobranças pendentes já geradas (`updatePendingPayments: false`).
- Documentação oficial: https://docs.asaas.com/docs/redirecionamento-apos-o-pagamento e https://docs.asaas.com/reference/atualizar-assinatura-existente.

## Confirmação da primeira contratação

- Após cadastro pago sem teste gratuito e emissão bem-sucedida, o controller registra na sessão um aviso de uso único vinculado ao gerente e restaurante.
- A tela de assinatura consome o aviso e só renderiza o diálogo quando a primeira cobrança está pendente, com valor positivo e link de pagamento. Retornos do Asaas, recargas, logins posteriores, planos gratuitos, testes gratuitos e falhas de emissão não abrem o checkout.
- O diálogo usa o mesmo link da fatura, em nova aba, e dados já disponíveis da assinatura. Fechar o diálogo mantém a página e o botão de pagamento original; não cria cobrança ou altera estado financeiro. CSS e JS externos são carregados somente quando necessários.

## Proteção contra duplicidade e conciliação

- Emissão, troca de plano, cancelamento e reativação usam a mesma trava nomeada do MySQL por restaurante. Operações simultâneas retornam mensagem de tentativa em andamento.
- Antes de emitir, a API consulta clientes e assinaturas pela referência externa (e CNPJ/cliente). Uma correspondência única é recuperada; resultados ambíguos impedem emissão.
- Antes de um POST financeiro, registra-se em `cobranca_erro` a etapa `CONFIRMAR_CLIENTE:` ou `CONFIRMAR_ASSINATURA:`. Resposta perdida, timeout ou erro indeterminado preserva o marcador. Uma nova tentativa busca o registro original; se não for encontrado, o suporte deve conferir no Asaas antes de autorizar nova emissão. Não apagar o marcador sem confirmar que a solicitação anterior não foi efetivada. Rejeições HTTP explícitas de validação/autorização permitem nova tentativa.
- Uma assinatura já vinculada não gera outra recorrência se a consulta das faturas falhar. Webhooks de assinatura antiga não liberam a assinatura vigente; o fallback por referência exige tentativa registrada, ambiente e cliente correspondentes.
- `bin/conciliar-assinaturas.php` consulta somente recorrências próximas do vencimento, recentes ou aguardando, e faturas de janela recente (7 dias), em lotes de 25, com intervalo de 250 ms. O deploy instala o cron a cada 15 minutos com marcador próprio, sem substituir o cron de Pix. Webhooks continuam sendo o mecanismo principal.
- O botão Atualizar agora, exclusivo do administrador da plataforma, descobre faturas das recorrências vigentes e concilia todas as faturas locais do ambiente conectado pelo ID individual, inclusive antigas. A operação usa a mesma trava MySQL do cron, e não cria cobranças. Para limitar a duração da requisição, processa até 40 itens ou até 15 segundos entre consultas; quando parcial, o administrador clica novamente para retomar o cursor na sessão. Falhas são informadas, não tratadas como sucesso. Uma nova execução completa pode recuperar falhas anteriores.
- Faturas conhecidas sem recorrência local correspondente são conferidas pelo ID no Asaas e cliente do contrato original. Atualizam o histórico, sem alterar a cobertura de uma nova recorrência. O webhook das lojas, credenciais, geração e expiração de Pix não são alterados.
- Referências: https://docs.asaas.com/docs/polling-vs-webhooks e https://docs.asaas.com/reference/recuperar-uma-unica-cobranca.
- Documentação oficial: https://docs.asaas.com/reference/listar-clientes e https://docs.asaas.com/reference/listar-assinaturas.
- Ainda pendente: recuperação agendada das tentativas incertas sem vínculo local, reconstrução histórica de contratos já reatribuídos, conciliação de faturas sem vínculo local seguro, cobertura de contratos cancelados sem recorrência, valor líquido e homologação de todos os casos no Sandbox.

## Validade, estornos e consistência financeira

- Assinatura paga ativa com `vence_em` anterior à data limite (hoje menos tolerância) bloqueia mesmo sem fatura local. Plano gratuito e suspensão administrativa são preservados.
- Transições conflitantes de fatura são verificadas pontualmente via GET /payments/{id}. Eventos antigos não restabelecem pagamentos estornados. Uma exclusão isolada não revoga fatura paga.
- Estorno integral ou chargeback retiram a cobertura perdida se não houver outro ciclo pago válido; a disputa revertida pode restaurar o acesso após confirmação atual do Asaas. Estorno em processamento e estorno parcial não revogam o acesso; contabilização líquida parcial não implementada.
- Faturas já gravadas preservam o vínculo com o plano original; a extensão considera o ciclo desse contrato. Não há reconstrução retroativa de vínculos já alterados antes desta versão.
- Novos eventos de estorno/chargeback são inscritos somente no webhook da plataforma. Após deploy, reconfigurar/verificar os eventos do webhook Asaas já existente; o código não muda a inscrição remota automaticamente.
- A cobertura de teste gratuito não tem snapshot separado nesta versão: estorno integral de pagamento antecipado pode suspender acesso antes do fim do teste. Homologar e definir política antes de habilitar em produção.
- Referência: https://docs.asaas.com/docs/webhook-para-cobrancas e https://docs.asaas.com/reference/recuperar-uma-unica-cobranca.

## Atualização retroativa de callbacks

Com o APP_URL HTTPS correto e o ambiente Asaas explicitamente selecionado, executar como usuário do site:

```bash
php8.4 bin/atualizar-retorno-asaas.php --restaurante=ID --ambiente=sandbox
# Após conferir a simulação e homologar:
php8.4 bin/atualizar-retorno-asaas.php --restaurante=ID --ambiente=sandbox --apply
```

O comando valida recorrência vigente, cliente e ambiente. Por padrão não altera o Asaas; com --apply, envia somente callback e updatePendingPayments=false na recorrência, e somente callback nas cobranças pendentes/vencidas elegíveis. Não recria faturas, nem altera valores ou vencimentos. A execução em produção exige homologação e autorização, com `--ambiente=producao`. Não executar em lote indiscriminadamente. Referência: https://docs.asaas.com/reference/atualizar-cobranca-existente.

## Tabelas (migration `20261112100000_planos_assinaturas_cobranca.php`)

- `planos`: `periodo` + `vitalicio`, `codigo_convite CHAR(24) UNIQUE`, `CHECK (periodo <> 'vitalicio' OR valor = 0)`.
- `restaurantes.status_rest` + `inadimplente`.
- `assinaturas`: `status` + `aguardando`, `vence_em` NULL, `ambiente`, `asaas_cliente_id`, `asaas_assinatura_id`, `cobranca_erro`.
- `assinatura_faturas`: `id_restaurante`, `id_assinatura`, `ambiente`, `asaas_id`, `valor DECIMAL(10,2)`, `vencimento`,
  `status` (pendente, paga, vencida, cancelada, estornada), `forma`, `link_fatura`, `link_boleto`, `pago_em`.

## Marca da plataforma (`/painel/configuracoes`)

`MarcaService` grava `nome_sistema`, `descricao_padrao`, `texto_rodape` e as imagens (`logo_preta`, `logo_branca`,
`logo_colorida`, `icone`, `icone_app`) na tabela `configuracoes`. Uploads (`MarcaUpload`): SVG conferido (sem script,
eventos, links externos, entidades) ou PNG/JPG/WebP regravado com GD; icone do app quadrado >= 512 gera 512, 192,
maskable e apple (180). Arquivos em `storage/uploads/marca`, servidos por `/midia/marca/{nome}-{ext}` (sem extensao no endereco, ver `Shared/MidiaUrl`: o Nginx do CloudPanel intercepta `.svg`/`.png` e responde 404) com CSP `sandbox`.

## Testes

`tests/http/promocoes.sh` (promocoes, cupom no cadastro, desconto na 1a fatura com o Asaas falso), `tests/unit/promocoes.php`,
`tests/http/planos-cadastro.sh` (planos, convite, marca, cadastro gratis e pago, aviso de pagamento, atraso, cancelar) e
`tests/unit/assinaturas.php`.
