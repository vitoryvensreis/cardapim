# Custos das APIs

Tela: `/painel/custos` (só `adm_master`). Os valores são **estimados**: uso medido x preço informado. A cobrança real é a do provedor.

## Medição

- `ClienteHttp::enviar()` é o caminho único das chamadas externas. No fim de cada uma ele chama `MedidorApi::registrar()`, que reconhece a API pelo endereço e soma em memória: chamadas, erros, tokens (Gemini e Groq) e segundos de áudio (mínimo de 10 s, como a Groq cobra).
- Páginas gravam no fim da requisição; rotinas gravam a cada 15 s, em conexão própria. Erro na medição nunca derruba a chamada.
- Só números são gravados. Nunca endereço completo, cabeçalho, chave ou conteúdo.
- `MedidorApi::daLoja($id)` diz de qual loja são as próximas chamadas (0 = plataforma).
- Uma API nova aparece sozinha em "Outras", pelo domínio. Para dar nome e forma de cobrança, acrescente em `CustosApi::APIS` e em `MedidorApi::identificar()`.
- Asaas: a tarifa é por pagamento, então a conta usa as faturas pagas em produção (assinaturas e influenciadores). As tarifas de Pix e boleto vêm da consulta já feita pelo programa de influenciadores.
- Meta: só o código de acesso é pago pela plataforma. As mensagens das lojas aparecem na contagem, sem custo, porque a Meta cobra de cada loja. O valor vem da própria Meta quando ela informa (abaixo).

## Custo informado pela Meta

`CustosMeta` consulta `pricing_analytics` de cada conta (a da plataforma e a de cada loja conectada) no vigia, a cada 6 horas, e no botão "Atualizar agora" de `/painel/custos/api/meta`. Grava em `meta_custos` por dia, loja, categoria e tipo de cobrança.

- A chave precisa de `whatsapp_business_management` e de acesso à conta. Sem isso a tela mostra o motivo e segue com a estimativa.
- Cada consulta refaz 35 dias (90 na primeira). Os 2 dias mais novos continuam estimados, porque a Meta ainda pode corrigir.
- Nos dias fechados o valor da Meta substitui a estimativa dos códigos; as chamadas continuam contadas.
- O que a loja paga (loja > 0) aparece à parte e nunca soma no gasto da plataforma. Só entra o número daquela loja.
- Moedas aceitas: real e dólar (convertido pelo câmbio de Preços).

## Envios

Aba `envios`: cada mensagem que saiu pelo WhatsApp oficial, QR Code ou SMS.

- `ClienteHttp` chama `RegistroEnvios::registrar()`. Quem envia informa antes o motivo com `RegistroEnvios::motivo()`; um envio novo precisa fazer o mesmo e ter o texto em `EnviosMensagens::MOTIVOS`.
- O texto da mensagem e o código de acesso nunca são gravados. O telefone aparece escondido na lista e sai da tabela depois de 90 dias; a linha, depois de 13 meses (vigia, às 4h).
- Situação e cobrança do oficial vêm do webhook (`messages`), ligadas pelo hash do código da mensagem. A Meta diz se cobrou, não o valor: ele vem de `meta:codigo`, `meta:mensagem` e `meta:marketing` em Preços.
- Mensagem que a Meta avisa e o sistema não enviou entra como "Enviada fora do sistema".
- Pelo QR Code só se sabe que saiu, não que foi entregue.

## Tabelas

| Tabela | Conteúdo |
| --- | --- |
| `api_uso` | uso por dia, API, recurso (modelo) e loja. A coluna é `loja`, não `id_restaurante`: o histórico fica quando a loja é excluída |
| `mensagens_envios` | uma linha por mensagem enviada (sem o texto) |
| `meta_custos` | custo e quantidade informados pela Meta |
| `api_precos` | preço por item com vigência por mês (`mes <= mês consultado`, vale o mais recente). Mudar um preço não altera meses anteriores |
| `configuracoes` | `api_custos` (limites, liga e desliga), `api_custos_avisos`, `api_custos_desde` |

As respostas em texto do bot trazem o histórico que ainda estava em `bot_mensagens` na migration. O resto conta desde a instalação.

## Limites

`CustosApi::liberada($db, $api, $loja)` responde se a API pode ser usada. Em qualquer falha responde sim. O gasto é relido no máximo a cada 20 s, então pode passar um pouco do limite.

| API parada | O que acontece |
| --- | --- |
| Gemini | o Groq responde |
| Groq | só o Gemini responde |
| Gemini e Groq, ou limite da loja | o bot manda o link do cardápio e chama a equipe |
| Groq (áudio) | o bot pede para escrever |
| Google Rotas | distância em linha reta |

As demais só avisam, porque parar derrubaria pedidos, pagamentos ou login. O e-mail sai em 80% e em 100% (`VigiaWhatsApp`, a cada 10 minutos), uma vez por limite no mês.

## Rotas

`GET /painel/custos` (abas `resumo`, `envios`, `lojas`, `limites`, `precos`), `GET /painel/custos/api/{api}`, `GET /painel/custos/exportar`, `GET /painel/custos/envios/exportar`, `POST /painel/custos/meta/atualizar`, `POST /painel/custos/precos`, `POST /painel/custos/limites`, `POST /painel/custos/lojas/{id}`. Alterações e exportações ficam nos logs de auditoria.
