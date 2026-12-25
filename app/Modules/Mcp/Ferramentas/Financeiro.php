<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Gerencia\FinanceiroRepository;
use Cardapim\Services\Gerencia\ContaFinanceiraService;
use Cardapim\Services\Gerencia\FinanceiroService;
use Cardapim\Services\Gerencia\PeriodoFinanceiro;

/** Resultado do periodo e contas a pagar e receber. */
final class Financeiro extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        $categorias = array_values(array_unique([...array_keys(ContaFinanceiraService::CATEGORIAS['pagar']), ...array_keys(ContaFinanceiraService::CATEGORIAS['receber'])]));
        return [
            new Ferramenta('financeiro_consultar', 'Ver financeiro', 'Quanto entrou, saiu e sobrou no período, por forma de pagamento, origem e dia.', self::periodo(), static function (Contexto $c, array $a): array {
                $p = PeriodoFinanceiro::daRequisicao($a);
                return ['periodo' => $p->rotulo(), 'valores_em_reais' => Caixa::reaisDe((new FinanceiroService($c->db, $c->loja))->resumo($p))];
            }),
            new Ferramenta('contas_consultar', 'Ver contas a pagar e receber', 'Contas abertas, vencidas ou pagas.', ['situacao' => self::opcao('Padrão: abertas.', ['abertas', 'vencidas', 'pagas', 'todas']), 'tipo' => self::opcao('Padrão: os dois.', ['pagar', 'receber'])],
                static fn (Contexto $c, array $a): array => ['contas' => array_map([self::class, 'conta'], (new FinanceiroRepository($c->db))->contas($c->loja, $a['situacao'] ?? 'abertas', $a['tipo'] ?? null, date('Y-m-d')))]),
            new Ferramenta('conta_salvar', 'Cadastrar ou editar conta', 'Conta a pagar ou a receber. Com id, muda só o que vier.', ['id' => self::id('Conta existente.', false), 'tipo' => self::opcao('Tipo.', ['pagar', 'receber']), 'descricao' => self::texto('Ex.: Aluguel de janeiro.', false, 120),
                'categoria' => self::opcao('Pagar: ' . implode(', ', array_keys(ContaFinanceiraService::CATEGORIAS['pagar'])) . '. Receber: ' . implode(', ', array_keys(ContaFinanceiraService::CATEGORIAS['receber'])) . '.', $categorias),
                'valor' => self::reais('Valor.'), 'vencimento' => self::data('Vencimento.'), 'observacao' => self::texto('Observação.', false, 300), 'repetir_meses' => self::inteiro('Só no cadastro: por quantos meses (padrão 1).', 1, 12)],
                static function (Contexto $c, array $a) {
                    $x = isset($a['id']) ? self::linha($c, $a['id']) : [];
                    return self::servico($c)->salvar($a['id'] ?? null, ['tipo' => $a['tipo'] ?? $x['tipo'] ?? '', 'descricao' => $a['descricao'] ?? $x['descricao'] ?? '', 'categoria' => $a['categoria'] ?? $x['categoria'] ?? '',
                        'valor' => isset($a['valor']) ? self::campoReais($a['valor']) : self::campoReais(isset($x['valor']) ? (float) $x['valor'] : null), 'vencimento' => $a['vencimento'] ?? $x['vencimento'] ?? '', 'observacao' => $a['observacao'] ?? $x['observacao'] ?? '', 'repetir' => (string) ($a['repetir_meses'] ?? 1)]);
                }, true, static fn (Contexto $c, array $a): ?string => isset($a['id']) ? 'Alterar a conta ' . self::resumo($c, $a['id']) . ': ' . implode('; ', array_map(static fn (string $k): string => $k . ' = ' . $a[$k], array_values(array_diff(array_keys($a), ['id'])))) : (($a['repetir_meses'] ?? 1) > 1 ? 'Cadastrar ' . $a['repetir_meses'] . ' contas mensais de ' . self::brl($a['valor'] ?? 0) . ': ' . ($a['descricao'] ?? '') : null)),
            new Ferramenta('conta_baixar', 'Marcar conta como paga ou reabrir', 'Registra que a conta já foi paga/recebida, ou desfaz.', ['id' => self::id('Conta.'), 'paga' => self::sim('true paga, false reabre.', true), 'dia' => self::data('Dia do pagamento (padrão hoje).'), 'forma' => self::opcao('Como pagou.', array_keys(ContaFinanceiraService::FORMAS))],
                static fn (Contexto $c, array $a) => $a['paga'] ? self::servico($c)->baixar($a['id'], $a['dia'] ?? '', $a['forma'] ?? '') : self::servico($c)->reabrir($a['id']), true,
                static fn (Contexto $c, array $a): string => ($a['paga'] ? 'Marcar como paga' : 'Reabrir') . ' a conta ' . self::resumo($c, $a['id']) . '.'),
            new Ferramenta('conta_excluir', 'Excluir conta', 'Exclui uma conta a pagar ou receber.', ['id' => self::id('Conta.')], static fn (Contexto $c, array $a) => self::servico($c)->excluir($a['id']), true,
                static fn (Contexto $c, array $a): string => 'Excluir a conta ' . self::resumo($c, $a['id']) . '.', destroi: true),
        ];
    }

    private static function servico(Contexto $c): ContaFinanceiraService
    {
        return new ContaFinanceiraService($c->db, $c->usuario, $c->loja);
    }

    private static function conta(array $x): array
    {
        return ['id' => (int) $x['id'], 'valor' => self::valor($x['valor'])] + self::campos($x, 'tipo descricao categoria vencimento status pago_em forma observacao');
    }

    private static function linha(Contexto $c, int $id): array
    {
        $q = $c->db->prepare('SELECT * FROM contas_financeiras WHERE id = ? AND id_restaurante = ?');
        $q->execute([$id, $c->loja]);
        return self::achar($q->fetch(\PDO::FETCH_ASSOC) ?: null, 'Conta');
    }

    private static function resumo(Contexto $c, int $id): string
    {
        $x = self::linha($c, $id);
        return '"' . $x['descricao'] . '" de ' . self::brl($x['valor']) . ', vence em ' . $x['vencimento'];
    }
}
