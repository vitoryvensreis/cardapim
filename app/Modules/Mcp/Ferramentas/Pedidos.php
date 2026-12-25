<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\PedidoRepository;
use Cardapim\Services\Agendamentos\Calendario;
use Cardapim\Services\Caixa\DeliveryService;
use Cardapim\Services\Cozinha\PainelCozinha;
use Cardapim\Services\Impressao\FilaImpressao;
use Cardapim\Services\Pedidos\NumeroDoDia;
use Cardapim\Services\Pedidos\TrocarFormaPagamento;
use Cardapim\Shared\Numero;

/** Pedidos de entrega e retirada (link proprio e iFood), cozinha e encomendas. */
final class Pedidos extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('pedidos_consultar', 'Ver pedidos', 'Pedidos de entrega e retirada em andamento e os últimos terminados. Use pedido_ver com o id para os detalhes. Para períodos passados, use vendas_relatorio.', [],
                static function (Contexto $c): array {
                    $s = self::servico($c);
                    $linha = static fn (array $p): array => ['id' => (int) $p['id'], 'numero' => (int) $p['numero'], 'cliente' => self::primeiroNome($p['cliente_nome']), 'total' => self::valor($p['total'])]
                        + self::campos($p, 'tipo status pagamento_status forma_pagamento entrega_bairro criado_em agendado_para origem ifood_display_id entregador concluido_em cancelado_em');
                    return ['em_andamento' => array_map($linha, $s->fila()), 'ultimos_terminados' => array_map($linha, $s->recentes(30)), 'entregadores' => $s->entregadores()];
                }),
            new Ferramenta('pedido_ver', 'Ver um pedido', 'Itens, valores, pagamento e andamento de um pedido. Telefone e endereço só aparecem enquanto o pedido está aberto.', ['id' => self::id('Id do pedido.')],
                static function (Contexto $c, array $a): array {
                    $d = self::achar(self::servico($c)->detalhes($a['id']), 'Pedido');
                    $p = $d['pedido'];
                    $aberto = !in_array($p['status'], ['concluido', 'cancelado'], true);
                    return ['id' => (int) $p['id'], 'numero' => NumeroDoDia::de($p), 'cliente' => $aberto ? $p['cliente_nome'] : self::primeiroNome($p['cliente_nome'])]
                        + self::campos($p, 'tipo origem status forma_pagamento pagamento_status observacao ifood_display_id criado_em agendado_para despachado_em concluido_em cancelado_em motivo_cancelamento')
                        + ['subtotal' => self::valor($p['subtotal']), 'taxa_entrega' => self::valor($p['taxa_entrega']), 'desconto' => self::valor($p['desconto']), 'taxa_pagamento' => self::valor($p['taxa_pagamento'] ?? 0),
                            'total' => self::valor($p['total']), 'troco_para' => self::valor($p['troco_para']), 'entrega_bairro' => $p['entrega_bairro']]
                        + ($aberto ? self::campos($p, 'cliente_whatsapp entrega_logradouro entrega_numero entrega_complemento entrega_cidade entrega_referencia') : [])
                        + ['itens' => array_map(static fn (array $i): array => self::campos($i, 'nome quantidade unidade observacao complementos_texto') + ['total' => self::valor($i['total'])], $d['itens']),
                            'andamento' => array_map(static fn (array $e): array => self::campos($e, 'status descricao criado_em'), $d['eventos']), 'entregador' => is_array($d['entregador']) ? ($d['entregador']['nome'] ?? null) : null];
                }, contato: true),
            new Ferramenta('cozinha_consultar', 'Ver a cozinha', 'O que a cozinha tem para preparar agora.', [], static fn (Contexto $c): array => (new PainelCozinha($c->db, $c->loja))->painel()),
            new Ferramenta('agenda_consultar', 'Ver encomendas agendadas', 'Encomendas confirmadas por dia, semana ou mês.', ['vista' => self::opcao('Padrão: semana.', ['dia', 'semana', 'mes']), 'data' => self::data('Um dia dentro do período (padrão hoje).')],
                static function (Contexto $c, array $a): array {
                    $d = (new Calendario($c->db))->dados($c->loja, $a['vista'] ?? 'semana', $a['data'] ?? date('Y-m-d'));
                    $dias = [];
                    foreach ($d['agenda'] as $dia => $pedidos) {
                        $dias[$dia] = array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'numero' => $p['numero'], 'cliente' => self::primeiroNome($p['cliente_nome']), 'total' => self::valor($p['total'] ?? null)] + self::campos($p, 'agendado_para tipo status pagamento_status'), $pedidos);
                    }
                    return ['de' => $d['inicio']->format('Y-m-d'), 'dias' => $dias];
                }),
            new Ferramenta('pedido_avancar', 'Andar com o pedido', 'aceitar = começa o preparo; pronto = avisa que ficou pronto; liberar_agendamento = manda a encomenda para o preparo; despachar = sai com o entregador; concluir = entregue. O cliente é avisado como no painel.', [
                'id' => self::id('Pedido.'), 'acao' => self::opcao('O que fazer.', ['aceitar', 'pronto', 'liberar_agendamento', 'despachar', 'concluir'], true), 'id_entregador' => self::id('Obrigatório em despachar (veja pedidos_consultar).', false),
            ], static function (Contexto $c, array $a) {
                $s = self::servico($c);
                return match ($a['acao']) {
                    'despachar' => $s->despachar($a['id'], $a['id_entregador'] ?? 0),
                    'concluir' => $s->concluir($a['id']),
                    default => $s->avancar($a['id'], str_replace('_', '-', $a['acao'])),
                };
            }, true, static fn (Contexto $c, array $a): ?string => $a['acao'] !== 'concluir' ? null : 'Concluir ' . self::resumo($c, $a['id']) . '. Se for receber na entrega, o valor entra no caixa.'),
            new Ferramenta('pedido_voltar', 'Voltar uma etapa', 'Volta o pedido para a etapa anterior.', ['id' => self::id('Pedido.'), 'motivo' => self::texto('Motivo.', true, 140)],
                static fn (Contexto $c, array $a) => self::servico($c)->voltar($a['id'], $a['motivo']), true, static fn (Contexto $c, array $a): string => 'Voltar uma etapa em ' . self::resumo($c, $a['id']) . '. Motivo: ' . $a['motivo']),
            new Ferramenta('pedido_motivos_cancelamento', 'Motivos de cancelamento do iFood', 'Para pedido do iFood, traz os códigos aceitos para cancelar.', ['id' => self::id('Pedido.')],
                static fn (Contexto $c, array $a): array => self::servico($c)->motivosCancelamentoIfood($a['id'])),
            new Ferramenta('pedido_cancelar', 'Cancelar pedido', 'Cancela o pedido e devolve o estoque. O cliente vê o motivo. Pedido do iFood exige codigo_ifood (pedido_motivos_cancelamento).', [
                'id' => self::id('Pedido.'), 'motivo' => self::texto('Motivo que o cliente vai ver.', true, 140), 'codigo_ifood' => self::texto('Código do motivo no iFood.', false, 20),
            ], static fn (Contexto $c, array $a) => self::servico($c)->cancelar($a['id'], $a['motivo'], $a['codigo_ifood'] ?? ''), true,
                static fn (Contexto $c, array $a): string => 'CANCELAR ' . self::resumo($c, $a['id']) . '. Motivo que o cliente vê: ' . $a['motivo'], destroi: true),
            new Ferramenta('pedido_confirmar_pix', 'Confirmar Pix recebido', 'Marca como pago um Pix pela chave, depois que o gerente conferiu o dinheiro na conta.', ['id' => self::id('Pedido.')],
                static fn (Contexto $c, array $a) => self::servico($c)->confirmarPix($a['id']), true, static fn (Contexto $c, array $a): string => 'Marcar como PAGO por Pix: ' . self::resumo($c, $a['id']) . '. Confirme antes que o dinheiro caiu na conta.'),
            new Ferramenta('pedido_trocar_pagamento', 'Trocar forma de pagamento', 'Muda como o cliente vai pagar na entrega.', [
                'id' => self::id('Pedido.'), 'forma' => self::opcao('Nova forma.', array_keys(TrocarFormaPagamento::FORMAS), true), 'troco_para' => self::reais('Em dinheiro: troco para quanto.'),
            ], static fn (Contexto $c, array $a) => (new TrocarFormaPagamento($c->db, $c->loja, $c->usuario))->trocar($a['id'], $a['forma'], (string) self::opcaoForma($c, $a)['taxa'], self::campoReais($a['troco_para'] ?? null)),
                true, static function (Contexto $c, array $a): string {
                    $o = self::opcaoForma($c, $a);
                    return 'Trocar para ' . $o['rotulo'] . ' em ' . self::resumo($c, $a['id']) . '. Novo total: ' . self::brl(self::deCentavos($o['total'])) . ($o['taxa'] > 0 ? ' (taxa de ' . self::brl(self::deCentavos($o['taxa'])) . ')' : '') . '.';
                }),
            new Ferramenta('pedido_imprimir', 'Imprimir pedido', 'Manda o pedido completo para a impressora da loja.', ['id' => self::id('Pedido.')],
                static fn (Contexto $c, array $a) => (new FilaImpressao($c->db, $c->loja, $c->nomeLoja, $c->usuario))->pedido($a['id']), true),
        ];
    }

    private static function servico(Contexto $c): DeliveryService
    {
        return new DeliveryService($c->db, $c->loja, $c->usuario);
    }

    private static function resumo(Contexto $c, int $id): string
    {
        $p = self::achar((new PedidoRepository($c->db))->buscar($c->loja, $id), 'Pedido');
        return 'pedido #' . NumeroDoDia::de($p) . ' de ' . (self::primeiroNome($p['cliente_nome']) ?? 'cliente') . ', ' . Numero::reais((string) $p['total']) . ', situação ' . $p['status'];
    }

    /** @return array{taxa:int,total:int,rotulo:string} */
    private static function opcaoForma(Contexto $c, array $a): array
    {
        $p = self::achar((new PedidoRepository($c->db))->buscar($c->loja, $a['id']), 'Pedido');
        $bloqueio = TrocarFormaPagamento::motivoBloqueio($p);
        if ($bloqueio !== null) {
            throw new ErroFerramenta($bloqueio);
        }
        foreach ((new TrocarFormaPagamento($c->db, $c->loja, $c->usuario))->opcoes($p)['opcoes'] as $o) {
            if ($o['forma'] === $a['forma']) {
                return $o;
            }
        }
        throw new ErroFerramenta('Forma de pagamento indisponível.');
    }
}
