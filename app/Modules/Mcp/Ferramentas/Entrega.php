<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Gerencia\EntregaPagamentoRepository;
use Cardapim\Services\Gerencia\EntregaPagamentoService;

/** Areas e taxas de entrega, tempos e formas de pagamento na entrega. */
final class Entrega extends Base
{
    private const LIGADOS = ['aceita_entrega', 'aceita_retirada', 'pag_dinheiro', 'pag_debito', 'pag_credito', 'pag_pix_entrega'];
    private const MINUTOS = ['entrega_minutos_min', 'entrega_minutos_max', 'retirada_minutos'];

    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        $campos = [];
        foreach ([...self::LIGADOS, ...self::MINUTOS] as $k) {
            $rotulo = EntregaPagamentoService::ROTULOS[$k] ?? $k;
            $campos[$k] = in_array($k, self::MINUTOS, true) ? self::inteiro($rotulo . '.', 1, 600) : self::sim($rotulo . '.');
        }
        return [
            new Ferramenta('entrega_consultar', 'Ver entrega e pagamento', 'Áreas atendidas com taxa, tempos e formas de pagamento aceitas.', [], static function (Contexto $c): array {
                $r = new EntregaPagamentoRepository($c->db);
                return ['configuracao' => self::campos($r->config($c->loja), implode(' ', [...self::LIGADOS, ...self::MINUTOS]) . ' pag_pix_online pag_pix_comprovante'),
                    'areas' => array_map(static fn (array $x): array => ['taxa' => self::valor($x['taxa']), 'pedido_minimo' => self::valor($x['pedido_minimo'])] + self::campos($x, 'id ativo tipo bairro cidade raio_km'), $r->areas($c->loja))];
            }),
            new Ferramenta('entrega_configurar', 'Mudar entrega e pagamento', 'Liga ou desliga entrega, retirada e formas de pagamento na entrega, e muda os tempos. O que não vier fica igual. Pix online e chave Pix só no painel.', $campos,
                static function (Contexto $c, array $a) {
                    $x = array_map(static fn (mixed $v): string => $v === null || $v === false ? '' : (string) (int) $v, self::campos((new EntregaPagamentoRepository($c->db))->config($c->loja), implode(' ', [...self::LIGADOS, ...self::MINUTOS]) . ' pag_pix_online pag_pix_comprovante'));
                    return (new EntregaPagamentoService($c->db, $c->usuario, $c->loja))->salvar(array_map(static fn (mixed $v): string => is_bool($v) ? self::marcado($v) : (string) $v, $a) + $x);
                }, true, static fn (Contexto $c, array $a): array => array_map(static fn (string $k): string => (EntregaPagamentoService::ROTULOS[$k] ?? $k) . ': ' . (is_bool($a[$k]) ? ($a[$k] ? 'ligar' : 'desligar') : $a[$k]), array_keys($a))),
            new Ferramenta('entrega_area_salvar', 'Cadastrar ou editar área de entrega', 'Bairro ou raio em km, com taxa e pedido mínimo. Com id, muda só o que vier.', ['id' => self::id('Área existente.', false), 'tipo' => self::opcao('Só no cadastro.', ['bairro', 'raio']), 'bairro' => self::texto('Bairro.', false, 100), 'cidade' => self::texto('Cidade.', false, 100),
                'raio_km' => self::numero('Até quantos km.', 0.1, 100), 'taxa' => self::reais('Taxa de entrega.'), 'pedido_minimo' => self::reais('Pedido mínimo (0 = sem).')],
                static function (Contexto $c, array $a) {
                    $x = isset($a['id']) ? self::area($c, $a['id']) : [];
                    $min = $a['pedido_minimo'] ?? $x['pedido_minimo'] ?? 0;
                    return self::servico($c)->salvarArea(['tipo' => $x['tipo'] ?? $a['tipo'] ?? 'bairro', 'bairro' => $a['bairro'] ?? $x['bairro'] ?? '', 'cidade' => $a['cidade'] ?? $x['cidade'] ?? '', 'raio_km' => self::campoQtd(isset($a['raio_km']) || isset($x['raio_km']) ? (float) ($a['raio_km'] ?? $x['raio_km']) : null),
                        'taxa' => self::campoReais((float) ($a['taxa'] ?? $x['taxa'] ?? 0)), 'pedido_minimo' => (float) $min > 0 ? self::campoReais((float) $min) : ''], $a['id'] ?? null);
                }, true, static fn (Contexto $c, array $a): ?string => isset($a['id']) ? 'Alterar a área ' . self::nome(self::area($c, $a['id'])) . ': ' . json_encode(array_diff_key($a, ['id' => 1]), JSON_UNESCAPED_UNICODE) : null),
            new Ferramenta('entrega_area_situacao', 'Pausar ou voltar área', 'Para ou volta a entregar numa área.', ['id' => self::id('Área.'), 'ativa' => self::sim('true entrega, false pausa.', true)],
                static function (Contexto $c, array $a) {
                    $x = self::area($c, $a['id']);
                    return ((int) $x['ativo'] === 1) === $a['ativa'] ? \Cardapim\Services\Gerencia\Resultado::sucesso('Já estava assim.') : self::servico($c)->alternarArea($a['id']);
                }, true),
            new Ferramenta('entrega_area_excluir', 'Excluir área', 'Exclui uma área de entrega.', ['id' => self::id('Área.')], static fn (Contexto $c, array $a) => self::servico($c)->excluirArea($a['id']), true,
                static fn (Contexto $c, array $a): string => 'Excluir a área ' . self::nome(self::area($c, $a['id'])) . '.', destroi: true),
        ];
    }

    private static function servico(Contexto $c): EntregaPagamentoService
    {
        return new EntregaPagamentoService($c->db, $c->usuario, $c->loja);
    }

    private static function area(Contexto $c, int $id): array
    {
        return self::achar((new EntregaPagamentoRepository($c->db))->area($c->loja, $id), 'Área');
    }

    private static function nome(array $x): string
    {
        return $x['tipo'] === 'raio' ? 'até ' . self::campoQtd((float) $x['raio_km']) . ' km' : $x['bairro'] . ', ' . $x['cidade'];
    }
}
