<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Estoque\InsumoRepository;
use Cardapim\Services\Gerencia\InsumoService;
use Cardapim\Shared\Numero;

/** Estoque: insumos e produtos contados por unidade. */
final class Estoque extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        $qtd = self::numero('Quantidade na unidade do item (kg, l ou un).', 0, 999999, true);
        return [
            new Ferramenta('estoque_consultar', 'Ver estoque', 'Quanto tem de cada insumo e de cada produto contado por unidade, o mínimo e o custo. Use situacao "acabando" para saber o que comprar.', [
                'situacao' => self::opcao('Padrão: todos.', ['todos', 'acabando', 'em_falta', 'pausados']), 'busca' => self::texto('Parte do nome.', false, 80),
            ], static function (Contexto $c, array $a): array {
                $itens = [];
                foreach ((new InsumoRepository($c->db))->listar($c->loja, true) as $i) {
                    $controla = (int) $i['controla_estoque'] === 1;
                    $tem = (float) $i['estoque_atual'];
                    $situacao = (int) $i['ativo'] !== 1 ? 'pausados' : (!$controla ? 'sem_controle' : ($tem <= 0 ? 'em_falta' : ($tem <= (float) $i['estoque_minimo'] ? 'acabando' : 'ok')));
                    $filtro = $a['situacao'] ?? 'todos';
                    if (!self::contem((string) $i['nome'], $a['busca'] ?? null) || ($filtro === 'acabando' ? !in_array($situacao, ['acabando', 'em_falta'], true) : $filtro !== 'todos' && $filtro !== $situacao)) {
                        continue;
                    }
                    $itens[] = ['id' => (int) $i['id'], 'nome' => $i['nome'], 'tipo' => $i['id_produto_proprio'] !== null ? 'produto' : 'insumo', 'id_produto' => $i['id_produto_proprio'],
                        'unidade' => $i['unidade'], 'tem' => $controla ? $tem : null, 'minimo' => (float) $i['estoque_minimo'], 'custo_unitario' => $i['custo_unitario'] !== null ? (float) $i['custo_unitario'] : null,
                        'situacao' => $situacao, 'usado_em_produtos' => (int) $i['usos']];
                }
                return ['total' => count($itens), 'itens' => array_slice($itens, 0, 500)];
            }),
            new Ferramenta('estoque_repor', 'Chegou mercadoria', 'SOMA a quantidade que chegou ao que já tem. Serve para insumo e para produto contado (use o id de estoque_consultar).', [
                'itens' => self::itens('O que chegou.', self::objeto(['id' => self::id('Id do item no estoque.'), 'quantidade' => ['minimum' => 0.001] + $qtd]), 50),
            ], static function (Contexto $c, array $a): array {
                $s = new InsumoService($c->db, $c->usuario, $c->loja);
                $saida = [];
                foreach ($a['itens'] as $i) {
                    $r = self::avisar($c, $s->repor($i['id'], self::campoQtd($i['quantidade'])), 'insumo', 'reposto', $i['id']);
                    $saida[] = ['id' => $i['id'], 'ok' => $r->ok, 'mensagem' => trim($r->mensagem . ' ' . implode(' ', $r->erros))];
                }
                return Cardapio::placar($saida);
            }, true, static function (Contexto $c, array $a): ?array {
                $repo = new InsumoRepository($c->db);
                $linhas = array_map(static function (array $i) use ($repo, $c): string {
                    $x = self::achar($repo->buscar($c->loja, $i['id']), 'Item ' . $i['id']);
                    return $x['nome'] . ': tem ' . self::campoQtd((float) $x['estoque_atual']) . ' ' . $x['unidade'] . ', entram ' . self::campoQtd($i['quantidade']);
                }, $a['itens']);
                return count($linhas) > 1 ? $linhas : null;
            }),
            new Ferramenta('estoque_insumo_salvar', 'Cadastrar ou corrigir insumo', 'Sem id cadastra; com id muda só o que vier. "tem" substitui o saldo (use estoque_repor quando chegou mercadoria).', [
                'id' => self::id('Insumo existente.', false), 'nome' => self::texto('Nome.', false, 120), 'unidade' => self::opcao('Unidade.', ['un', 'kg', 'l']),
                'tem' => self::numero('Saldo atual contado.', 0, 999999), 'minimo' => self::numero('Avisar quando chegar a este valor.', 0, 999999),
                'custo_unitario' => self::numero('Custo por unidade em reais.', 0, 999999),
            ], static fn (Contexto $c, array $a) => self::avisar($c, (new InsumoService($c->db, $c->usuario, $c->loja))->salvar($a['id'] ?? null, self::formulario($c, $a)), 'insumo', isset($a['id']) ? 'editado' : 'criado', $a['id'] ?? null),
                true, static function (Contexto $c, array $a): ?string {
                    if (!isset($a['id'], $a['tem'])) {
                        return null;
                    }
                    $x = self::achar((new InsumoRepository($c->db))->buscar($c->loja, $a['id']), 'Insumo');
                    return 'Corrigir o saldo de ' . $x['nome'] . ': de ' . self::campoQtd((float) $x['estoque_atual']) . ' para ' . self::campoQtd($a['tem']) . ' ' . $x['unidade'] . '.';
                }),
            new Ferramenta('estoque_insumo_situacao', 'Pausar ou voltar insumo', 'Pausar um insumo tira de venda os produtos que dependem dele.', [
                'id' => self::id('Insumo.'), 'pausado' => self::sim('true pausa, false volta.', true),
            ], static fn (Contexto $c, array $a) => self::avisar($c, (new InsumoService($c->db, $c->usuario, $c->loja))->definirPausa($a['id'], $a['pausado']), 'insumo', $a['pausado'] ? 'pausado' : 'liberado', $a['id']),
                true, static function (Contexto $c, array $a): string {
                    $repo = new InsumoRepository($c->db);
                    $x = self::achar($repo->buscar($c->loja, $a['id']), 'Insumo');
                    $usam = array_column($repo->produtosAtivosQueUsam($c->loja, $a['id']), 'nome');
                    return ($a['pausado'] ? 'Pausar ' : 'Voltar a usar ') . $x['nome'] . '. Produtos afetados: ' . ($usam === [] ? 'nenhum' : implode(', ', array_slice($usam, 0, 30))) . '.';
                }),
            new Ferramenta('estoque_insumo_excluir', 'Excluir insumo', 'Exclui um insumo do estoque.', ['id' => self::id('Insumo.')],
                static fn (Contexto $c, array $a) => self::avisar($c, (new InsumoService($c->db, $c->usuario, $c->loja))->excluir($a['id']), 'insumo', 'excluido', $a['id']),
                true, static fn (Contexto $c, array $a): string => 'Excluir o insumo ' . self::achar((new InsumoRepository($c->db))->buscar($c->loja, $a['id']), 'Insumo')['nome'] . '.', destroi: true),
        ];
    }

    private static function formulario(Contexto $c, array $a): array
    {
        $x = isset($a['id']) ? self::achar((new InsumoRepository($c->db))->buscar($c->loja, $a['id']), 'Insumo') : null;
        if ($x !== null && (new InsumoRepository($c->db))->produtoDono($c->loja, $a['id']) !== null) {
            throw new \Cardapim\Modules\Mcp\ErroFerramenta('Este estoque é de um produto contado por unidade. Use cardapio_produtos_salvar com estoque_tem.');
        }
        return [
            'nome' => $a['nome'] ?? (string) ($x['nome'] ?? ''),
            'unidade' => $a['unidade'] ?? (string) ($x['unidade'] ?? ''),
            'estoque_atual' => isset($a['tem']) ? self::campoQtd($a['tem']) : ($x !== null ? Numero::decimalCampo((string) $x['estoque_atual']) : '0'),
            'estoque_minimo' => isset($a['minimo']) ? self::campoQtd($a['minimo']) : ($x !== null ? Numero::decimalCampo((string) $x['estoque_minimo']) : '0'),
            'custo_unitario' => isset($a['custo_unitario']) ? rtrim(rtrim(number_format((float) $a['custo_unitario'], 4, ',', ''), '0'), ',') : ($x !== null && $x['custo_unitario'] !== null ? Numero::decimalCampo((string) $x['custo_unitario']) : ''),
            'ativo' => $x === null || (int) $x['ativo'] === 1 ? '1' : '',
            'controla_estoque' => (string) ($x['controla_estoque'] ?? 1),
        ];
    }
}
