<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Realtime\TempoReal;
use Cardapim\Services\Gerencia\Resultado;

/** Pecas comuns das ferramentas: campos do esquema, dinheiro, quantidade e avisos em tempo real. */
abstract class Base
{
    protected static function texto(string $d, bool $obrigatorio = false, int $max = 200): array
    {
        return ['type' => 'string', 'description' => $d, 'maxLength' => $max, 'obrigatorio' => $obrigatorio];
    }

    /** @param list<string> $opcoes */
    protected static function opcao(string $d, array $opcoes, bool $obrigatorio = false): array
    {
        return ['type' => 'string', 'description' => $d, 'enum' => $opcoes, 'obrigatorio' => $obrigatorio];
    }

    protected static function id(string $d, bool $obrigatorio = true): array
    {
        return ['type' => 'integer', 'description' => $d, 'minimum' => 1, 'maximum' => 999999999999, 'obrigatorio' => $obrigatorio];
    }

    protected static function inteiro(string $d, int $min, int $max, bool $obrigatorio = false): array
    {
        return ['type' => 'integer', 'description' => $d, 'minimum' => $min, 'maximum' => $max, 'obrigatorio' => $obrigatorio];
    }

    protected static function numero(string $d, float $min, float $max, bool $obrigatorio = false): array
    {
        return ['type' => 'number', 'description' => $d, 'minimum' => $min, 'maximum' => $max, 'obrigatorio' => $obrigatorio];
    }

    protected static function reais(string $d, bool $obrigatorio = false): array
    {
        return self::numero($d . ' Em reais, ex.: 24.9', 0, 9999999, $obrigatorio);
    }

    protected static function sim(string $d, bool $obrigatorio = false): array
    {
        return ['type' => 'boolean', 'description' => $d, 'obrigatorio' => $obrigatorio];
    }

    protected static function data(string $d, bool $obrigatorio = false): array
    {
        return self::texto($d . ' Formato AAAA-MM-DD.', $obrigatorio, 10);
    }

    protected static function itens(string $d, array $itens, int $max, bool $obrigatorio = true): array
    {
        return ['type' => 'array', 'description' => $d, 'items' => $itens, 'minItems' => $obrigatorio ? 1 : 0, 'maxItems' => $max, 'obrigatorio' => $obrigatorio];
    }

    protected static function objeto(array $campos): array
    {
        return ['type' => 'object', 'properties' => $campos];
    }

    protected static function periodo(): array
    {
        return [
            'periodo' => self::opcao('Período (padrão: hoje).', ['hoje', 'ontem', '7dias', 'mes', 'mes_passado', 'personalizado']),
            'de' => self::data('Início, no período personalizado.'),
            'ate' => self::data('Fim, no período personalizado.'),
        ];
    }

    /** 24.9 -> "24,90" (formato que os formularios do painel recebem) */
    protected static function campoReais(int|float|null $v): string
    {
        return $v === null ? '' : number_format((float) $v, 2, ',', '');
    }

    protected static function campoQtd(int|float|null $v): string
    {
        return $v === null ? '' : rtrim(rtrim(number_format((float) $v, 3, ',', ''), '0'), ',');
    }

    protected static function marcado(bool $v): string
    {
        return $v ? '1' : '';
    }

    protected static function deCentavos(int|string|null $c): float
    {
        return round((int) $c / 100, 2);
    }

    protected static function valor(string|int|float|null $decimal): ?float
    {
        return $decimal === null ? null : round((float) $decimal, 2);
    }

    /** "R$ 24,90" nas previas */
    protected static function brl(string|int|float|null $decimal): string
    {
        return \Cardapim\Shared\Numero::reais($decimal);
    }

    /** So o primeiro nome nas listas. */
    protected static function primeiroNome(?string $nome): ?string
    {
        return $nome === null ? null : (explode(' ', trim($nome))[0] ?: null);
    }

    protected static function campos(array $linha, string $nomes): array
    {
        return array_intersect_key($linha, array_flip(explode(' ', $nomes)));
    }

    protected static function achar(?array $linha, string $oque): array
    {
        return $linha ?? throw new ErroFerramenta($oque . ' não encontrado nesta loja. Consulte a lista para pegar o id certo.');
    }

    /** Atualiza as telas abertas da loja, como o painel faz. */
    protected static function avisar(Contexto $c, Resultado $r, string $area, string $acao, ?int $id): Resultado
    {
        if ($r->ok) {
            TempoReal::publicar($c->loja, 'estoque', 'estoque.alterado', ['area' => $area, 'acao' => $acao, 'id' => $id, 'autor' => $c->usuario->id]);
        }
        return $r;
    }

    protected static function contem(string $texto, ?string $busca): bool
    {
        $n = static fn (string $t): string => mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t));
        return $busca === null || $busca === '' || str_contains($n($texto), $n($busca));
    }
}
