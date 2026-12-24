# Bot do WhatsApp

Atende os clientes da loja no próprio WhatsApp dela: manda o link do cardápio, tira dúvidas, monta a sacola, **fecha o pedido na conversa** e responde o status. Se algo falhar no fechamento, manda o link com a sacola pronta.

## Quem liga

Vem desligado. Só responde com as duas chaves ligadas:

1. **Administração** (`/painel/integracoes/bot`): cadastra as chaves de IA, testa e libera a loja.
2. **Loja** (`/integracoes/whatsapp/bot`): liga, desliga, escreve as informações da loja e os números que o bot não atende.

Com o QR Code e o [oficial](whatsapp-oficial.md) conectados, a loja escolhe se o bot atende nos dois números ou em um só.

Desligado, ou com erro ao receber a mensagem, valem as boas-vindas de sempre ([saudacao-whatsapp.md](saudacao-whatsapp.md)).

## Caminho da mensagem

1. O WAHA chama o webhook. `WahaWebhookController` confere segredo, loja e assinatura e chama `BotWhatsApp::receber`, que só grava. No [WhatsApp oficial](whatsapp-oficial.md), quem chama é o webhook da Meta.
2. `bin/whatsapp-bot.php` (cron, 2 processos separados da fila de avisos) espera o tempo sorteado para aquela mensagem, marca como vista, mostra "digitando" e responde.
3. Cumprimento na primeira mensagem recebe a saudação com o link, sem usar IA. O resto passa por `BotAtendente` e `IaConversa`.

Com o bot ligado, a sessão também avisa as mensagens enviadas pela loja (`message.any`). Se alguém responde pelo celular, o bot sai daquela conversa por 30 minutos.

## Tempo para ver e responder

A loja escolhe o máximo (`espera_max`: na hora, 30 s, 1, 2 ou 3 minutos; padrão 3). A primeira mensagem espera um tempo variável até esse máximo. Com a conversa em andamento (o bot respondeu há menos de 10 minutos), varia de poucos segundos até 25 s, porque um pedido leva várias mensagens. O prazo conta da primeira mensagem sem resposta: escrever de novo não estica a espera.

Ao responder, a IA recebe só a conversa do dia (no máximo 20 mensagens). Logo depois da meia-noite entram também as últimas 2 horas, para não cortar um pedido no meio.

## Loja fechada

Fora do horário do Perfil (ou em data de fechamento), o cliente recebe **uma** mensagem com a próxima abertura. Depois o bot fica em silêncio, sem visualizar e sem usar IA, até a loja abrir. Cada período fechado tem o seu aviso (`bot_mensagens.modelo = 'fechado'`). Loja sem horário cadastrado conta como aberta.

## Fechamento do pedido

1. A IA pergunta o que falta: entrega ou retirada, endereço, pagamento, troco e nome (só para quem não tem cadastro).
2. `fechar_pedido` confere tudo com `CriarPedido` em **simulação** (sem gravar): preço, estoque, horário, área, taxa, pedido mínimo e desconto. O **sistema** escreve o resumo e termina com "Posso confirmar o pedido?". O resumo fica em `bot_conversas.fechamento`.
3. `confirmar_pedido` só cria se: a última mensagem do bot tem essa pergunta, a resposta é um sim claro (`BotAtendente::aceitou`), o resumo tem até 30 minutos e o total continua igual. Se não, mostra o resumo de novo ou volta para a conversa. Um sim simples é confirmado pelo sistema, sem passar pela IA.
4. O pedido nasce pelo mesmo `CriarPedido` do cardápio, com origem `whatsapp`: toca, aparece no caixa, vai para a cozinha e baixa estoque. A chave do resumo impede pedido repetido.

O cadastro usa o número da conversa e só é criado junto com o pedido. O endereço anterior sugerido é o usado **naquela loja**, nunca o do cadastro global.

**Vai para o link:** mais de 15 pedidos do bot na hora (por loja), contato sem número identificado, erro ao gravar e IA fora do ar. 

**Pix pelo Asaas:** depois do "sim", o sistema pede o CPF (se o cadastro não tiver), cria o pedido em `aguardando_pagamento` e manda três mensagens: passo a passo, QR Code em imagem e o código copia e cola sozinho. O CPF é lido pelo PHP: não vai para a IA e é trocado por `[CPF]` na conversa guardada. `reenviar_pix` manda de novo enquanto o prazo (60 min) valer. Pix confirmado ou vencido: o cliente recebe o aviso no WhatsApp. Imagem: `POST /api/sendImage` no WAHA e `/{phone_id}/media` na Meta.

**Tipos de produto:** simples, tamanhos e complementos (com ou sem quantidade), Meio a Meio (as 3 regras de preço, com borda), combo com escolhas e produto por peso. Encomenda agendada continua só no cardápio.

**Aceite:** só confirma se a mensagem inteira for um "sim" (`BotAtendente::aceitou`). Qualquer palavra a mais volta para a conversa.

Com Pix pela chave, a confirmação leva a chave e pede o comprovante na conversa.

O aviso "Pedido recebido" não sai para esses pedidos, porque a confirmação do bot já traz número, total e link.

## O que protege a loja

- Produto, preço, disponibilidade, taxa e status vêm do banco, por ferramentas. Resposta com valor que as ferramentas não deram, ou que diz que o pedido foi enviado, é recusada.
- A IA nunca escreve endereço de site: usa marcas que o PHP troca pelos links.
- O status só considera pedidos do número que está na conversa e da própria loja.
- A resposta é gravada antes do envio: um envio incerto não se repete.
- Limites: 30 respostas por contato por hora e 1.500 por loja por dia.
- IA fora do ar: o cliente recebe o link, o caixa é avisado e o bot sai da conversa.

## IA

Gemini primeiro e Groq de reserva, pela chamada compatível com OpenAI. Chaves cifradas em `configuracoes` (`bot_ia_global`); modelos editáveis no painel. Os testes trocam o endereço por `BOT_IA_URL_GEMINI` e `BOT_IA_URL_GROQ`.

## Dados

`restaurante_bot` (configuração), `bot_conversas` (sacola, resumo a confirmar e pausa) e `bot_mensagens` (histórico, dúvidas e uso). As conversas são apagadas depois de 90 dias, como diz a Política de Privacidade, e junto com a loja quando ela é excluída.

## Link da sacola

`/{loja}#pedido=ID-QTD[-pPORCAO][-cOPCAO.QTD][-oOBSERVACAO]_...` Vai depois do `#`, então não chega aos logs. `cardapio.js` confere tudo com o cardápio atual e avisa se algum item ficou de fora; o servidor valida de novo no pedido.

## Áudio

1. O webhook grava só a **referência** do áudio em `bot_mensagens.audio` (nunca o arquivo) e a mensagem entra como `[áudio]`.
2. O worker transcreve logo que chega, antes da hora de responder: no WAHA o arquivo dura 3 minutos (`WHATSAPP_FILES_LIFETIME`, padrão 180 s; não colocar 0).
3. `IaConversa::transcrever` manda para a Groq (`whisper-large-v3`; se falhar, `whisper-large-v3-turbo`), em português e com os nomes do cardápio como vocabulário. Exige a chave da Groq em Painel > Integrações > Bot.
4. O texto entra no lugar de `[áudio]` com `modelo = 'audio'`; a IA é avisada de que pode ter erro e repete o que entendeu.
5. O áudio só passa pela memória. Na Meta é apagado na hora (`DELETE /{media_id}`); no WAHA não há esse comando e o servidor apaga sozinho.

Não transcreveu (barulho, silêncio, mais de 2 minutos, mais de 30 áudios por hora no contato, Groq fora do ar ou `ouvir_audio` desligado): o bot pede para escrever. CPF falado nunca é usado: o bot pede para digitar.

## Ainda não faz

Ler comprovante de Pix, alterar ou cancelar pedido já feito e fechar encomenda agendada.

Testes: `tests/integration/bot-whatsapp.php`, `tests/integration/bot-produtos-pix.php`, `tests/integration/bot-audio.php` e a seção "Bot do WhatsApp" de `tests/http/avisos.sh`.
