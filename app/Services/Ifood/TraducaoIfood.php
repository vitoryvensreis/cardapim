<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

/**
 * Traduz um produto daqui para o formato do iFood, sem chamar a API e sem mudar o cadastro.
 * Diz, para a tela de publicar, se o produto vai "pronto", "com ajuste" (e o que muda) ou "nao da" (e por que),
 * e entrega os ajustes que a publicacao usa: inclusos do combo na descricao e limite do grupo de escolha.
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
            return ['situacao' => 'nao', 'motivos' => ['Meio a Meio: monte a pizza no Portal do Parceiro do iFood. Os pedidos chegam aqui e baixam o estoque de cada sabor.']];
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
            $escolha = count($grupos);
            $maximo = $combo['maximo'] ?? null;
            if ($maximo !== null && $escolha === 1) {
                $motivos[] = 'Limite do combo (' . (int) $maximo . ' escolhas) vira o máximo do grupo no iFood.';
            } elseif ($maximo !== null && $escolha > 1) {
                $motivos[] = 'O iFood não tem limite total de escolhas: no iFood vale o máximo de cada grupo.';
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

    /**
     * Maximo do grupo no iFood: com um so grupo de escolha no combo, o limite do combo vale para o grupo.
     * @param array<string,mixed> $grupo @param array<string,mixed>|null $combo
     */
    public static function maximoGrupo(array $grupo, ?array $combo, int $gruposDeEscolha): int
    {
        $max = (int) $grupo['maximo'];
        $limite = $combo['maximo'] ?? null;
        if ($limite !== null && $gruposDeEscolha === 1) {
            $max = max((int) $grupo['minimo'], min($max, (int) $limite));
        }
        return $max;
    }
}
