<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Entrega\TextoLocal;
use Cardapim\Shared\Numero;

/**
 * Traduz um produto Meio a Meio para o item PIZZA do iFood (sem banco e sem API).
 * O iFood exige quatro grupos: tamanho (SIZE), massa (CRUST), borda (EDGE) e sabor (TOPPING).
 *
 * - Um produto Meio a Meio = um item com um tamanho; "fractions" = quantos sabores o cliente pode escolher.
 * - Cada sabor leva o preco da pizza INTEIRA daquele sabor. O iFood cobra o sabor mais caro (pedido real #7732, 24/12/2026).
 * - Regra "preco do proprio produto": o preco vai no tamanho e os sabores vao com zero.
 * - Borda: o grupo de complementos com "borda" no nome. Os outros grupos nao existem na pizza do iFood.
 * - Codigos (externalCode) sempre unicos por pizza: o iFood junta produtos com o mesmo codigo. DZ-S<pizza>-<sabor> e
 *   DZ-B<pizza>-<borda> voltam no pedido e sao reconhecidos por OpcoesIfood.
 */
final class PizzaIfood
{
    private const TAMANHOS = ['broto', 'mini', 'pequena', 'media', 'grande', 'gigante', 'familia'];

    /**
     * Pode ir para o iFood? O que muda? @param list<array<string,mixed>> $grupos Complementos::carregar (com o grupo do Meio a Meio)
     * @return array{situacao:string, motivos:list<string>} situacao: ajuste | pronto | nao
     */
    public static function avaliar(array $grupos): array
    {
        $meio = self::meio($grupos);
        if ($meio === null || ($meio['opcoes'] ?? []) === []) {
            return ['situacao' => 'nao', 'motivos' => ['Escolha os sabores deste Meio a Meio em Estoque antes de publicar.']];
        }
        $motivos = [];
        foreach ($grupos as $g) {
            if (isset($g['meio']) || ($g['opcoes'] ?? []) === []) {
                continue;
            }
            if (!self::ehBorda($g)) {
                if ((int) $g['minimo'] > 0) {
                    return ['situacao' => 'nao', 'motivos' => ['O grupo "' . $g['nome'] . '" é obrigatório, mas a pizza do iFood só aceita sabor e borda. Deixe o grupo opcional ou monte a pizza no Portal do Parceiro.']];
                }
                $motivos[] = 'O grupo "' . $g['nome'] . '" não aparece no iFood: a pizza de lá só aceita sabor e borda.';
            } elseif ((int) $g['maximo'] > 1) {
                $motivos[] = 'No iFood o cliente escolhe uma borda só.';
            }
        }
        $diferenca = self::diferencaDePreco($meio);
        if ($diferenca !== null) {
            $motivos[] = $diferenca;
        }
        return ['situacao' => $motivos === [] ? 'pronto' : 'ajuste', 'motivos' => $motivos];
    }

    /**
     * Corpo do PUT /items (sem item.id, categoria e status do item, que a publicacao completa).
     * @param array<string,mixed> $p produto (id, nome, descricao, codigo)
     * @param list<array<string,mixed>> $grupos Complementos::carregar
     * @param array{tipo:string, valor:float, arredondar:string} $regra regra de preco da loja no iFood
     * @param string $semente id do item no iFood: os ids dos complementos saem dele, sempre os mesmos
     * @return array{products:list<array<string,mixed>>, optionGroups:list<array<string,mixed>>, options:list<array<string,mixed>>}
     */
    public static function montar(array $p, array $grupos, array $regra, string $semente, string $idProduto, string $codigoItem, ?string $imagem): array
    {
        $meio = self::meio($grupos) ?? throw new \InvalidArgumentException('Produto sem sabores.');
        $id = (int) $p['id'];
        $uid = static fn (string $papel): string => self::uuid($semente . '|' . $papel);
        $proprio = ($meio['meio']['regra'] ?? '') === 'personalizado';
        $produtos = [];
        $opcoes = [];
        $gruposIfood = [];
        $incluir = static function (string $tipo, string $nome, array $lista) use (&$produtos, &$opcoes, &$gruposIfood, $uid): void {
            $ids = [];
            foreach ($lista as $ordem => $o) {
                $idOpcao = $uid('opcao|' . $o['chave']);
                $idProd = $uid('produto|' . $o['chave']);
                $produtos[] = ['id' => $idProd, 'name' => $o['nome'], 'description' => $o['descricao'] ?? '', 'externalCode' => $o['codigo']];
                $opcoes[] = ['id' => $idOpcao, 'productId' => $idProd, 'index' => $ordem, 'status' => $o['disponivel'] ? 'AVAILABLE' : 'UNAVAILABLE',
                    'price' => ['value' => $o['preco'], 'originalValue' => $o['preco']], 'externalCode' => $o['codigo']]
                    + (isset($o['fractions']) ? ['fractions' => $o['fractions']] : []);
                $ids[] = $idOpcao;
            }
            $gruposIfood[] = ['id' => $uid('grupo|' . $tipo), 'name' => $nome, 'status' => 'AVAILABLE', 'externalCode' => 'DZ-' . $tipo . '-' . substr($uid('grupo|' . $tipo), 0, 8),
                'optionGroupType' => $tipo, 'optionIds' => $ids];
        };

        $incluir('SIZE', 'Tamanho', [['chave' => 'tamanho', 'nome' => self::tamanho((string) $p['nome']), 'codigo' => 'DZ-M' . $id, 'disponivel' => true,
            'preco' => $proprio ? PrecoIfood::item((float) $p['preco'], $regra) : 0.0,
            'fractions' => range(max(1, (int) $meio['minimo']), max(1, (int) $meio['minimo'], (int) $meio['maximo']))]]);
        $incluir('CRUST', 'Massa', [['chave' => 'massa', 'nome' => 'Tradicional', 'codigo' => 'DZ-MASSA' . $id, 'disponivel' => true, 'preco' => 0.0]]);

        $bordas = [];
        $obrigatoria = false;
        foreach ($grupos as $g) {
            if (isset($g['meio']) || !self::ehBorda($g) || ($g['opcoes'] ?? []) === []) {
                continue;
            }
            $obrigatoria = $obrigatoria || (int) $g['minimo'] > 0;
            foreach ($g['opcoes'] as $o) {
                $bordas[] = ['chave' => 'borda|' . $o['id'], 'nome' => self::nomeBorda((string) $o['nome']), 'descricao' => (string) ($o['descricao'] ?? ''),
                    'codigo' => 'DZ-B' . $id . '-' . $o['id'], 'disponivel' => !empty($o['vendavel']), 'preco' => PrecoIfood::complemento((float) $o['preco'], $regra)];
            }
        }
        $jaTem = array_filter($bordas, static fn (array $b): bool => TextoLocal::chave($b['nome']) === 'tradicional') !== [];
        if ($bordas === [] || (!$obrigatoria && !$jaTem)) { // a borda e obrigatoria no iFood: "Tradicional" = sem recheio, sem custo
            array_unshift($bordas, ['chave' => 'sem-borda', 'nome' => 'Tradicional', 'codigo' => 'DZ-MBORDA' . $id, 'disponivel' => true, 'preco' => 0.0]);
        }
        $incluir('EDGE', 'Borda', $bordas);

        $incluir('TOPPING', 'Sabor', array_map(static fn (array $s): array => [
            'chave' => 'sabor|' . $s['id_produto'], 'nome' => (string) $s['nome'], 'descricao' => (string) ($s['descricao'] ?? ''),
            'codigo' => 'DZ-S' . $id . '-' . $s['id_produto'], 'disponivel' => !empty($s['vendavel']),
            // Preco da pizza inteira deste sabor: e o "preco do produto", entao a regra "+ R$" tambem vale.
            'preco' => $proprio ? 0.0 : PrecoIfood::item((int) $s['sabor_centavos'] / 100, $regra),
        ], $meio['opcoes']));

        array_unshift($produtos, array_filter([
            'id' => $idProduto, 'name' => (string) $p['nome'], 'description' => (string) ($p['descricao'] ?? ''), 'externalCode' => $codigoItem, 'imagePath' => $imagem,
            'optionGroups' => array_map(static fn (array $g): array => ['id' => $g['id'], 'min' => 1, 'max' => 1], $gruposIfood),
        ], static fn ($v): bool => $v !== null));
        return ['products' => $produtos, 'optionGroups' => $gruposIfood, 'options' => $opcoes];
    }

    /**
     * O iFood exige cada sabor ligado a todos os tamanhos, em todos os canais de venda (contextos) da loja.
     * Fica fora de montar(): os contextos vem da loja no iFood e nao sao mudanca de cadastro.
     * @param array{products:list<array<string,mixed>>, optionGroups:list<array<string,mixed>>, options:list<array<string,mixed>>} $cadastro
     * @param list<string> $contextos ex.: ['DEFAULT', 'WHITELABEL']
     * @return array{products:list<array<string,mixed>>, optionGroups:list<array<string,mixed>>, options:list<array<string,mixed>>}
     */
    public static function ligarAosTamanhos(array $cadastro, array $contextos): array
    {
        $ids = array_column($cadastro['optionGroups'], 'optionIds', 'optionGroupType');
        foreach ($cadastro['options'] as &$o) {
            if (!in_array($o['id'], $ids['TOPPING'] ?? [], true)) {
                continue;
            }
            foreach ($ids['SIZE'] ?? [] as $tamanho) {
                foreach ($contextos as $contexto) {
                    $o['contextModifiers'][] = ['parentOptionId' => $tamanho, 'catalogContext' => $contexto, 'status' => $o['status'],
                        'price' => $o['price'], 'externalCode' => $o['externalCode']];
                }
            }
        }
        unset($o);
        return $cadastro;
    }

    /** "Sabores de R$ 40,00 a R$ 50,00" no iFood, para a tela. @param list<array<string,mixed>> $grupos @param array{tipo:string, valor:float, arredondar:string} $regra */
    public static function faixa(array $grupos, array $regra, float $precoProduto): string
    {
        $meio = self::meio($grupos);
        if ($meio === null || $meio['opcoes'] === []) {
            return '';
        }
        $reais = static fn (float $v): string => Numero::reais(number_format($v, 2, '.', ''));
        if (($meio['meio']['regra'] ?? '') === 'personalizado') {
            return 'No iFood: ' . $reais(PrecoIfood::item($precoProduto, $regra));
        }
        $precos = array_map(static fn (array $s): float => PrecoIfood::item((int) $s['sabor_centavos'] / 100, $regra), $meio['opcoes']);
        return min($precos) === max($precos) ? 'No iFood: ' . $reais(min($precos)) : 'No iFood: sabores de ' . $reais(min($precos)) . ' a ' . $reais(max($precos));
    }

    /** Loja que cobra a media: mostra a diferenca com um exemplo real. @param array<string,mixed> $meio */
    private static function diferencaDePreco(array $meio): ?string
    {
        if (($meio['meio']['regra'] ?? '') !== 'fracionado' || (int) $meio['maximo'] < 2 || count($meio['opcoes']) < 2) {
            return null;
        }
        $sabores = $meio['opcoes'];
        usort($sabores, static fn (array $a, array $b): int => (int) $a['sabor_centavos'] <=> (int) $b['sabor_centavos']);
        $barato = $sabores[0];
        $caro = $sabores[count($sabores) - 1];
        if ((int) $barato['sabor_centavos'] === (int) $caro['sabor_centavos']) {
            return null;
        }
        $aqui = \Cardapim\Modules\Catalog\MeioAMeio::preco('fracionado', 0, [(int) $barato['sabor_centavos'], (int) $caro['sabor_centavos']]);
        $reais = static fn (int $c): string => 'R$ ' . number_format($c / 100, 2, ',', '.');
        return 'O iFood cobra o sabor mais caro; aqui você cobra a média. Ex.: ' . $barato['nome'] . ' + ' . $caro['nome'] . ' custa '
            . $reais($aqui) . ' aqui e ' . $reais((int) $caro['sabor_centavos']) . ' no iFood (sem contar o acréscimo da loja).';
    }

    /** @param list<array<string,mixed>> $grupos @return array<string,mixed>|null */
    private static function meio(array $grupos): ?array
    {
        foreach ($grupos as $g) {
            if (isset($g['meio'])) {
                return $g;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $g */
    private static function ehBorda(array $g): bool
    {
        return preg_match('/\bbordas?\b/u', TextoLocal::chave((string) $g['nome'])) === 1;
    }

    /** O iFood escreve "Borda" antes: "Borda de Cheddar" vai como "Cheddar". */
    private static function nomeBorda(string $nome): string
    {
        $curto = trim((string) preg_replace('/\A\s*borda\s+(de\s+|com\s+)?/iu', '', $nome));
        return $curto === '' ? trim($nome) : mb_strtoupper(mb_substr($curto, 0, 1)) . mb_substr($curto, 1);
    }

    private static function tamanho(string $nome): string
    {
        $palavras = preg_split('/[^\p{L}]+/u', $nome) ?: [];
        foreach ($palavras as $w) {
            if (in_array(TextoLocal::chave($w), self::TAMANHOS, true)) {
                return mb_strtoupper(mb_substr($w, 0, 1)) . mb_strtolower(mb_substr($w, 1));
            }
        }
        return 'Tamanho único';
    }

    /** UUID sempre igual para o mesmo texto: reenviar atualiza, nunca duplica. Formato v4: o iFood recusa outra versao. */
    private static function uuid(string $texto): string
    {
        $h = sha1('deliveryzim-pizza|' . $texto);
        return sprintf('%s-%s-4%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex((hexdec($h[16]) & 0x3) | 0x8), substr($h, 17, 3), substr($h, 20, 12));
    }
}
