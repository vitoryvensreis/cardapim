<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Entrega\TextoLocal;
use Cardapim\Modules\Inventory\ControleInsumo;

/**
 * Reconhece as escolhas (options) de um item que chegou do iFood, para baixar o estoque certo.
 * Funcoes puras (sem banco): recebem o que ja foi carregado do cadastro e as opcoes de PedidoIfood.
 *
 * - sabores(): pizza Meio a Meio. Separa os sabores de tamanho, massa e borda; respeita a fracao de cada sabor
 *   (nome "2/3 Calabresa" ou quantidade 2) e devolve os nao reconhecidos (o pedido entra, com aviso).
 * - complementos(): complementos e bordas. Baixam a ficha tecnica de cada um, vezes a quantidade.
 *
 * Usado SO pela importacao de pedidos do iFood. O cardapio proprio, o caixa e o garcom nao passam por aqui.
 */
final class OpcoesIfood
{
    /** Grupo de tamanho ou massa da pizza do iFood: nao baixa estoque nem gera aviso. */
    private const GRUPO_IGNORADO = '/\b(tamanho|tamanhos|massa|massas)\b/u';
    private const TIPOS_IGNORADOS = ['SIZE', 'CRUST'];
    /** Pizza do iFood: massa e borda chegam juntas numa opcao so ("Massa Tradicional + Borda Cheddar"). */
    private const MASSA_E_BORDA = '~\A\s*massa\b.*?\+\s*(\S.*)\z~iu';
    /** Borda sem recheio: nao baixa nada e nao precisa de aviso. */
    private const BORDA_SIMPLES = '/\A(sem borda|(borda )?(tradicional|normal|simples|comum))\z/u';
    private const GRUPO_SABOR = '/\bsabor(es)?\b/u';

    /**
     * @param array<string,mixed> $grupo grupo "Sabores" de MeioAMeio::carregar()
     * @param list<array<string,mixed>> $opcoes opcoes do item (PedidoIfood: codigo, nome, quantidade, grupo, tipo)
     * @return array{sabores: array<int,int>, resto: list<array<string,mixed>>, nao_reconhecidos: list<string>}
     *   sabores: id do produto sabor => milesimos por unidade (soma 1000 quando todos sao reconhecidos);
     *   resto: opcoes que nao sao sabor, tamanho nem massa (borda, adicionais), para complementos().
     */
    public static function sabores(array $grupo, array $opcoes): array
    {
        $porCodigo = [];
        $porNome = [];
        foreach ($grupo['opcoes'] ?? [] as $o) {
            $idProduto = (int) $o['id_produto'];
            $porCodigo['dz-p' . $idProduto] = $idProduto;
            if (($o['codigo'] ?? null) !== null && $o['codigo'] !== '') {
                $porCodigo[mb_strtolower((string) $o['codigo'])] = $idProduto;
            }
            $porNome[TextoLocal::chave((string) $o['nome'])] = $idProduto;
        }

        $pesos = [];      // [id do produto|null, peso, nome]
        $resto = [];
        foreach (array_map(self::soBorda(...), $opcoes) as $op) {
            if (self::ignorar($op)) {
                continue;
            }
            $codigo = mb_strtolower(trim((string) ($op['codigo'] ?? '')));
            [$fracao, $nomeLimpo] = self::fracaoDoNome((string) ($op['nome'] ?? ''));
            // DZ-S<pizza>-<sabor>: pizza publicada pelo Deliveryzim (PizzaIfood).
            $codigo = (string) preg_replace('/\Adz-s\d+-(\d+)\z/', 'dz-p$1', $codigo);
            $id = $codigo !== '' ? ($porCodigo[$codigo] ?? null) : null;
            $id ??= $porNome[TextoLocal::chave($nomeLimpo)] ?? null;
            $ehSabor = $id !== null || self::grupoDeSabor($op);
            if (!$ehSabor) {
                $resto[] = $op;
                continue;
            }
            $peso = $fracao ?? (float) max(1, (int) ($op['quantidade'] ?? 1));
            $pesos[] = [$id, $peso, $nomeLimpo !== '' ? $nomeLimpo : 'Sabor'];
        }

        $total = array_sum(array_column($pesos, 1));
        $sabores = [];
        $naoReconhecidos = [];
        if ($total > 0) {
            $reconhecidos = array_values(array_filter($pesos, static fn (array $p): bool => $p[0] !== null));
            $alvo = (int) round(1000 * array_sum(array_column($reconhecidos, 1)) / $total);
            foreach (self::repartir(array_column($reconhecidos, 1), $alvo) as $i => $mil) {
                $id = (int) $reconhecidos[$i][0];
                $sabores[$id] = ($sabores[$id] ?? 0) + $mil;
            }
            foreach ($pesos as $p) {
                if ($p[0] === null) {
                    $naoReconhecidos[] = $p[2];
                }
            }
        }
        return ['sabores' => $sabores, 'resto' => $resto, 'nao_reconhecidos' => array_values(array_unique($naoReconhecidos))];
    }

    /**
     * Consumo de insumos dos complementos escolhidos (por unidade do item).
     * @param list<array<string,mixed>> $grupos grupos do produto (Complementos::carregar, sem o grupo do Meio a Meio)
     * @param list<array<string,mixed>> $opcoes opcoes do item (PedidoIfood)
     * @return array{insumos: array<int,int>, nao_reconhecidos: list<string>} id do insumo => milesimos por unidade
     */
    public static function complementos(array $grupos, array $opcoes): array
    {
        $porId = [];
        $porCodigo = [];
        $porNome = [];
        foreach ($grupos as $g) {
            if (isset($g['meio'])) {
                continue;
            }
            foreach ($g['opcoes'] ?? [] as $o) {
                $porId[(int) $o['id']] = $o;
                if (($o['codigo'] ?? null) !== null && $o['codigo'] !== '') {
                    $porCodigo[mb_strtolower((string) $o['codigo'])] = $o;
                }
                $chave = TextoLocal::chave((string) $o['nome']);
                // Mesmo nome em dois grupos (ex.: "Bacon" em dois lanches): pelo nome so quando e unico.
                $porNome[$chave] = isset($porNome[$chave]) && $porNome[$chave]['id'] !== $o['id'] ? false : $o;
            }
        }
        $insumos = [];
        $naoReconhecidos = [];
        foreach (array_map(self::soBorda(...), $opcoes) as $op) {
            if (self::ignorar($op)) {
                continue;
            }
            $codigo = trim((string) ($op['codigo'] ?? ''));
            $o = preg_match('/\ADZ-(?:C|B\d+-)(\d+)\z/i', $codigo, $m) === 1 ? ($porId[(int) $m[1]] ?? null) : null;
            $o ??= $codigo !== '' ? ($porCodigo[mb_strtolower($codigo)] ?? null) : null;
            $chave = TextoLocal::chave(self::fracaoDoNome((string) ($op['nome'] ?? ''))[1]);
            $o ??= ($porNome[$chave] ?? null) ?: null;
            if ($o === null && !empty($op['borda'])) { // "Borda Cheddar" no iFood, "Cheddar" aqui (ou o contrario)
                $curta = preg_replace('/\Aborda (de |com )?/u', '', $chave);
                foreach ([$curta, 'borda ' . $curta, 'borda de ' . $curta] as $tentativa) {
                    $o ??= ($porNome[$tentativa] ?? null) ?: null;
                }
            }
            if ($o === null) {
                if (!empty($op['borda']) && preg_match(self::BORDA_SIMPLES, $chave) === 1) {
                    continue;
                }
                $naoReconhecidos[] = trim((string) ($op['nome'] ?? 'Complemento'));
                continue;
            }
            $qtd = max(1, (int) ($op['quantidade'] ?? 1));
            foreach ($o['ficha'] ?? [] as $f) {
                $id = (int) $f['id_insumo'];
                $insumos[$id] = ($insumos[$id] ?? 0) + ControleInsumo::consumoPotencial($f) * $qtd;
            }
        }
        return ['insumos' => $insumos, 'nao_reconhecidos' => array_values(array_unique($naoReconhecidos))];
    }

    /**
     * O item parece uma pizza por sabores? So com sinal claro: fracao no nome ("1/2 Calabresa"), grupo de sabores,
     * "Massa X + Borda Y" numa opcao so (formato de toda pizza do iFood) ou codigo de sabor publicado por aqui.
     * Evita confundir um lanche que tem um complemento com o mesmo nome de um sabor.
     * @param list<array<string,mixed>> $opcoes
     */
    public static function temSabores(array $opcoes): bool
    {
        foreach ($opcoes as $op) {
            if (self::grupoDeSabor($op) || self::fracaoDoNome((string) ($op['nome'] ?? ''))[0] !== null
                || preg_match(self::MASSA_E_BORDA, (string) ($op['nome'] ?? '')) === 1
                || preg_match('/\Adz-s\d+-\d+\z/i', trim((string) ($op['codigo'] ?? ''))) === 1) {
                return true;
            }
        }
        return false;
    }

    /** "Massa Tradicional + Borda Cheddar" vira so a borda (a massa nao baixa nada). @param array<string,mixed> $op @return array<string,mixed> */
    private static function soBorda(array $op): array
    {
        if (preg_match(self::MASSA_E_BORDA, (string) ($op['nome'] ?? ''), $m) !== 1) {
            return $op;
        }
        $codigo = (string) ($op['codigo'] ?? '');
        return ['nome' => trim($m[1]), 'grupo' => 'Borda', 'tipo' => 'EDGE', 'borda' => true, 'codigo' => str_starts_with(strtoupper($codigo), 'DZ-M') ? null : ($op['codigo'] ?? null)] + $op;
    }

    /** Tamanho, massa ou o proprio tamanho publicado pelo Deliveryzim (DZ-M): nao baixa nada. @param array<string,mixed> $op */
    private static function ignorar(array $op): bool
    {
        $codigo = strtoupper(trim((string) ($op['codigo'] ?? '')));
        if (preg_match('/\ADZ-M(\d+|ASSA\d*|BORDA\d*)\z/', $codigo) === 1 || in_array((string) ($op['tipo'] ?? ''), self::TIPOS_IGNORADOS, true)) {
            return true;
        }
        return preg_match(self::GRUPO_IGNORADO, TextoLocal::chave((string) ($op['grupo'] ?? ''))) === 1;
    }

    /** @param array<string,mixed> $op */
    private static function grupoDeSabor(array $op): bool
    {
        return (string) ($op['tipo'] ?? '') === 'TOPPING'
            || preg_match(self::GRUPO_SABOR, TextoLocal::chave((string) ($op['grupo'] ?? ''))) === 1;
    }

    /**
     * "2/3 Calabresa" => [0.666..., "Calabresa"]; "Calabresa" => [null, "Calabresa"].
     * @return array{0:?float, 1:string}
     */
    private static function fracaoDoNome(string $nome): array
    {
        if (preg_match('~\A\s*(\d{1,2})\s*/\s*(\d{1,2})\s+(.+)\z~u', $nome, $m) === 1 && (int) $m[2] > 0 && (int) $m[1] > 0 && (int) $m[1] <= (int) $m[2]) {
            return [(int) $m[1] / (int) $m[2], trim($m[3])];
        }
        return [null, trim($nome)];
    }

    /**
     * Divide $alvo milesimos na proporcao dos pesos, ao milesimo, sem perder nada (maiores restos).
     * @param list<float> $pesos
     * @return list<int>
     */
    private static function repartir(array $pesos, int $alvo): array
    {
        $soma = array_sum($pesos);
        if ($pesos === [] || $soma <= 0) {
            return [];
        }
        $partes = [];
        $restos = [];
        foreach ($pesos as $i => $p) {
            $exato = $alvo * $p / $soma;
            $partes[$i] = (int) floor($exato);
            $restos[$i] = $exato - $partes[$i];
        }
        arsort($restos);
        foreach (array_keys($restos) as $i) {
            if (array_sum($partes) >= $alvo) {
                break;
            }
            $partes[$i]++;
        }
        return $partes;
    }
}
