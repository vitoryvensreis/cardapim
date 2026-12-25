<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Services\Caixa\ComandaService;
use Cardapim\Services\Caixa\HistoricoComandas;
use Cardapim\Services\Caixa\MesaService;
use Cardapim\Services\Impressao\FilaImpressao;
use Cardapim\Services\Pedidos\TaxaPagamento;

/** Mesas, comandas e balcao. */
final class Mesas extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('mesas_consultar', 'Ver mesas', 'Mesas livres e ocupadas, comandas abertas de cada uma e comandas de balcão.', [], static function (Contexto $c): array {
                $s = self::comandas($c);
                return ['mesas' => array_map(static function (array $m) use ($s): array {
                    $abertas = (int) $m['comandas'] > 0 ? $s->comandasDaMesa((int) $m['id']) : [];
                    return ['id' => (int) $m['id'], 'numero' => (int) $m['numero'], 'nome' => MesaService::rotulo($m), 'lugares' => $m['lugares'], 'ativa' => (int) $m['ativo'] === 1, 'ocupada' => $abertas !== [],
                        'total' => self::valor($m['comanda_total']), 'comandas' => array_map(static fn (array $x): array => self::campos($x, 'id numero nome comanda_nome total criado_em'), $abertas)];
                }, (new MesaService($c->db, $c->loja, $c->usuario))->listar()),
                    'balcao' => array_map(static fn (array $b): array => ['id' => (int) $b['id'], 'numero' => $b['numero'], 'nome' => $b['cliente_nome'], 'total' => self::valor($b['total']), 'aberta_em' => $b['criado_em']], $s->balcoesAbertos())];
            }),
            new Ferramenta('comanda_ver', 'Ver uma comanda', 'Itens, valores, pagamentos e quanto falta.', ['id' => self::id('Comanda.')], static function (Contexto $c, array $a): array {
                $d = self::achar(self::comandas($c)->detalhes($a['id']), 'Comanda');
                return ['id' => $a['id'], 'mesa' => $d['rotulo'], 'nome' => $d['nome'], 'aberta' => $d['aberta'], 'observacao' => $d['pedido']['observacao'] ?? null]
                    + array_map([self::class, 'deCentavos'], self::campos($d, 'subtotal servico desconto total pago restante taxa_pagamento')) + ['cupom' => $d['cupom'],
                    'itens' => array_map(static fn (array $i): array => self::campos($i, 'id nome quantidade unidade observacao complementos_texto combo_nome cancelado_em motivo_cancelamento autor criado_em') + ['total' => self::valor($i['total'])], $d['itens']),
                    'pagamentos' => array_map(static fn (array $p): array => self::campos($p, 'id forma criado_em') + ['valor' => self::valor($p['valor'] ?? null)], $d['pagamentos'])];
            }),
            new Ferramenta('comandas_historico', 'Histórico de comandas', 'Comandas de mesa e balcão de hoje, da semana ou do mês.', ['periodo' => self::opcao('Padrão: hoje.', ['hoje', 'semana', 'mes']), 'situacao' => self::opcao('Padrão: todas.', ['todas', 'abertas', 'fechadas', 'canceladas'])],
                static function (Contexto $c, array $a): array {
                    $h = (new HistoricoComandas($c->db, $c->loja))->listar($a['periodo'] ?? 'hoje', $a['situacao'] ?? 'todas');
                    return ['resumo' => ['vendido' => self::deCentavos($h['resumo']['vendido'])] + $h['resumo'], 'lista_cortada' => $h['limitado'],
                        'comandas' => array_map(static fn (array $x): array => self::campos($x, 'id numero tipo status criado_em concluido_em cancelado_em comanda_nome itens aberta_por fechada_por rotulo') + ['total' => self::valor($x['total'])], $h['comandas'])];
                }),
            new Ferramenta('comanda_abrir', 'Abrir comanda', 'Abre comanda numa mesa (id_mesa) ou no balcão (sem id_mesa). Em mesa já ocupada, com nome, abre mais uma comanda.', ['id_mesa' => self::id('Mesa.', false), 'nome' => self::texto('Nome da comanda ou do cliente.', false, 40)],
                static function (Contexto $c, array $a) {
                    $s = self::comandas($c);
                    if (!isset($a['id_mesa'])) {
                        return $s->abrirBalcao($a['nome'] ?? '');
                    }
                    if ($s->comandasDaMesa($a['id_mesa']) !== [] && isset($a['nome'])) {
                        return $s->novaComanda($a['id_mesa'], $a['nome']);
                    }
                    $r = $s->abrirMesa($a['id_mesa']);
                    if ($r->ok && $r->id !== null && isset($a['nome'])) {
                        $nome = $s->renomear($r->id, $a['nome']);
                        return $nome->ok ? $r : $nome;
                    }
                    return $r;
                }, true),
            new Ferramenta('comanda_lancar', 'Lançar itens', 'Lança produtos numa comanda aberta e baixa o estoque. Produto com escolhas obrigatórias (pizza, combo): veja "escolhas" em cardapio_produto_ver.', [
                'id' => self::id('Comanda.'), 'imprimir' => self::sim('Mandar os itens para a produção (padrão true, se a loja usa impressão por produto).'),
                'itens' => self::itens('Itens.', self::objeto(['id_produto' => self::id('Produto.'), 'quantidade' => self::numero('Unidades, ou peso/litros no produto vendido assim.', 0.001, 99, true), 'observacao' => self::texto('Ex.: sem cebola.', false, 140),
                    'escolhas' => self::itens('Opções escolhidas.', self::objeto(['id_opcao' => self::id('Opção.'), 'quantidade' => self::inteiro('Padrão 1.', 1, 30)]), 40, false)]), 30),
            ], static function (Contexto $c, array $a): array {
                $s = self::comandas($c);
                $saida = [];
                foreach ($a['itens'] as $i) {
                    $escolhas = [];
                    foreach ($i['escolhas'] ?? [] as $e) {
                        $escolhas[$e['id_opcao']] = $e['quantidade'] ?? 1;
                    }
                    $r = $s->lancar($a['id'], $i['id_produto'], self::campoQtd($i['quantidade']), $i['observacao'] ?? '', $escolhas);
                    $saida[] = ['id' => $i['id_produto'], 'ok' => $r->ok, 'mensagem' => $r->mensagem];
                }
                if (($a['imprimir'] ?? true) && array_filter(array_column($saida, 'ok')) !== []) {
                    try {
                        self::impressao($c)->aoLancar($a['id']);
                    } catch (\Throwable $erro) {
                        error_log('[Cardapim] MCP: impressao dos itens: ' . get_class($erro)); // o lancamento ja vale
                    }
                }
                return Cardapio::placar($saida);
            }, true, static function (Contexto $c, array $a): ?array {
                $repo = new \Cardapim\Repositories\Estoque\ProdutoRepository($c->db);
                $linhas = array_map(static fn (array $i): string => self::campoQtd($i['quantidade']) . ' x ' . self::achar($repo->buscar($c->loja, $i['id_produto']), 'Produto ' . $i['id_produto'])['nome'], $a['itens']);
                return count($linhas) > 5 ? ['comanda' => self::resumo($c, $a['id']), 'itens' => $linhas] : null;
            }),
            new Ferramenta('comanda_cancelar_item', 'Cancelar item', 'Tira um item da comanda e devolve o estoque.', ['id' => self::id('Comanda.'), 'id_item' => self::id('Item (comanda_ver).'), 'motivo' => self::texto('Motivo.', true, 140)],
                static fn (Contexto $c, array $a) => self::comandas($c)->cancelarItem($a['id'], $a['id_item'], $a['motivo']), true, static function (Contexto $c, array $a): string {
                    foreach (self::achar(self::comandas($c)->detalhes($a['id']), 'Comanda')['itens'] as $i) {
                        if ((int) $i['id'] === $a['id_item']) {
                            return 'Cancelar ' . $i['nome'] . ' (' . self::brl($i['total']) . ') da ' . self::resumo($c, $a['id']) . ($i['combo_nome'] !== null ? '. O combo inteiro sai' : '') . '. Motivo: ' . $a['motivo'];
                        }
                    }
                    throw new ErroFerramenta('Item não encontrado nesta comanda.');
                }, destroi: true),
            new Ferramenta('comanda_editar', 'Nome, observação ou mesa da comanda', 'Muda o nome ou a observação, ou transfere para outra mesa.', ['id' => self::id('Comanda.'), 'nome' => self::texto('Nome.', false, 40), 'observacao' => self::texto('Observação.', false, 200), 'transferir_para_mesa' => self::id('Mesa de destino.', false)],
                static function (Contexto $c, array $a): array {
                    $s = self::comandas($c);
                    $r = array_filter([
                        isset($a['nome']) ? $s->renomear($a['id'], $a['nome']) : null,
                        isset($a['observacao']) ? $s->observar($a['id'], $a['observacao']) : null,
                        isset($a['transferir_para_mesa']) ? $s->transferir($a['id'], $a['transferir_para_mesa']) : null,
                    ]);
                    return Cardapio::placar(array_values(array_map(static fn ($x): array => ['id' => $a['id'], 'ok' => $x->ok, 'mensagem' => $x->mensagem], $r))) ?: throw new ErroFerramenta('Nada para mudar.');
                }, true, static fn (Contexto $c, array $a): ?string => isset($a['transferir_para_mesa']) ? 'Transferir a ' . self::resumo($c, $a['id']) . ' para a ' . self::mesa($c, $a['transferir_para_mesa']) . '.' : null),
            new Ferramenta('comanda_ajustar', 'Desconto, taxa de serviço e cupom', 'Desconto em reais (0 tira), taxa de serviço, número de pessoas ou cupom. O que não vier fica como está.', ['id' => self::id('Comanda.'), 'desconto' => self::reais('Desconto total.'), 'motivo' => self::texto('Motivo do desconto.', false, 140), 'servico' => self::sim('Cobrar taxa de serviço.'), 'pessoas' => self::inteiro('Para dividir a conta.', 1, 99), 'cupom' => self::texto('Código para aplicar; vazio tira o cupom.', false, 40)],
                static function (Contexto $c, array $a) {
                    $s = self::comandas($c);
                    if (isset($a['cupom'])) {
                        if (count($a) > 2) {
                            throw new ErroFerramenta('Aplique o cupom numa chamada separada dos outros ajustes.');
                        }
                        return $a['cupom'] === '' ? $s->removerCupom($a['id']) : $s->aplicarCupom($a['id'], $a['cupom']);
                    }
                    $p = self::achar($s->detalhes($a['id']), 'Comanda')['pedido'];
                    return $s->ajustar($a['id'], $a['servico'] ?? (float) $p['servico_percentual'] > 0, isset($a['desconto']) ? self::campoReais($a['desconto']) : \Cardapim\Shared\Numero::dinheiroCampo((string) $p['desconto']), $a['motivo'] ?? (string) $p['motivo_desconto'], (string) ($a['pessoas'] ?? $p['pessoas'] ?? ''));
                }, true, static fn (Contexto $c, array $a): string => 'Na ' . self::resumo($c, $a['id']) . ': ' . implode('; ', array_filter([isset($a['desconto']) ? 'desconto de ' . self::brl($a['desconto']) . (isset($a['motivo']) ? ' (' . $a['motivo'] . ')' : '') : null,
                    isset($a['servico']) ? ($a['servico'] ? 'cobrar' : 'não cobrar') . ' taxa de serviço' : null, isset($a['pessoas']) ? $a['pessoas'] . ' pessoas' : null, isset($a['cupom']) ? ($a['cupom'] === '' ? 'tirar o cupom' : 'cupom ' . $a['cupom']) : null])) . '.'),
            new Ferramenta('comanda_receber', 'Registrar pagamento', 'Registra um pagamento JÁ recebido (não cobra o cliente). Ao completar o total, a comanda fecha. Precisa do caixa aberto.', [
                'id' => self::id('Comanda.'), 'forma' => self::opcao('Como pagou.', ['dinheiro', 'debito', 'credito', 'pix'], true), 'valor' => self::reais('Valor pago (padrão: tudo que falta).'), 'recebido' => self::reais('Em dinheiro: quanto o cliente entregou, para o troco.'),
            ], static function (Contexto $c, array $a) {
                [$valor, $taxa] = self::cobranca($c, $a);
                return self::comandas($c)->pagar($a['id'], $a['forma'], self::campoReais($valor / 100), self::campoReais($a['recebido'] ?? null), (string) $taxa);
            }, true, static function (Contexto $c, array $a): string {
                [$valor, $taxa] = self::cobranca($c, $a);
                return 'Registrar ' . self::brl($valor / 100) . ' em ' . $a['forma'] . ($taxa > 0 ? ' mais taxa de ' . self::brl($taxa / 100) . ' (cobrar ' . self::brl(($valor + $taxa) / 100) . ')' : '') . ' na ' . self::resumo($c, $a['id']) . '.';
            }),
            new Ferramenta('comanda_tirar_pagamento', 'Desfazer pagamento', 'Tira um pagamento lançado errado numa comanda ainda aberta.', ['id' => self::id('Comanda.'), 'id_pagamento' => self::id('Pagamento (comanda_ver).')],
                static fn (Contexto $c, array $a) => self::comandas($c)->removerPagamento($a['id'], $a['id_pagamento']), true, static fn (Contexto $c, array $a): string => 'Tirar o pagamento ' . $a['id_pagamento'] . ' da ' . self::resumo($c, $a['id']) . '.', destroi: true),
            new Ferramenta('comanda_cancelar', 'Cancelar comanda', 'Cancela a comanda inteira e devolve o estoque.', ['id' => self::id('Comanda.'), 'motivo' => self::texto('Motivo.', true, 140)],
                static fn (Contexto $c, array $a) => self::comandas($c)->cancelar($a['id'], $a['motivo']), true, static fn (Contexto $c, array $a): string => 'CANCELAR a ' . self::resumo($c, $a['id']) . '. Motivo: ' . $a['motivo'], destroi: true),
            new Ferramenta('comanda_imprimir', 'Imprimir comanda', 'Imprime a conta ou só os itens novos.', ['id' => self::id('Comanda.'), 'modo' => self::opcao('Padrão: conta.', ['conta', 'itens_novos'])],
                static fn (Contexto $c, array $a) => self::impressao($c)->comanda($a['id'], $a['modo'] ?? 'conta'), true),
            new Ferramenta('mesa_salvar', 'Cadastrar ou editar mesa', 'Sem id cria uma mesa; com id muda o que vier.', ['id' => self::id('Mesa.', false), 'numero' => self::inteiro('Número.', 1, 9999), 'apelido' => self::texto('Ex.: Varanda.', false, 40), 'lugares' => self::inteiro('Lugares.', 1, 99)],
                static function (Contexto $c, array $a) {
                    $s = new MesaService($c->db, $c->loja, $c->usuario);
                    $m = isset($a['id']) ? self::linhaMesa($c, $a['id']) : [];
                    $d = ['numero' => (string) ($a['numero'] ?? $m['numero'] ?? ''), 'apelido' => (string) ($a['apelido'] ?? $m['apelido'] ?? ''), 'lugares' => (string) ($a['lugares'] ?? $m['lugares'] ?? ''), 'ativo' => (int) ($m['ativo'] ?? 1) === 1 ? '1' : '0'];
                    return isset($a['id']) ? $s->atualizar($a['id'], $d) : $s->criar($d);
                }, true),
            new Ferramenta('mesa_excluir', 'Excluir mesa', 'Exclui uma mesa sem comanda aberta.', ['id' => self::id('Mesa.')], static fn (Contexto $c, array $a) => (new MesaService($c->db, $c->loja, $c->usuario))->excluir($a['id']),
                true, static fn (Contexto $c, array $a): string => 'Excluir a ' . self::mesa($c, $a['id']) . '.', destroi: true),
        ];
    }

    private static function comandas(Contexto $c): ComandaService
    {
        return new ComandaService($c->db, $c->loja, $c->usuario);
    }

    private static function impressao(Contexto $c): FilaImpressao
    {
        return new FilaImpressao($c->db, $c->loja, $c->nomeLoja, $c->usuario);
    }

    private static function resumo(Contexto $c, int $id): string
    {
        $d = self::achar(self::comandas($c)->detalhes($id), 'Comanda');
        if (!$d['aberta']) {
            throw new ErroFerramenta('Esta comanda já foi fechada ou cancelada.');
        }
        return 'comanda ' . $d['rotulo'] . ' (total ' . self::brl(self::deCentavos($d['total'])) . ', falta ' . self::brl(self::deCentavos($d['restante'])) . ')';
    }

    /** @return array{0:int,1:int} valor e taxa da forma de pagamento, em centavos */
    private static function cobranca(Contexto $c, array $a): array
    {
        $restante = (int) self::achar(self::comandas($c)->detalhes($a['id']), 'Comanda')['restante'];
        if ($restante <= 0) {
            throw new ErroFerramenta('Não há nada a receber nesta comanda.');
        }
        $valor = isset($a['valor']) ? (int) round($a['valor'] * 100) : $restante;
        if ($valor > $restante) {
            throw new ErroFerramenta('Falta pagar ' . self::brl($restante / 100) . '. O valor não pode ser maior (use "recebido" para o troco).');
        }
        $taxa = $a['forma'] === 'dinheiro' ? 0 : TaxaPagamento::daConta(ComandaService::regrasDasContas($c->db, $c->loja), $a['forma'], $valor)['centavos'];
        return [$valor, $taxa];
    }

    private static function linhaMesa(Contexto $c, int $id): array
    {
        foreach ((new MesaService($c->db, $c->loja, $c->usuario))->listar() as $m) {
            if ((int) $m['id'] === $id) {
                return $m;
            }
        }
        throw new ErroFerramenta('Mesa não encontrada nesta loja.');
    }

    private static function mesa(Contexto $c, int $id): string
    {
        return MesaService::rotulo(self::linhaMesa($c, $id));
    }
}
