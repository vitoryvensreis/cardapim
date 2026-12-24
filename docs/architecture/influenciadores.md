# Programa de influenciadores

O restaurante participa se quiser. O influenciador divulga um cupom e ganha comissao por venda concluida e paga. No dia 1 o
restaurante recebe uma fatura no Asaas da plataforma; quando paga, o saldo libera e o adm faz o Pix a mao.

**Regra principal: so se saca o que o restaurante ja pagou.**

## Onde fica

| Parte | Codigo |
| --- | --- |
| Regras gerais, liberacao, simulacao, trava do cupom | `app/Services/Influenciadores/Programa.php` |
| Pedido, aprovacao, proposta, pausa e o cupom ligado | `Parcerias.php` |
| Extrato, ajustes, contestacoes, saldos e conferencia | `Comissoes.php` |
| Fechamento, cobranca, aviso do Asaas, lembretes | `Faturas.php` |
| Pedido de saque e repasse manual | `Saques.php` |
| Cadastro, login, codigos por e-mail, chave Pix | `Conta.php` |
| Site dos parceiros | `routes/parceiros.php`, `ParceirosController`, `app/Views/parceiros`, `css/parceiros.css` |
| Gerente | `/{slug}/gerencia/influenciadores` (cartao em destaque no menu quando liberado) |
| Adm | `/painel/influenciadores` (so `adm_master`; dinheiro pede a senha de novo) |
| Rotina | `bin/influenciadores.php`, a cada 5 minutos (`install-influenciadores-cron.sh`) |

## Regras

- Base da comissao: itens com desconto. Entrega, servico e taxa de pagamento ficam fora. iFood nao participa.
- A comissao usada e a que valia quando o cupom entrou no pedido (`influenciador_valores`).
- Diminuir a comissao ou o teto vira proposta: o cupom para ate o influenciador aceitar. Salvar de novo continua sendo proposta.
- Parceria pausada pelo adm: a loja nao altera nem retoma.
- O cupom da parceria e uma linha normal de `cupons`; a tela Cupons nao deixa editar. `Programa::recusaCupom` confere programa,
  parceria, conta, onde vale, teto do mes e uso proprio a cada uso.
- Fatura menor que R$ 5,00 soma no mes seguinte. Tarifa do Asaas (consultada em `/myAccount/fees`, cache de 12 h) entra na fatura.
- Fatura vencida alem da tolerancia, ou paga e depois estornada, para so o programa daquele restaurante. Pagou, volta sozinho.
- "Manter conectado" do parceiro: 30 dias, tabela `influenciador_sessoes_lembradas`, mesma classe da equipe (`LoginLembrado`).
- Saque: um por mes, saldo inteiro, codigo por e-mail. Trocar a chave Pix segura os saques por 48 horas.
- Restaurante com comissoes no extrato nao pode ser excluido.

## Nao duplicar

Chaves unicas: `(id_pedido, tipo)` nos lancamentos, `(id_restaurante, competencia)` nas faturas e `(id_influenciador, mes_ativo)` nos
saques. Antes de criar a cobranca, procura pela referencia `influenciadores:{id}` no Asaas. O aviso do Asaas so indica qual fatura
conferir: situacao e valor vem sempre da consulta.

## Tabelas

`influenciadores`, `influenciador_programas`, `influenciador_parcerias`, `influenciador_valores`, `influenciador_lancamentos`,
`influenciador_faturas`, `influenciador_saques`. Configuracoes: chaves `influenciadores` e `influenciadores_tarifas` em `configuracoes`.

## Endereco proprio (parceiros.deliveryzim.com.br)

Sem `PARCEIROS_URL`, o site abre em `/parceiros`. Com ele, aquele endereco so tem as rotas dos parceiros e `/parceiros/...` redireciona para la.
Ordem: 1) DNS no Cloudflare (CNAME `parceiros`, nuvem cinza); 2) incluir o nome nos `server_name` do vhost no CloudPanel; 3) emitir um
certificado com **todos** os nomes juntos (docs/deploy/troca-de-dominio.md); 4) conferir o cadeado; 5) `PARCEIROS_URL` no `shared/.env`;
6) nuvem laranja.
