<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Caixa\CaixaRepository;
use Cardapim\Services\Caixa\CaixaService;

/** Caixa do dia. */
final class Caixa extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('caixa_consultar', 'Ver caixa', 'Caixa aberto agora (entradas, saídas e quanto deve ter em dinheiro) e os últimos fechamentos.', [], static function (Contexto $c): array {
                $s = self::servico($c);
                $repo = new CaixaRepository($c->db);
                $aberto = $s->aberto();
                return ['aberto' => $aberto === null ? null : ['id' => (int) $aberto['id'], 'aberto_em' => $aberto['aberto_em'], 'troco_inicial' => self::valor($aberto['valor_abertura']), 'resumo' => self::reaisDe($s->resumo($aberto)),
                    'movimentos' => array_map(static fn (array $m): array => self::campos($m, 'tipo categoria descricao criado_em autor') + ['valor' => self::valor($m['valor'])], $repo->movimentos($c->loja, (int) $aberto['id']))],
                    'fechamentos' => array_map(static fn (array $x): array => self::campos($x, 'id status aberto_em fechado_em aberto_por fechado_por') + ['dinheiro_esperado' => self::valor($x['dinheiro_esperado']), 'dinheiro_contado' => self::valor($x['dinheiro_contado']), 'diferenca' => self::valor($x['diferenca'])], array_values(array_filter($repo->historico($c->loja, 31), static fn (array $x): bool => $x['fechado_em'] !== null)))];
            }),
            new Ferramenta('caixa_abrir', 'Abrir caixa', 'Abre o caixa com o troco inicial.', ['troco_inicial' => self::reais('Dinheiro na gaveta.', true)],
                static fn (Contexto $c, array $a) => self::servico($c)->abrir(self::campoReais($a['troco_inicial'])), true, static fn (Contexto $c, array $a): string => 'Abrir o caixa com ' . self::brl($a['troco_inicial']) . ' de troco.'),
            new Ferramenta('caixa_movimento', 'Entrada ou saída do caixa', 'Registra reforço, sangria, despesa, vale etc. no caixa aberto.', [
                'categoria' => self::opcao('reforco e outra_entrada somam; as demais tiram.', [...array_keys(CaixaService::ENTRADAS), ...array_keys(CaixaService::SAIDAS)], true), 'valor' => self::reais('Valor.', true), 'descricao' => self::texto('Para que foi.', false, 140),
            ], static fn (Contexto $c, array $a) => self::servico($c)->registrarMovimento(isset(CaixaService::ENTRADAS[$a['categoria']]) ? 'entrada' : 'saida', $a['categoria'], self::campoReais($a['valor']), $a['descricao'] ?? ''),
                true, static fn (Contexto $c, array $a): string => (isset(CaixaService::ENTRADAS[$a['categoria']]) ? 'Entrada' : 'Saída') . ' de ' . self::brl($a['valor']) . ' no caixa: ' . (CaixaService::ENTRADAS + CaixaService::SAIDAS)[$a['categoria']] . (isset($a['descricao']) ? ' (' . $a['descricao'] . ')' : '') . '.'),
            new Ferramenta('caixa_fechar', 'Fechar caixa', 'Fecha o caixa com o dinheiro contado pelo gerente. Nunca invente a contagem.', ['dinheiro_contado' => self::reais('Total contado na gaveta.', true), 'observacao' => self::texto('Observação.', false, 300)],
                static fn (Contexto $c, array $a) => self::servico($c)->fechar(self::campoReais($a['dinheiro_contado']), $a['observacao'] ?? ''), true, static function (Contexto $c, array $a): array {
                    $aberto = self::servico($c)->aberto() ?? throw new ErroFerramenta('Não há caixa aberto.');
                    return ['acao' => 'FECHAR o caixa aberto em ' . $aberto['aberto_em'], 'dinheiro_contado' => self::brl($a['dinheiro_contado']), 'resumo' => self::reaisDe(self::servico($c)->resumo($aberto))];
                }, destroi: true),
        ];
    }

    private static function servico(Contexto $c): CaixaService
    {
        return new CaixaService($c->db, $c->loja, $c->usuario);
    }

    /** Resumo do caixa vem em centavos; "vendas"/"quantidade" sao contagens. */
    public static function reaisDe(array $v): array
    {
        $saida = [];
        foreach ($v as $k => $x) {
            $saida[$k] = is_array($x) ? self::reaisDe($x) : (is_int($x) && preg_match('/\A(?:id|pedidos|quantidade|qtd|abertas|total_pedidos|contas|comandas)\z/', (string) $k) !== 1 ? $x / 100 : $x);
        }
        return $saida;
    }
}
