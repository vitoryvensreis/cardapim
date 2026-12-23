# WhatsApp oficial (Meta) das lojas

Cada loja conecta o próprio número na API oficial (Cloud API, Embedded Signup v5) e escolhe se ele cuida dos avisos de pedido, das boas-vindas e do bot. O canal de códigos de acesso da plataforma é outro e não muda.

## Quem liga

Em **Painel → Integrações → WhatsApp oficial — Meta → WhatsApp oficial dos restaurantes** (`configuracoes.meta_restaurantes_piloto`):

| Opção | O que faz |
| --- | --- |
| Ligar a conexão oficial | A loja de testes pode conectar |
| Liberar para todas as lojas | Qualquer loja pode conectar. Só depois do App Review aprovado |
| Aceitar número em uso no WhatsApp Business | A loja mantém o aplicativo do celular (coexistência) |

As duas últimas vêm desligadas. Desligar a conexão impede novas conexões; quem já usa continua, e pode parar ou desconectar.

## Conexão da loja (`/{slug}/gerencia/integracoes/meta`)

- **Número só da API:** autoriza na Meta, registra o PIN, inscreve o webhook.
- **Número do aplicativo:** a Meta devolve só a conta (`waba_id`). O servidor busca o número com `is_on_biz_app`, não registra PIN (já é registrado), inscreve o webhook e chama `smb_app_data`, exigido em até 24 horas. Contatos e histórico não são usados nem guardados: os campos `history` e `smb_app_state_sync` não devem ser assinados.
- **Usar nos avisos e no bot** (`POST .../meta/usar`): cria os modelos que faltam e grava `integracoes` (provedor `whatsapp_oficial`). O WhatsApp por QR Code (provedor `whatsapp`) não muda. **Parar de usar** (`.../meta/parar`) desfaz sem desconectar o número.

O número é único entre as lojas. A mesma conta (WABA) pode ter números de lojas diferentes. Para trocar de número, desconecte antes.

## Junto com o QR Code

A loja pode usar as duas conexões ao mesmo tempo, em **números diferentes**. O mesmo número nas duas é recusado, porque receberia tudo em dobro.

| O quê | Por onde sai | Onde escolher |
| --- | --- | --- |
| Bot | Pelo número em que o cliente escreveu | Bot → Onde o bot atende (`restaurante_bot.canais`: `todos`, `whatsapp`, `whatsapp_oficial`) |
| Boas-vindas | Pelo número que recebeu | - |
| Avisos de pedido | Por um número só | WhatsApp → Por qual número avisar (`restaurante_avisos_whatsapp.canal`, padrão QR Code) |
| Aviso de pedido fechado com o bot | Pela conversa em que foi fechado | - |

Cada número tem sua conversa (`bot_conversas.canal`). Se um cai, o bot segue no outro; os avisos esperam o número escolhido voltar. Um número da loja escrevendo para o outro não aciona o bot. A administração liga e desliga cada conexão por loja em `/painel/restaurantes/{id}` (`whatsapp_qr` e `whatsapp_oficial`).

## Mensagens

`MetaWebhookController` confere a assinatura e chama `WhatsAppOficial::receber`. `MetaEvento` converte a mensagem para o formato do WAHA, e daí em diante é o mesmo caminho: `BotWhatsApp::receber` e, sem bot, `SaudacaoWhatsApp`. O envio sai por `MetaOficialApi`, que segue o contrato `ConversaWhatsApp`.

- `smb_message_echoes`: alguém respondeu pelo celular, e o bot sai da conversa por 30 minutos.
- Cliente com nome de usuário pode vir sem telefone, só com o id da Meta. O bot responde pelo id; a janela e os avisos dependem do telefone.
- `account_update`: `PARTNER_REMOVED`, `ACCOUNT_OFFBOARDED` e `ACCOUNT_DELETED` geram alerta na loja; `ACCOUNT_RECONNECTED` tira.

## Regra das 24 horas

Texto livre só vale até 24 horas depois da última mensagem do cliente (`meta_janelas`, apagada após 2 dias). Dentro delas o aviso sai com o texto de sempre. Fora, sai o modelo `deliveryzim_v1_{evento}` (utilidade, pt_BR), que precisa estar aprovado na conta da loja. Os textos ficam em `WhatsAppOficial::MODELOS`; para mudar um texto, mude a versão do prefixo. O custo é cobrado pela Meta na conta da loja.

## Autorização

`WhatsAppOficial::manter` roda no vigia (a cada minuto) e confere cada autorização uma vez por dia (`debug_token`). Faltando 15 dias, renova (`fb_exchange_token`) e só troca se a Meta deu mais prazo. Faltando 7 dias sem conseguir, avisa na tela sem parar. Vencida ou retirada, marca `erro` e o alerta aparece na visão geral. Autorização sem prazo é aceita e não precisa renovar.

## Campos do webhook no aplicativo da Meta

`messages`, `account_update` e, para número do aplicativo, `smb_message_echoes`.

## Banco e testes

Migration aditiva `20261224100000_meta_oficial_lojas.php` (troca o índice único de `waba_id` por um comum). Migration `20261224110000_dois_whatsapps.php`: conexão em cada conversa, aviso e boas-vindas. Verificação: `database/verify-meta-restaurantes.php --verify`. Testes: `tests/integration/whatsapp-oficial.php`, `tests/integration/meta-restaurantes.php`, `tests/unit/meta-restaurante.php`.
