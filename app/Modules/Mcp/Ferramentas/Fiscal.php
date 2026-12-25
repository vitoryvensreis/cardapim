<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Services\Fiscal\FiscalEmissao;
use Cardapim\Services\Fiscal\GestaoNotas;
use Cardapim\Services\Gerencia\FiscalAcesso;

/** Notas fiscais. Certificado, CSC e configuracao ficam no painel. */
final class Fiscal extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('fiscal_notas', 'Ver notas fiscais', 'Notas do mês com situação e motivo de rejeição.', ['mes' => self::texto('AAAA-MM (padrão: este mês).', false, 7), 'situacao' => self::opcao('Padrão: todas.', array_keys(FiscalEmissao::ROTULOS)), 'numero' => self::texto('Número da nota ou do pedido.', false, 20), 'pagina' => self::inteiro('Página.', 1, 1000)],
                static function (Contexto $c, array $a): array {
                    $r = self::notas($c)->lista(['mes' => $a['mes'] ?? '', 'status' => $a['situacao'] ?? '', 'busca' => $a['numero'] ?? '', 'pagina' => (string) ($a['pagina'] ?? 1)]);
                    return ['mes' => $r['mes'], 'total' => $r['total'], 'resumo' => $r['resumo'], 'notas' => array_map(static fn (array $n): array => ['valor' => self::valor($n['valor'])] + self::campos($n, 'id status serie numero motivo criado_em autorizada_em pedido_numero'), $r['notas'])];
                }),
            new Ferramenta('fiscal_reenviar', 'Tentar emitir a nota de novo', 'Volta para a fila uma nota rejeitada, depois de corrigida a causa.', ['id' => self::id('Nota.')], static function (Contexto $c, array $a): array {
                $d = self::achar(self::notas($c)->detalhe($a['id']), 'Nota');
                return FiscalEmissao::reenviar($c->db, $c->loja, (int) $d['doc']['id_pedido']) ? ['ok' => true, 'mensagem' => 'Nota na fila. O resultado aparece em alguns instantes.'] : throw new ErroFerramenta('Só dá para tentar de novo uma nota rejeitada ou pendente.');
            }, true, static fn (Contexto $c, array $a): string => 'Emitir de novo ' . self::resumo($c, $a['id']) . '.'),
            new Ferramenta('fiscal_cancelar', 'Cancelar nota fiscal', 'Cancela na SEFAZ uma nota autorizada, dentro do prazo do estado. Não dá para desfazer.', ['id' => self::id('Nota.'), 'justificativa' => self::texto('De 15 a 255 letras.', true, 255)],
                static fn (Contexto $c, array $a) => self::notas($c)->cancelar($a['id'], $a['justificativa']), true, static fn (Contexto $c, array $a): string => 'CANCELAR na SEFAZ ' . self::resumo($c, $a['id']) . '. Justificativa: ' . $a['justificativa'], destroi: true),
        ];
    }

    private static function notas(Contexto $c): GestaoNotas
    {
        if (!FiscalAcesso::permitido($c->db, $c->loja) || !GestaoNotas::disponivel($c->db)) {
            throw new ErroFerramenta('O módulo fiscal não está liberado para esta loja.');
        }
        return new GestaoNotas($c->db, $c->usuario, $c->loja);
    }

    private static function resumo(Contexto $c, int $id): string
    {
        $d = self::achar(self::notas($c)->detalhe($id), 'Nota')['doc'];
        return 'a nota ' . ($d['numero'] ?? 'sem número') . ' de ' . self::brl($d['valor']) . ' (situação ' . $d['status'] . ')';
    }
}
