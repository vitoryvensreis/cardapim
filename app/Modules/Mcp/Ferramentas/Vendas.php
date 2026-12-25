<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Services\Gerencia\CupomService;
use Cardapim\Services\Gerencia\FidelidadeService;
use Cardapim\Services\Gerencia\FiltrosRelatorios;
use Cardapim\Services\Gerencia\PopupService;
use Cardapim\Services\Gerencia\RelatoriosService;

/** Relatorio de vendas, cupons, fidelidade e aviso do cardapio. */
final class Vendas extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('vendas_relatorio', 'Relatório de vendas', 'Vendas por produto, hora, dia ou pedido no período.', self::periodo() + ['visao' => self::opcao('Padrão: produto.', ['produto', 'hora', 'dia', 'pedido']), 'situacao' => self::opcao('Padrão: vendido.', ['todos', 'vendido', 'aberto', 'cancelado']), 'busca' => self::texto('Parte do nome.', false, 80), 'pagina' => self::inteiro('Página.', 1, 500)],
                static function (Contexto $c, array $a): array {
                    $t = (new RelatoriosService($c->db, $c->loja))->tela(FiltrosRelatorios::daRequisicao(array_map('strval', $a + ['visao' => 'produto', 'situacao' => 'vendido', 'periodo' => 'hoje'])));
                    return ['tem_mais_paginas' => $t['mais'], 'totais' => array_map(static fn (array $r): array => ['total' => self::valor($r['total'])] + $r, $t['resumos']),
                        'linhas' => array_map(static fn (array $l): array => (isset($l['cliente_nome']) ? ['cliente_nome' => self::primeiroNome($l['cliente_nome'])] : []) + ['total' => self::valor($l['total'])] + $l, $t['linhas'])];
                }),
            new Ferramenta('cupons_consultar', 'Ver cupons', 'Cupons de desconto, regras e quantas vezes foram usados.', [], static fn (Contexto $c): array => ['cupons' => array_map(static fn (array $x): array => ['id' => (int) $x['id'], 'resumo' => CupomService::resumo($x)] + self::campos($x, 'codigo tipo valor pedido_minimo limite_usos usos um_por_cliente valido_ate ativo'), self::cupons($c)->listar())]),
            new Ferramenta('cupom_salvar', 'Criar ou editar cupom', 'Com id, muda só o que vier.', ['id' => self::id('Cupom existente.', false), 'codigo' => self::texto('Ex.: NATAL10.', false, 30), 'tipo' => self::opcao('Tipo de desconto.', ['percentual', 'fixo']), 'valor' => self::numero('% ou reais.', 0.01, 9999), 'pedido_minimo' => self::reais('Pedido mínimo.'),
                'limite_usos' => self::inteiro('Total de usos (0 = sem limite).', 0, 100000), 'um_por_cliente' => self::sim('Só uma vez por cliente.'), 'valido_ate' => self::texto('Último dia, AAAA-MM-DD. Vazio = sem prazo.', false, 10), 'ativo' => self::sim('Ligado.')],
                static function (Contexto $c, array $a) {
                    $s = self::cupons($c);
                    $d = isset($a['id']) ? CupomService::valoresForm(self::achar($s->buscar($a['id']), 'Cupom')) : ['uso' => 'varios', 'ativo' => '1'];
                    $d = array_intersect_key($a, ['codigo' => 1, 'tipo' => 1, 'valido_ate' => 1]) + $d;
                    if (isset($a['valor'])) {
                        $d['valor'] = self::campoReais($a['valor']);
                    }
                    if (isset($a['pedido_minimo'])) {
                        $d['pedido_minimo'] = $a['pedido_minimo'] > 0 ? self::campoReais($a['pedido_minimo']) : '';
                    }
                    if (isset($a['limite_usos'])) {
                        $d['uso'] = $a['limite_usos'] === 0 ? 'varios' : ($a['limite_usos'] === 1 ? 'unico' : 'limite');
                        $d['limite_usos'] = $a['limite_usos'] > 1 ? (string) $a['limite_usos'] : '';
                    }
                    foreach (['um_por_cliente', 'ativo'] as $k) {
                        if (isset($a[$k])) {
                            $d[$k] = self::marcado($a[$k]);
                        }
                    }
                    return $s->salvar($d, $a['id'] ?? null);
                }, true, static fn (Contexto $c, array $a): array => ['cupom' => isset($a['id']) ? 'Alterar ' . self::achar(self::cupons($c)->buscar($a['id']), 'Cupom')['codigo'] : 'Criar cupom novo', 'dados' => array_diff_key($a, ['id' => 1])]),
            new Ferramenta('cupom_excluir', 'Excluir cupom', 'Exclui um cupom.', ['id' => self::id('Cupom.')], static fn (Contexto $c, array $a) => self::cupons($c)->excluir($a['id']), true,
                static fn (Contexto $c, array $a): string => 'Excluir o cupom ' . self::achar(self::cupons($c)->buscar($a['id']), 'Cupom')['codigo'] . '.', destroi: true),
            new Ferramenta('fidelidade_consultar', 'Ver fidelidade e aviso do cardápio', 'Regra do programa de fidelidade, seus números e o aviso (popup) que abre no cardápio.', [], static function (Contexto $c): array {
                $f = new FidelidadeService($c->db, $c->loja, $c->usuario);
                return ['fidelidade' => $f->config(), 'numeros' => $f->numeros(), 'aviso_do_cardapio' => self::campos((new PopupService($c->db, $c->loja, $c->usuario))->config(), 'ativo tipo titulo texto inicio fim')];
            }),
            new Ferramenta('fidelidade_salvar', 'Mudar fidelidade', 'Liga, desliga ou muda a regra. O que não vier fica igual.', ['ativo' => self::sim('Ligado.'), 'compras_necessarias' => self::inteiro('Pedidos até ganhar.', 1, 100), 'tipo' => self::opcao('Tipo do desconto.', ['percentual', 'fixo']), 'valor' => self::numero('% ou reais.', 0.01, 9999), 'valor_minimo' => self::reais('Só contam pedidos a partir deste valor (0 = todos).')],
                static function (Contexto $c, array $a) {
                    $s = new FidelidadeService($c->db, $c->loja, $c->usuario);
                    $d = $s->valoresForm();
                    if (isset($a['ativo'])) {
                        $d['ativo'] = self::marcado($a['ativo']);
                    }
                    if (isset($a['compras_necessarias'])) {
                        $d['compras_necessarias'] = (string) $a['compras_necessarias'];
                    }
                    $d['tipo'] = $a['tipo'] ?? $d['tipo'];
                    if (isset($a['valor'])) {
                        $d['valor'] = self::campoReais($a['valor']);
                    }
                    if (isset($a['valor_minimo'])) {
                        $d['quais'] = $a['valor_minimo'] > 0 ? 'minimo' : 'todos';
                        $d['valor_minimo'] = $a['valor_minimo'] > 0 ? self::campoReais($a['valor_minimo']) : '';
                    }
                    return $s->salvar($d);
                }, true, static fn (Contexto $c, array $a): array => ['como_esta' => (new FidelidadeService($c->db, $c->loja, $c->usuario))->valoresForm(), 'vai_mudar' => $a]),
            new Ferramenta('aviso_cardapio_salvar', 'Aviso do cardápio (popup)', 'Mostra um aviso de texto quando o cliente abre o cardápio, ou desliga o atual. Aviso com imagem só pelo painel.', ['ativo' => self::sim('Mostrar.', true), 'titulo' => self::texto('Título.', false, 60), 'texto' => self::texto('Mensagem.', false, 300), 'inicio' => self::data('Primeiro dia.'), 'fim' => self::data('Último dia.')],
                static function (Contexto $c, array $a) {
                    $s = new PopupService($c->db, $c->loja, $c->usuario);
                    $x = $s->config();
                    return $s->salvar(['ativo' => self::marcado($a['ativo']), 'tipo' => isset($a['texto']) || isset($a['titulo']) ? 'texto' : (string) ($x['tipo'] ?? 'texto'), 'titulo' => $a['titulo'] ?? (string) ($x['titulo'] ?? ''), 'texto' => $a['texto'] ?? (string) ($x['texto'] ?? ''),
                        'inicio' => $a['inicio'] ?? (string) ($x['inicio'] ?? ''), 'fim' => $a['fim'] ?? (string) ($x['fim'] ?? '')], ['error' => UPLOAD_ERR_NO_FILE]);
                }, true, static fn (Contexto $c, array $a): array => ['o_cliente_vai_ver' => $a]),
        ];
    }

    private static function cupons(Contexto $c): CupomService
    {
        return new CupomService($c->db, $c->loja, $c->usuario);
    }
}
