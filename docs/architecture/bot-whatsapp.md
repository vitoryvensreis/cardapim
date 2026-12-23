# Bot do WhatsApp

Atende os clientes da loja no próprio WhatsApp dela: manda o link do cardápio, tira dúvidas, monta a sacola e responde o status do pedido. **Não cria pedido**: a sacola vai num link que abre pronta no cardápio, e quem confirma é o cliente, pelo caminho normal.

## Quem liga

Vem desligado. Só responde com as duas chaves ligadas:

1. **Administração** (`/painel/integracoes/bot`): cadastra as chaves de IA, testa e libera a loja.
2. **Loja** (`/integracoes/whatsapp/bot`): liga, desliga, escreve as informações da loja e os números que o bot não atende.

Desligado, ou com erro ao receber a mensagem, valem as boas-vindas de sempre ([saudacao-whatsapp.md](saudacao-whatsapp.md)).

## Caminho da mensagem

1. O WAHA chama o webhook. `WahaWebhookController` confere segredo, loja e assinatura e chama `BotWhatsApp::receber`, que só grava.
2. `bin/whatsapp-bot.php` (cron, 2 processos separados da fila de avisos) espera 3 s por mais mensagens do mesmo cliente e responde.
3. Cumprimento na primeira mensagem recebe a saudação com o link, sem usar IA. O resto passa por `BotAtendente` e `IaConversa`.

Com o bot ligado, a sessão também avisa as mensagens enviadas pela loja (`message.any`). Se alguém responde pelo celular, o bot sai daquela conversa por 30 minutos.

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

`restaurante_bot` (configuração), `bot_conversas` (sacola e pausa) e `bot_mensagens` (histórico, dúvidas e uso). As conversas são apagadas depois de 90 dias, como diz a Política de Privacidade, e junto com a loja quando ela é excluída.

## Link da sacola

`/{loja}#pedido=ID-QTD[-pPORCAO][-cOPCAO.QTD][-oOBSERVACAO]_...` Vai depois do `#`, então não chega aos logs. `cardapio.js` confere tudo com o cardápio atual e avisa se algum item ficou de fora; o servidor valida de novo no pedido.

## Ainda não faz

Fechar o pedido dentro da conversa (com cadastro do cliente e o limite de 15 pedidos por hora) e ler comprovante de Pix.

Testes: `tests/integration/bot-whatsapp.php` e a seção "Bot do WhatsApp" de `tests/http/avisos.sh`.
