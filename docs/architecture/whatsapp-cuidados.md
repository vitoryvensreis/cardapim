# Cuidados para o WhatsApp da loja não ser bloqueado

Pelo QR Code o risco nunca é zero: o WhatsApp não autoriza automação fora da API oficial. O sistema reduz o que mais causa bloqueio, que é mensagem que o cliente não quer.

| Cuidado | Como funciona |
| --- | --- |
| Sair | O cliente responde PARAR (a mensagem inteira) e não recebe mais avisos, boas-vindas nem bot dessa loja, nos dois números. VOLTAR desfaz. `SaidaWhatsApp`, tabela `whatsapp_saidas` |
| Autorização | A tela de finalizar avisa que os avisos do pedido vão pelo WhatsApp, e o aviso "recebido" ensina a sair |
| Menos mensagens | Loja nova começa com recebido, agendado, pronto (só retirada), saiu para entrega e cancelado. Lojas que já existiam mantêm o que tinham |
| Ritmo | QR Code: 5 segundos entre avisos e até 300 por hora por loja. O resto espera na fila, sem gastar tentativa. Só com os workers da fila rodando |
| Freio | 5 avisos seguidos com falha pausam os envios daquele número por 30 minutos e avisam na visão geral e na tela do WhatsApp. Volta sozinho |

`pedido_avisos.canal` guarda por qual número cada aviso saiu; o ritmo e o freio são por número. A equipe pode continuar conversando à mão com quem pediu para parar.

O bot já tem limites próprios ([bot-whatsapp.md](bot-whatsapp.md)): só responde quem escreveu, até 30 respostas por hora por contato e 1.500 por dia por loja.

Migration `20261224120000_whatsapp_antibloqueio.php`. Verificação: `database/verify-avisos.php --verify`. Teste: `tests/integration/whatsapp-cuidados.php`.
