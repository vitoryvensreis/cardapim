<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

/**
 * Traduz um produto daqui para o formato do iFood, sem chamar a API e sem mudar o cadastro.
 * Diz, para a tela de publicar, se o produto vai "pronto", "com ajuste" (e o que muda) ou "nao da" (e por que),
 * e entrega os ajustes que a publicacao usa: inclusos do combo na descricao e limites de cada grupo de escolha.
 *
 * O que vale no caixa, balcao, garcom e cardapio proprio continua igual: so a publicacao do iFood usa esta classe.
 */
final class TraducaoIfood
{
    /**
     * @param array<string,mixed> $p produto (nome, unidade_venda, imagem_path)
     * @param array<string,mixed>|null $combo de Combo::carregar() quando o produto e combo
     * @param list<array<string,mixed>> $grupos grupos de complementos do produto (Complementos::carregar)
     * @return array{situacao:string, motivos:list<string>} situacao: pronto | ajuste | nao
     */
    public static function avaliar(array $p, bool $meio, ?array $combo, array $grupos): array
    {
        if ($meio) {
            $r = PizzaIfood::avaliar($grupos);
            if ($r['situacao'] !== 'nao' && empty($p['imagem_path'])) {
                $r = ['situacao' => 'ajuste', 'motivos' => [...$r['motivos'], 'Sem foto: o iFood recomenda foto em todos os itens.']];
            }
            return $r;
        }
        if (($p['unidade_venda'] ?? 'un') !== 'un') {
            return ['situacao' => 'nao', 'motivos' => ['Vendido por quilo ou litro: o iFood de restaurante vende por unidade. Monte no Portal; o pedido já é reconhecido aqui.']];
        }
        $motivos = [];
        $grupos = array_values(array_filter($grupos, static fn (array $g): bool => !isset($g['meio']) && ($g['opcoes'] ?? []) !== []));
        if ($combo !== null) {
            if (($combo['fixos'] ?? []) !== []) {
                $motivos[] = 'Os itens que já vêm no combo aparecem na descrição do iFood.';
            }
            $limite = self::escolhasDoCombo($combo);
            $limites = self::limites($grupos, $combo);
            if ($limite !== null && $limites !== self::limites($grupos, ['maximo' => null] + $combo)) {
                if (count($grupos) === 1) {
                    $motivos[] = 'Limite do combo (' . $limite . ($limite === 1 ? ' escolha' : ' escolhas') . ') vira o máximo do grupo no iFood.';
                } else {
                    $partes = array_map(static fn (array $g): string => $g['nome'] . ' até ' . $limites[(int) $g['id']]['maximo'], $grupos);
                    $motivos[] = 'O iFood não tem limite total de escolhas. Para não passar de ' . $limite . ', lá fica: ' . implode(', ', $partes) . '.';
                }
                if (array_filter($limites, static fn (array $l): bool => $l['maximo'] === 0) !== []) {
                    $motivos[] = 'Grupo sem escolha disponível não aparece no iFood: aumente o limite total do combo se quiser oferecer.';
                }
            }
            foreach ($combo['grupos'] ?? [] as $g) {
                foreach ($g['opcoes'] ?? [] as $o) {
                    if (($o['maximo'] ?? null) !== null) {
                        $motivos[] = 'O iFood não tem limite por opção (ex.: ' . (string) $o['nome'] . '): vale o máximo do grupo.';
                        break 2;
                    }
                }
            }
        }
        if (empty($p['imagem_path'])) {
            $motivos[] = 'Sem foto: o iFood recomenda foto em todos os itens.';
        }
        return ['situacao' => $motivos === [] ? 'pronto' : 'ajuste', 'motivos' => $motivos];
    }

    /** Descricao no iFood: a do cadastro + os inclusos do combo ("Acompanha: 1x Hambúrguer, 1x Refrigerante."). @param array<string,mixed>|null $combo */
    public static function descricao(string $descricao, ?array $combo): string
    {
        $descricao = trim($descricao);
        $fixos = $combo['fixos'] ?? [];
        if ($fixos === []) {
            return $descricao;
        }
        $itens = implode(', ', array_map(static fn (array $f): string => (int) $f['quantidade'] . 'x ' . trim((string) $f['nome']), $fixos));
        $acompanha = 'Acompanha: ' . $itens . '.';
        return mb_substr($descricao === '' ? $acompanha : rtrim($descricao, '. ') . '. ' . $acompanha, 0, 1000);
    }

    /** Quantas escolhas o cliente pode fazer no combo: o limite total menos o que ja vem incluso (igual a Combo). null = sem limite. @param array<string,mixed>|null $combo */
    public static function escolhasDoCombo(?array $combo): ?int
    {
        if ($combo === null || ($combo['maximo'] ?? null) === null) {
            return null;
        }
        $inclusos = array_sum(array_map(static fn (array $f): int => (int) $f['quantidade'], $combo['fixos'] ?? []));
        return max(0, (int) $combo['maximo'] - $inclusos);
    }

    /**
     * Minimo e maximo de cada grupo no iFood. Produto comum: os do grupo. Combo: os do grupo DENTRO do combo e, como o iFood
     * nao tem limite total, os maximos sao repartidos para a soma nunca passar das escolhas do combo: cada grupo comeca no
     * minimo e recebe uma escolha por vez, na ordem, ate acabar. O limite nunca fica abaixo do minimo do grupo.
     * @param list<array<string,mixed>> $grupos @param array<string,mixed>|null $combo de Combo::carregar()
     * @return array<int, array{minimo:int, maximo:int}> id do grupo => limites
     */
    public static function limites(array $grupos, ?array $combo): array
    {
        $doCombo = [];
        foreach ($combo['grupos'] ?? [] as $g) {
            if (isset($g['id'], $g['minimo'], $g['maximo'])) {
                $doCombo[(int) $g['id']] = $g;
            }
        }
        $limites = [];
        foreach ($grupos as $g) {
            $fonte = $doCombo[(int) $g['id']] ?? $g;
            $limites[(int) $g['id']] = ['minimo' => (int) $fonte['minimo'], 'maximo' => (int) $fonte['maximo']];
        }
        $total = self::escolhasDoCombo($combo);
        if ($total === null || array_sum(array_column($limites, 'maximo')) <= $total) {
            return $limites;
        }
        $sobra = $total - array_sum(array_column($limites, 'minimo'));
        $partes = array_map(static fn (array $l): int => $l['minimo'], $limites);
        while ($sobra > 0) {
            foreach ($limites as $id => $l) {
                if ($sobra > 0 && $partes[$id] < $l['maximo']) {
                    $partes[$id]++;
                    $sobra--;
                }
            }
        }
        foreach ($limites as $id => $l) {
            $limites[$id]['maximo'] = $partes[$id];
        }
        return $limites;
    }
}
