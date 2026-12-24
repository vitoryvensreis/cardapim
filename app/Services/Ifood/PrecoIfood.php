<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

/**
 * Preco publicado no iFood a partir do preco daqui (sem banco).
 * A loja escolhe uma regra: igual, mais uma porcentagem ou mais um valor em reais (so no produto),
 * com arredondamento opcional para ,90 ou ,99. Complementos, sabores e bordas seguem so a porcentagem.
 *
 * O pedido do iFood continua gravando o valor que o cliente pagou; o estoque nao depende do preco.
 * Usado SO pela publicacao do iFood. Caixa, balcao, garcom e cardapio proprio nao passam por aqui.
 */
final class PrecoIfood
{
    public const TIPOS = ['igual', 'percentual', 'valor'];
    public const ARREDONDAR = ['nao', '90', '99'];
    public const MAX_PERCENTUAL = 100.0;
    public const MAX_VALOR = 100.0;

    /**
     * Regra salva (integracoes.dados.preco_regra), sempre valida: o que vier errado vira "igual".
     * @return array{tipo:string, valor:float, arredondar:string}
     */
    public static function regra(mixed $salva): array
    {
        $r = is_array($salva) ? $salva : [];
        $tipo = in_array($r['tipo'] ?? null, self::TIPOS, true) ? (string) $r['tipo'] : 'igual';
        $valor = is_numeric($r['valor'] ?? null) ? round((float) $r['valor'], 2) : 0.0;
        $max = $tipo === 'percentual' ? self::MAX_PERCENTUAL : self::MAX_VALOR;
        if ($tipo === 'igual' || $valor <= 0 || $valor > $max) {
            return ['tipo' => 'igual', 'valor' => 0.0, 'arredondar' => 'nao'];
        }
        $arredondar = in_array((string) ($r['arredondar'] ?? ''), self::ARREDONDAR, true) ? (string) $r['arredondar'] : 'nao';
        return ['tipo' => $tipo, 'valor' => $valor, 'arredondar' => $arredondar];
    }

    /**
     * Preco do produto no iFood. O preco proprio do produto ($proprio) vale mais que a regra e vai exato, sem arredondar.
     * @param array{tipo:string, valor:float, arredondar:string} $regra
     */
    public static function item(float $preco, array $regra, ?float $proprio = null): float
    {
        if ($proprio !== null && $proprio > 0) {
            return round($proprio, 2);
        }
        return self::aplicar($preco, $regra, true);
    }

    /** Preco do complemento, sabor ou borda no iFood ("+ R$" nao se aplica). @param array{tipo:string, valor:float, arredondar:string} $regra */
    public static function complemento(float $preco, array $regra): float
    {
        return self::aplicar($preco, $regra, false);
    }

    /** Texto curto da regra para a tela ("Mais 15%, final ,90"). @param array{tipo:string, valor:float, arredondar:string} $regra */
    public static function texto(array $regra): string
    {
        if ($regra['tipo'] === 'igual') {
            return 'Igual ao preço daqui';
        }
        $base = $regra['tipo'] === 'percentual'
            ? 'Mais ' . rtrim(rtrim(number_format($regra['valor'], 2, ',', ''), '0'), ',') . '%'
            : 'Mais R$ ' . number_format($regra['valor'], 2, ',', '.') . ' por produto';
        return $base . ($regra['arredondar'] !== 'nao' ? ', final ,' . $regra['arredondar'] : '');
    }

    /** @param array{tipo:string, valor:float, arredondar:string} $regra */
    private static function aplicar(float $preco, array $regra, bool $item): float
    {
        $preco = round(max(0.0, $preco), 2);
        if ($preco <= 0 || $regra['tipo'] === 'igual' || ($regra['tipo'] === 'valor' && !$item)) {
            return $preco;
        }
        $centavos = (int) round($preco * 100);
        $novo = $regra['tipo'] === 'percentual'
            ? (int) round($centavos * (100 + $regra['valor']) / 100)
            : $centavos + (int) round($regra['valor'] * 100);
        if ($regra['arredondar'] !== 'nao') {
            // Sobe para o proximo final escolhido (nunca desce): 23,10 -> 23,90; 23,95 -> 24,90 (final ,90).
            $final = (int) $regra['arredondar'];
            $alvo = intdiv($novo, 100) * 100 + $final;
            $novo = $alvo >= $novo ? $alvo : $alvo + 100;
        }
        return round($novo / 100, 2);
    }
}
