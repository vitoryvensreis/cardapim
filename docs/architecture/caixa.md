# Modo caixa

Tela `/{slug}/caixa` para o caixa (e o gerente/adm_master): mesas e comandas, venda no balcao, delivery,
abrir e fechar o caixa, entradas e saidas de dinheiro e historico de fechamentos.

## Menu lateral

| Item | Rota | O que faz |
| --- | --- | --- |
| Caixa | `/caixa` | Abrir (troco inicial) ou resumo do turno: vendas, dinheiro na gaveta, ticket medio, por forma, atalhos |
| Mesas e comandas | `/caixa/mesas` | Mapa desenhado (tampo + cadeiras pelo numero de lugares): livre (toque abre a comanda) ou ocupada (total, itens, tempo); ultimo quadro "+ Nova mesa" cria a proxima; vendas de balcao em aberto |
| Delivery | `/caixa/delivery` | Pedidos do cardapio online por etapa; detalhe com aceitar, pronto, despachar, entregue, voltar etapa, cancelar |
| Entradas e saidas | `/caixa/movimentos` | Reforco de troco, sangria, despesa, fornecedor, entregador, vale |
| Fechamentos | `/caixa/historico` | Cada caixa: vendas por forma, esperado x contado, entradas/saidas e recebimentos |
| Cadastro de mesas | `/caixa/mesas/gerenciar` | Criar uma ou varias (1 a 15), editar numero/nome/lugares, pausar, excluir |

**Fila de delivery colada no menu**: logo abaixo dos links, do pedido mais antigo para o mais novo, com etapa
(Novo, Em preparo, Pronto, Saiu, Esperando Pix), cliente, bairro, tempo e valor. Atualiza sozinha pelo tempo real
(canal `pedidos`) e a cada 60 s e mostra "N novos" no item Delivery. Pedido novo acende o **aviso de pedido novo**
(luz em volta da tela, tremida leve e campainha), o mesmo da gerencia: ver [tempo-real.md](tempo-real.md#aviso-de-pedido-novo). No celular o menu e uma gaveta que rola inteira.

Gerente: `/gerencia/mesas` leva ao cadastro de mesas e `/entregas` ao Delivery do caixa. "Voltar a gerencia" no menu.

## Regras

- **Caixa**: um aberto por restaurante (coluna gerada + UNIQUE no banco). Vendas so sao recebidas com caixa aberto
  (comandas podem receber itens com o caixa fechado). Dinheiro esperado = troco inicial + recebido em dinheiro
  (ja sem troco) + entradas - saidas. Saida nao pode passar do dinheiro da gaveta.
- **Fechamento cego**: a pessoa conta as notas e moedas e digita o total ANTES de ver o esperado. O sistema grava
  esperado, contado, diferenca (sobrou/faltou), observacao e o resumo por forma (JSON, nao muda depois).
- **Comanda** = pedido `status 'aberto'`, `tipo 'mesa'` (a mesa e o "cliente", `id_mesa`) ou `tipo 'balcao'`.
  **Varias comandas por mesa** (desde 13/11/2026): quem chega depois ganha a propria comanda na mesma mesa, com o
  nome da pessoa (`pedidos.comanda_nome`, ate 40 letras; vazio = "Comanda 1", "Comanda 2"... na ordem de abertura).
  Cada comanda tem sua conta, servico, desconto e pagamento. Tocar na mesa abre a comanda mais antiga; dentro dela,
  abas com todas as comandas da mesa, "Nova comanda" e "Dar nome" (`_comandas-mesa.php`, sem JavaScript). A mesa so
  fica livre quando a ultima comanda fecha. Trocar de mesa aceita mesa ocupada (entra como mais uma comanda).
  **Mesa vazia desocupa**: tocar na mesa ocupa na hora; se quem abriu sai da comanda sem lancar nada, `mesa-vazia.js`
  envia `POST /comandas/{id}/liberar` (entregue pelo `sw.js`, que segue vivo com a pagina fechando) e `ComandaService::liberarSeVazia` apaga a comanda. Fica ocupada se ja teve item
  (mesmo cancelado), pagamento, Pix, impressao, nota ou nome, e se quem saiu nao foi quem abriu. Celular sem internet ou
  sem bateria: a mesa continua ocupada ate quem abriu entrar e sair, ou alguem cancelar a comanda.
  Limite: 20 comandas abertas por mesa. Dois aparelhos tocando na mesma mesa livre: `SELECT ... FOR UPDATE` na mesa,
  o segundo recebe a mesma comanda. Taxa de servico de 10% ligada por padrao
  na mesa (desligavel), desconto exige motivo, "dividir por N pessoas", trocar de mesa, imprimir a conta pelo Deliveryzim Agent ([impressao-agent.md](impressao-agent.md)); no balcao, observacao do pedido (sai no cupom).
- **Estoque**: cada item lancado na comanda baixa os insumos NA HORA pela ficha tecnica e guarda o consumo no item
  (`pedido_itens.consumo_estoque`). Item cancelado (com motivo) devolve exatamente esse consumo; comanda cancelada
  devolve tudo (o motivo do cancelamento da comanda e opcional; sem motivo grava "Cancelada no caixa"). Faltou insumo: o item nao e lancado e a mensagem diz o que falta.
- **Delivery**: o estoque e baixado quando o CLIENTE faz o pedido (`CriarPedido`). Aceitar, pronto, despachar e
  entregar NAO baixam de novo; cancelar devolve. Testado em `tests/http/caixa.sh` (linhas "ESTOQUE").
- **Despacho**: so motoqueiros ativos do proprio restaurante; grava `id_entregador` e `despachado_em`; o cliente ve
  "Saiu para entrega". Retirada: pronto -> "Cliente retirou".
- **Mesas iniciais**: todo restaurante comeca com 5 mesas (1 a 5, 4 lugares) - migration
  `20261111100000_entregador_posicoes_mesas_padrao.php` para os existentes e `MesaRepository::criarPadrao()` para
  restaurantes novos. O "+" (`POST /caixa/mesas/nova`) cria o maior numero + 1 (pula numeros em uso).
- **Pagamento**: `pedido_pagamentos` (uma conta pode ter varias formas). Dinheiro aceita "cliente entregou" e calcula
  o troco AO VIVO enquanto a pessoa digita (verde "Troco" ou vermelho "Ainda falta", `caixa.js`); depois de receber,
  a comanda mostra um cartao grande "Devolva de troco" (flash `caixa_troco`, some ao recarregar). Conta paga = comanda concluida (`forma_pagamento` unica ou `misto`), mesa livre. Delivery entregue registra
  a forma do pedido no caixa (Pix pelo app entra como `pix_online`, sem passar pela gaveta).
- Tudo com transacao, CSRF, conferencia de cargo + restaurante a cada acao e log em `log_user`
  (caixa aberto/fechado, entrada/saida, mesa criada/editada/excluida, item cancelado, desconto, conta fechada,
  pedido despachado/cancelado). Eventos no outbox: `caixa.*`, `comanda.*`, `mesa.*`, `pedido.atualizado`, `entrega.despachada`.

## Entrega feita no caixa (venda no balcão que vira entrega)

Na venda no balcão aberta, a Conta tem a aba **Entrega** logo depois de "Adicionar observação ao pedido"
(`Views/caixa/_entrega-balcao.php`, `public/assets/js/caixa-entrega.js`, `css/caixa-entrega.css`). Nunca aparece em mesa.

- Caixinha **Pedido para entrega**. Desmarcada, a venda funciona como sempre. Marcada, aparecem telefone (com **Buscar**),
  nome, rua, número, bairro e complemento, e o botão "Receber e fechar conta" vira **Preparar pedido**.
- **Buscar** pelo telefone: nome e último endereço desse número **neste restaurante** (`PedidoRepository::ultimoDoTelefone`).
- Ao terminar rua e número, o bairro e o CEP são buscados na cidade do restaurante (`Geocodificador::ruas`, ViaCEP
  `/ws/UF/Cidade/Rua/json/`, cache de 30 dias). Rua com mais de um bairro mostra os bairros para escolher; sem resultado,
  o operador digita o bairro. Trocar o bairro recalcula a taxa.
- Taxa pela mesma regra do cardápio online (`VerificadorEntrega`). **Fora da área bloqueia o envio**; abaixo do pedido
  mínimo só avisa.
- Popup **Preparar pedido** (`_preparar-pedido.php`): pagamento **agora** (entra no caixa na hora e o pedido vai como pago)
  ou **na entrega** (entra no "Entregue e recebido"); dinheiro com troco, Pix, crédito ou débito.
- `EntregaBalcaoService::preparar` (em transação, com a venda travada) exige caixa aberto, venda sem pagamento e sem Pix
  pendente, recalcula taxa e total (itens − desconto + taxa; serviço zerado), grava endereço e área, deixa o pedido
  `entrega` / `em_preparo` com `origem = 'balcao'`, registra o pagamento (se agora), avisa a fila em tempo real e o
  WhatsApp do cliente (eventos ligados no restaurante). A cozinha recebe só os itens que ainda não tinham saído
  (`FilaImpressao::producaoEntregaBalcao`). Não precisa de migration.
- `DeliveryService::concluir` não registra de novo o pagamento já feito no caixa. Cancelar um pedido pago no caixa avisa
  para devolver o valor e registrar a saída. Estoque: baixado item a item no lançamento; cancelar devolve.
- O pedido aparece com o selo **Caixa** na fila, "Feito no caixa" no pedido e "FEITO NO CAIXA" na comanda da cozinha.
- O que foi digitado fica guardado na aba do navegador (`sessionStorage`), porque a Conta é redesenhada a cada item lançado
  (`caixa.js` avisa com o evento `cardapim:regioes-trocadas`).

Rotas (POST, CSRF, acesso do caixa): `/comandas/{id}/entrega/telefone`, `/entrega/bairro`, `/entrega/calcular` (JSON) e
`/comandas/{id}/entrega` (Preparar pedido). Testes: `tests/unit/entrega-balcao.php` e a seção "Entrega feita no caixa"
de `tests/http/caixa.sh`.

## Tabelas (migration `20261110140000_create_caixa_mesas.php`)

- `mesas`: numero (unico por restaurante; NULL quando excluida com historico), apelido, lugares, ativo, excluida_em.
- `caixas`: status, aberto_em/por, valor_abertura, fechado_em/por, dinheiro_esperado, dinheiro_contado, diferenca, resumo, observacao.
- `caixa_movimentos`: tipo (entrada/saida), categoria, descricao, valor, quem, quando.
- `pedido_pagamentos`: forma (dinheiro, debito, credito, pix, pix_online), valor, troco, caixa, quem; `taxa` e
  `taxa_rotulo` (taxa da forma de pagamento ja incluida no valor; ver `pedidos.md`, "A mesma taxa em todo fechamento").
- `pedidos` (+): status `aberto`, forma `misto` e opcional na comanda, `id_mesa`, `id_entregador`, `id_caixa`,
  `servico_percentual`, `taxa_servico` (entra no CHECK do total), `motivo_desconto`, `pessoas`, `despachado_em`.
- `pedido_itens` (+): `id_user` (quem lancou), `consumo_estoque`, `cancelado_em`, `motivo_cancelamento`, `id_user_cancelou`.

Verificacao: `php database/verify-caixa.php --verify`.

Delivery: `POST /{slug}/caixa/delivery/{id}/forma` = "Trocar forma de pagamento" (mesmo popup do motoboy, sem QR; ver
`entregas.md`). `POST /{slug}/caixa/delivery/{id}/confirmar-pix` = "Recebi o comprovante, confirmar Pix" do Pix pela chave (popup
"Confirmar pagamento Pix", aberto sozinho depois do aceite com `?confirmar-pix=1`).

### Voltar etapa (desfazer)

`POST /{slug}/caixa/delivery/{id}/voltar` (campo `motivo` opcional, ate 140 caracteres, so a equipe ve) =
"Voltar para ..." logo abaixo da barra de etapas (`DeliveryService::voltar`, `opcaoVoltar`, `etapaAnterior`).

| Agora | Volta para | Efeito extra |
|---|---|---|
| Em preparo | Recebido | - |
| Pronto | Em preparo | - |
| Saiu para entrega | Pronto | limpa `id_entregador` e `despachado_em`; tempo real `entregas: entrega.retirada`; apaga a posicao do motoboy se ele nao leva mais nada |
| Entregue | Saiu para entrega | desfaz o recebimento (abaixo) |
| Retirado | Pronto | desfaz o recebimento (abaixo) |

- Desfazer o recebimento (so gerente/adm_master, conferido no servidor): numa transacao com o caixa aberto travado
  (`FOR UPDATE`), apaga de `pedido_pagamentos` so o pagamento lancado NA conclusao, volta `pagamento_status` para
  `pendente` (continua `pago` se ja estava pago antes: Pix pelo app, Pix pela chave conferido, pago na hora no balcao),
  limpa `concluido_em` e tira a nota da fila (`fiscal_documentos` ainda `pendente`/`bloqueada`/`rejeitada` sem numero).
- Como saber o pagamento da conclusao: o texto da linha do tempo de `concluir` termina com
  "Pagamento registrado no caixa: R$ X." ou "Pagamento já estava no caixa.". Pedido concluido antes dessa marca: vale o
  horario (`pedido_pagamentos.criado_em >= concluido_em`).
- Bloqueios: pedido do iFood com a integracao ligada (o iFood nao aceita voltar), entregue pelo entregador do iFood,
  caixa do recebimento ja fechado, nota fiscal ja emitida, recebido/cancelado/aguardando Pix (sem etapa anterior).
- Nao mexe no estoque e nao manda WhatsApp (o aviso de cada etapa sai uma vez so; avancar de novo nao repete).
- Linha do tempo: "Voltou para Pronto (desfeito por Fulano). Motivo: ..."; Auditoria "Pedido voltou de etapa" com o
  valor tirado do caixa. O acompanhamento do cliente (`CheckoutPublico::pedidoParaCliente`) so marca as etapas ate a atual.
- Testes: bloco "Voltar etapa do pedido" em `tests/http/caixa.sh` e `DeliveryService::etapaAnterior` em `tests/unit/caixa.php`.

Varias comandas por mesa (migration `20261113100000_pedidos_varias_comandas.php`): `pedidos.comanda_nome` e o indice
de `mesa_aberta` deixa de ser unico (`idx_pedidos_mesa_aberta`). Verificacao: `php database/verify-comandas.php --verify`.

Rotas novas (CSRF, caixa/gerente; as mesmas no garcom em `/{slug}/garcom/...`):

| Metodo | Rota | O que faz |
| --- | --- | --- |
| POST | `/{slug}/caixa/mesas/{id}/comandas` | Nova comanda na mesa (`nome` opcional, `voltar_comanda` para voltar em caso de erro) |
| POST | `/{slug}/caixa/comandas/{id}/nome` | Da, troca ou tira (`nome` vazio) o nome da comanda; no balcao muda o nome do cliente |
| POST | `/{slug}/caixa/comandas/{id}/observacao` | Observacao do pedido de balcao (ate 300, vazio apaga); sai na impressao |
| POST | `/{slug}/caixa/imprimir/{comanda,pedido,caixa}/{id}` | Manda o cupom para o Deliveryzim Agent; `GET /{slug}/caixa/imprimir/{id}` = situacao |

## Funcoes de caixa pesquisadas

Feitas agora: abertura com fundo de troco, sangria e reforco (suprimento), despesas, fechamento por forma de
pagamento com conferencia cega, historico por operador, mapa de mesas, comanda, transferencia entre mesas, divisao da
conta por pessoas e por formas, taxa de servico, desconto com motivo, cancelamento de item com motivo e devolucao ao
estoque, venda no balcao, fila de delivery com despacho e impressao da conta/pedido.

Para depois: NFC-e (nota fiscal), TEF/maquininha integrada, juntar mesas, couvert, tela da cozinha (KDS),
app do garcom, comprovante de sangria para assinar, permissao do gerente para cancelar/descontar acima de um limite,
relatorios por periodo e por operador, area do entregador com as entregas dele.


## Painel do garçom

O garçom usa as mesmas comandas e regras de pagamento pelo celular em `/{slug}/garcom` (ver [garcom.md](garcom.md)). O que ele lança e recebe aparece aqui na hora (tempo real, canal `mesas`).

## Botões que pedem confirmação (correção de 22/11/2026)

Formulários com `data-confirm` (janela "Tem certeza?", `confirmar.js`) e `data-validate-form` (trava contra clique
duplo, `forms.js`): a trava só vale **depois** do "Confirmar". Antes, o primeiro clique travava o botão e o envio
confirmado era cancelado, e "Fechar caixa" (e outros formulários com confirmação) não faziam nada. Campo inválido não
abre a janela. O "Abrir caixa" do topo (caixa fechado) leva ao campo "Troco inicial" e, na própria tela, rola, foca e
destaca o formulário em vez de recarregar. Teste: `tests/js/confirmar-trava.js` (roda no CI).


## Produtos repetidos na comanda (agrupamento visual)

O sistema continua gravando cada lancamento em `pedido_itens` (com ID, funcionario, horario, quantidade, preco e consumo de estoque proprios). `ComandaService::detalhes()` fornece tanto `itens` originais quanto `itens_agrupados`, calculados por `AgrupadorItensComanda` para a apresentacao. A regra e unica para caixa, garcom e conta impressa.

- Produtos comuns com mesmo `id_produto`, nome historico, preco unitario, unidade, complementos e observacao sao mostrados numa linha com quantidade e total somados.
- Produtos com preco/personalizacao diferentes, por peso/volume, sem ID ou cancelados permanecem individuais.
- Componentes de combo sao reunidos exclusivamente pelo `combo_lote`, preservando lotes distintos e o cancelamento do combo inteiro.
- No caixa e no garcom, `Ver N lancamentos` expande a lista de horarios, responsaveis, valores e a acao de cancelar **o lancamento original** (conforme a permissao do perfil). Um lancamento com 3 unidades continua sendo cancelado integralmente.
- As operacoes de escrita, baixa e devolucao de estoque, pagamentos, auditoria, contagem de itens, impressao incremental e historico detalhado nao usam os grupos. Nao ha migration.

Teste: `php tests/unit/agrupador-itens-comanda.php`.
