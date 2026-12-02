<?php

declare(strict_types=1);

namespace Cardapim\Modules\Inventory;

use Cardapim\Shared\Esquema;
use PDO;

/**
 * Regra de venda: produto indisponivel se estiver arquivado, pausado manualmente,
 * se faltar qualquer insumo da ficha tecnica (ou o insumo estiver inativo) ou se um grupo de complementos
 * obrigatorio ficar sem opcoes para escolher.
 */
final class DisponibilidadeProdutos
{
    public const MOTIVO_ARQUIVADO = 'arquivado';
    public const MOTIVO_PAUSADO = 'pausado';
    public const MOTIVO_SEM_INSUMO = 'sem_insumo';
    public const MOTIVO_INSUMO_INATIVO = 'insumo_inativo';
    /** Grupo de complementos obrigatorio sem opcoes que possam ser vendidas (pausadas ou sem insumo). */
    public const MOTIVO_SEM_COMPLEMENTO = 'sem_complemento';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param list<int> $idsProdutos vazio = todos os produtos do restaurante
     * @return array<int, array{disponivel:bool, motivo:?string, porcoes:?int, restante:?int, unidade:string, faltando:list<string>}>
     *         porcoes = quantas unidades inteiras (ou quilos/litros inteiros) ainda podem ser vendidas;
     *         restante = quanto ainda pode ser vendido em milesimos (0,846 kg = 846); null = sem controle de estoque.
     *         Produto por peso fica indisponivel quando o que resta e menor que a venda minima (ou 1 g/1 ml).
     */
    public function verificar(int $idRestaurante, array $idsProdutos = [], bool $futuro = false): array
    {
        $sql = 'SELECT id, ativo, disponivel, controla_estoque, unidade_venda, venda_minima' . (Esquema::tem($this->db, 'agendamentos') ? ', permite_agendamento, agendamento_antecedencia_minutos, agendamento_prazo_maximo_minutos' : '') . ' FROM produtos WHERE id_restaurante = ?';
        $params = [$idRestaurante];
        if ($idsProdutos !== []) {
            $ids = array_values(array_unique(array_map('intval', $idsProdutos)));
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        $query = $this->db->prepare($sql);
        $query->execute($params);
        $produtos = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($produtos === []) {
            return [];
        }

        $controlados = array_map(static fn (array $p): int => (int) $p['id'], array_filter(
            $produtos,
            static fn (array $p): bool => (int) $p['controla_estoque'] === 1,
        ));
        $fichas = $this->fichas($idRestaurante, $controlados);

        $resultado = [];
        foreach ($produtos as $p) {
            $id = (int) $p['id'];
            $unidade = QuantidadeVenda::unidade($p['unidade_venda'] ?? 'un');
            $minimo = $unidade === 'un' ? 1000 : max(1, QuantidadeVenda::doBanco($p['venda_minima'] ?? null));
            $restante = null;
            $faltando = [];
            $motivo = null;
            $temControle = false;
            $pausaInsumo = false;
            if ((int) $p['controla_estoque'] === 1) {
                foreach ($fichas[$id] ?? [] as $item) {
                    $temControle = $temControle || ControleInsumo::contabiliza($item);
                    if ((int) $item['insumo_ativo'] !== 1) {
                        $pausaInsumo = $pausaInsumo || $item['insumo_excluido_em'] === null;
                        $motivo ??= self::MOTIVO_INSUMO_INATIVO;
                        $faltando[] = (string) $item['nome'];
                        $restante = 0;
                        continue;
                    }
                    if (!ControleInsumo::contabiliza($item)) {
                        continue;
                    }
                    // Quanto do produto (em milesimos da unidade de venda) este insumo ainda permite vender.
                    $estoque = max(0, Quantidade::paraMilesimos((string) $item['estoque_atual']));
                    $porUnidade = Quantidade::paraMilesimos((string) $item['quantidade']);
                    $cabe = $porUnidade > 0 ? intdiv($estoque * 1000, $porUnidade) : PHP_INT_MAX;
                    if ($unidade === 'un') {
                        $cabe -= $cabe % 1000; // por unidade: so unidades inteiras
                    }
                    if (!$futuro && $cabe < $minimo) {
                        $motivo ??= self::MOTIVO_SEM_INSUMO;
                        $faltando[] = (string) $item['nome'];
                    }
                    $restante = $restante === null ? $cabe : min($restante, $cabe);
                }
            }
            if (!$temControle) {
                $restante = null; // pausa nao cria um limite quantitativo para uma ficha livre
            }
            $porcoes = $restante === null ? null : intdiv($restante, 1000);
            if ((int) $p['disponivel'] !== 1) {
                $motivo = self::MOTIVO_PAUSADO;
            }
            if ((int) $p['ativo'] !== 1) {
                $motivo = self::MOTIVO_ARQUIVADO;
            }
            $resultado[$id] = [
                'disponivel' => $motivo === null,
                'motivo' => $motivo,
                'porcoes' => $porcoes,
                'restante' => $restante,
                'unidade' => $unidade,
                'faltando' => $faltando,
                'pausa_insumo' => $pausaInsumo,
                'permite_agendamento' => (int) ($p['permite_agendamento'] ?? 0) === 1,
                'agendamento_antecedencia_minutos' => (int) ($p['agendamento_antecedencia_minutos'] ?? 1440),
                'agendamento_prazo_maximo_minutos' => (int) ($p['agendamento_prazo_maximo_minutos'] ?? 43200),
            ];
        }
        $pausasFicha = array_map(static fn (array $d): bool => $d['pausa_insumo'], $resultado);
        foreach (\Cardapim\Modules\Catalog\Complementos::carregar($this->db, $idRestaurante, array_keys($resultado), $futuro) as $idProduto => $grupos) {
            $resultado[$idProduto]['pausa_insumo'] = $resultado[$idProduto]['pausa_insumo'] || \Cardapim\Modules\Catalog\Complementos::bloqueioPorPausa($grupos);
            if (($resultado[$idProduto]['disponivel'] ?? false) && \Cardapim\Modules\Catalog\Complementos::bloqueia($grupos)) {
                $resultado[$idProduto]['disponivel'] = false;
                $resultado[$idProduto]['motivo'] = self::MOTIVO_SEM_COMPLEMENTO;
                $resultado[$idProduto]['faltando'] = array_values(array_map(static fn (array $g): string => (string) $g['nome'],
                    array_filter($grupos, static fn (array $g): bool => \Cardapim\Modules\Catalog\Complementos::bloqueia([$g]))));
            }
        }
        // Combo: indisponivel se faltar item obrigatorio ou opcoes suficientes num grupo obrigatorio.
        foreach (\Cardapim\Modules\Catalog\Combo::carregar($this->db, $idRestaurante, array_keys($resultado), $futuro) as $idProduto => $combo) {
            // Para combos, vale o limite de escolhas do combo, nao o grupo original.
            $resultado[$idProduto]['pausa_insumo'] = !empty($pausasFicha[$idProduto]) || !empty($combo['pausa_insumo']);
            if (($resultado[$idProduto]['motivo'] ?? null) === self::MOTIVO_SEM_COMPLEMENTO && $combo['disponivel']) {
                $resultado[$idProduto]['disponivel'] = true; // o grupo e opcional dentro do combo
                $resultado[$idProduto]['motivo'] = null;
                $resultado[$idProduto]['faltando'] = [];
            }
            if (($resultado[$idProduto]['disponivel'] ?? false) && !$combo['disponivel']) {
                $resultado[$idProduto]['disponivel'] = false;
                $resultado[$idProduto]['motivo'] = self::MOTIVO_SEM_COMPLEMENTO;
                $resultado[$idProduto]['faltando'] = $combo['faltando'];
            }
        }
        return $resultado;
    }

    /** @return array<int, list<array<string,mixed>>> ficha tecnica por produto */
    private function fichas(int $idRestaurante, array $idsProdutos): array
    {
        if ($idsProdutos === []) {
            return [];
        }
        $flags = Esquema::tem($this->db, 'insumo_sem_controle')
            ? 'i.controla_estoque AS insumo_controla_estoque, pi.controla_estoque AS linha_controla_estoque, i.excluido_em AS insumo_excluido_em'
            : '1 AS insumo_controla_estoque, 1 AS linha_controla_estoque, NULL AS insumo_excluido_em';
        $query = $this->db->prepare(
            'SELECT pi.id_produto, pi.quantidade, i.nome, i.estoque_atual, i.ativo AS insumo_ativo, ' . $flags . '
             FROM produto_insumos pi
             JOIN insumos i ON i.id = pi.id_insumo AND i.id_restaurante = pi.id_restaurante
             WHERE pi.id_restaurante = ? AND pi.id_produto IN (' . implode(',', array_fill(0, count($idsProdutos), '?')) . ')
             ORDER BY pi.id_produto, i.nome'
        );
        $query->execute([$idRestaurante, ...$idsProdutos]);
        $fichas = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fichas[(int) $row['id_produto']][] = $row;
        }
        return $fichas;
    }
}
