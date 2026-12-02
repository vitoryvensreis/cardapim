<?php

declare(strict_types=1);

namespace Cardapim\Modules\Inventory;

use Cardapim\Shared\Esquema;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Baixa de insumos pela ficha tecnica quando um pedido e feito.
 *
 * - Tudo ou nada: se faltar qualquer insumo, nada e baixado (EstoqueInsuficiente).
 * - Estoque nunca fica negativo (regra do produto + CHECK no banco).
 * - Linhas de insumo travadas (SELECT ... FOR UPDATE, ordem por id) para vendas simultaneas.
 * - Retorna o consumo exato: o modulo de pedidos deve guardar esse retorno no item do pedido
 *   para devolver o estoque no cancelamento e para nao baixar o mesmo pedido duas vezes.
 */
final class BaixaEstoque
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param array<int,int> $itens id_produto => quantidade vendida em UNIDADES inteiras (> 0)
     * @return array<int,string> consumo por insumo: id_insumo => quantidade baixada ("0.240")
     * @throws EstoqueInsuficiente|InvalidArgumentException
     */
    public function baixar(int $idRestaurante, array $itens): array
    {
        foreach ($itens as $idProduto => $quantidade) {
            if (!is_int($quantidade) || $quantidade < 1 || $quantidade > 10000) {
                throw new InvalidArgumentException('Itens do pedido invalidos.');
            }
            $itens[$idProduto] = $quantidade * 1000;
        }
        return $this->baixarMilesimos($idRestaurante, $itens);
    }

    /**
     * Venda por peso: quantidade em milesimos (2 un = 2000; 0,846 kg = 846). A ficha tecnica vale para
     * 1 unidade de venda (1 un, 1 kg ou 1 L): o consumo e proporcional, arredondado ao milesimo.
     * @param array<int,int> $itens id_produto => milesimos vendidos
     * @param array<int,int> $extras id_insumo => milesimos potenciais; zero identifica dependencia sem baixa.
     * O mapa de necessidade inclui todas as dependencias; somente valores positivos efetivos sao baixados.
     * @return array<int,string> consumo por insumo
     * @throws EstoqueInsuficiente|InvalidArgumentException
     */
    public function baixarMilesimos(int $idRestaurante, array $itens, array $extras = []): array
    {
        $itens = $this->validarItens($itens);
        if ($itens === [] && $extras === []) {
            throw new InvalidArgumentException('Pedido sem itens.');
        }
        foreach ($extras as $idInsumo => $milesimos) {
            if (!is_int($idInsumo) || $idInsumo < 1 || !is_int($milesimos) || $milesimos < 0 || $milesimos > 999_999_999_999) {
                throw new InvalidArgumentException('Complementos do pedido invalidos.');
            }
        }
        return $this->emTransacao(function () use ($idRestaurante, $itens, $extras): array {
            $necessidade = $this->necessidade($idRestaurante, $itens);
            foreach ($extras as $idInsumo => $milesimos) {
                $necessidade[$idInsumo] = ($necessidade[$idInsumo] ?? 0) + $milesimos;
            }
            ksort($necessidade); // mesma ordem de travamento em todas as vendas: evita deadlock
            if ($necessidade === []) {
                return [];
            }
            $insumos = $this->travarInsumos($idRestaurante, array_keys($necessidade));

            $faltas = [];
            foreach ($necessidade as $idInsumo => $milesimos) {
                $insumo = $insumos[$idInsumo] ?? null;
                // Controle geral e lido sob a mesma trava da pausa e da baixa.
                if ($insumo !== null && (int) ($insumo['controla_estoque'] ?? 1) !== 1) {
                    $milesimos = $necessidade[$idInsumo] = 0;
                }
                $saldo = $insumo !== null ? Quantidade::paraMilesimos((string) $insumo['estoque_atual']) : 0;
                if ($insumo === null || (int) $insumo['ativo'] !== 1 || $saldo < $milesimos) {
                    $unidade = UnidadeMedida::tryFrom((string) ($insumo['unidade'] ?? 'un')) ?? UnidadeMedida::Unidade;
                    $faltas[] = [
                        'id_insumo' => $idInsumo,
                        'nome' => (string) ($insumo['nome'] ?? 'Insumo'),
                        'necessario' => $unidade->formatar($milesimos),
                        'disponivel' => $unidade->formatar(max($saldo, 0)),
                        'unidade' => $unidade->value,
                    ];
                }
            }
            if ($faltas !== []) {
                throw new EstoqueInsuficiente($faltas);
            }

            $update = $this->db->prepare(
                'UPDATE insumos SET estoque_atual = estoque_atual - ?
                 WHERE id = ? AND id_restaurante = ? AND estoque_atual >= ?'
            );
            $consumo = [];
            foreach ($necessidade as $idInsumo => $milesimos) {
                if ($milesimos === 0) {
                    continue; // dependencia validada, sem movimento de estoque
                }
                $decimal = Quantidade::paraDecimal($milesimos);
                $update->execute([$decimal, $idInsumo, $idRestaurante, $decimal]);
                if ($update->rowCount() !== 1) {
                    // Nao deveria ocorrer com a linha travada; garante o tudo ou nada.
                    throw new EstoqueInsuficiente([[
                        'id_insumo' => $idInsumo, 'nome' => (string) $insumos[$idInsumo]['nome'],
                        'necessario' => $decimal, 'disponivel' => (string) $insumos[$idInsumo]['estoque_atual'],
                        'unidade' => (string) $insumos[$idInsumo]['unidade'],
                    ]]);
                }
                $consumo[$idInsumo] = $decimal;
            }
            return $consumo;
        });
    }

    /**
     * Calcula o consumo futuro sem baixar nem exigir saldo. Preserva a composicao no pedido.
     * Produtos e dependencias pausadas/arquivadas continuam bloqueados.
     * @param array<int,int> $itens id_produto => milesimos vendidos
     * @param array<int,int> $extras id_insumo => milesimos potenciais
     * @return array<int,int> necessidade por insumo, inclusive dependencias de quantidade zero
     */
    public function planejarMilesimos(int $idRestaurante, array $itens, array $extras = []): array
    {
        $itens = $this->validarItens($itens);
        if ($itens === [] && $extras === []) {
            throw new InvalidArgumentException('Pedido sem itens.');
        }
        foreach ($extras as $idInsumo => $milesimos) {
            if (!is_int($idInsumo) || $idInsumo < 1 || !is_int($milesimos) || $milesimos < 0 || $milesimos > 999_999_999_999) {
                throw new InvalidArgumentException('Complementos do pedido invalidos.');
            }
        }
        return $this->emTransacao(function () use ($idRestaurante, $itens, $extras): array {
            $necessidade = $this->necessidade($idRestaurante, $itens);
            foreach ($extras as $idInsumo => $milesimos) {
                $necessidade[$idInsumo] = ($necessidade[$idInsumo] ?? 0) + $milesimos;
            }
            if ($necessidade === []) {
                return [];
            }
            ksort($necessidade);
            $insumos = $this->travarInsumos($idRestaurante, array_keys($necessidade));
            foreach ($necessidade as $idInsumo => $milesimos) {
                $insumo = $insumos[$idInsumo] ?? null;
                if ($insumo === null || (int) $insumo['ativo'] !== 1 || $milesimos > 999_999_999_999) {
                    throw new InvalidArgumentException('A encomenda possui um insumo indisponível ou inválido.');
                }
                if ((int) ($insumo['controla_estoque'] ?? 1) !== 1) {
                    $necessidade[$idInsumo] = 0;
                }
            }
            return $necessidade;
        });
    }

    /**
     * Consome a ficha congelada quando a encomenda e liberada. O chamador trava o pedido
     * e registra o consumo na mesma transacao para impedir uma segunda baixa.
     * @param array<int,int> $necessidade
     * @return array<int,string>
     */
    public function baixarPlanejado(int $idRestaurante, array $necessidade): array
    {
        if ($necessidade === []) {
            return [];
        }
        return $this->baixarMilesimos($idRestaurante, [], $necessidade);
    }

    /**
     * Devolve ao estoque o consumo retornado por baixar() (ex.: pedido cancelado).
     * @param array<int,string> $consumo id_insumo => quantidade
     */
    public function devolver(int $idRestaurante, array $consumo): void
    {
        $this->emTransacao(function () use ($idRestaurante, $consumo): void {
            $update = $this->db->prepare(
                'UPDATE insumos SET estoque_atual = estoque_atual + ? WHERE id = ? AND id_restaurante = ?'
            );
            ksort($consumo);
            foreach ($consumo as $idInsumo => $quantidade) {
                $milesimos = Quantidade::paraMilesimos((string) $quantidade);
                if ($milesimos <= 0) {
                    throw new InvalidArgumentException('Quantidade de devolucao invalida.');
                }
                $update->execute([Quantidade::paraDecimal($milesimos), (int) $idInsumo, $idRestaurante]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('Insumo nao pertence a este restaurante.');
                }
            }
        });
    }

    /** @return array<int,int> */
    private function validarItens(array $itens): array
    {
        $validos = [];
        foreach ($itens as $idProduto => $quantidade) {
            if (!is_int($idProduto) || $idProduto < 1 || !is_int($quantidade) || $quantidade < 1 || $quantidade > 10000000) {
                throw new InvalidArgumentException('Itens do pedido invalidos.');
            }
            $validos[$idProduto] = $quantidade;
        }
        return $validos;
    }

    /**
     * Soma o que cada insumo precisa para todos os itens (milesimos).
     * Produtos de outro restaurante, arquivados ou pausados recusam a venda.
     * @return array<int,int>
     */
    private function necessidade(int $idRestaurante, array $itens): array
    {
        if ($itens === []) {
            return [];
        }
        $ids = array_keys($itens);
        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $produtos = $this->db->prepare(
            "SELECT id, nome, ativo, disponivel, controla_estoque FROM produtos
             WHERE id_restaurante = ? AND id IN ($marcadores)"
        );
        $produtos->execute([$idRestaurante, ...$ids]);
        $encontrados = [];
        foreach ($produtos->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if ((int) $p['ativo'] !== 1 || (int) $p['disponivel'] !== 1) {
                throw new InvalidArgumentException('Produto indisponivel para venda: ' . $p['nome'] . '.');
            }
            $encontrados[(int) $p['id']] = (int) $p['controla_estoque'] === 1;
        }
        if (count($encontrados) !== count($ids)) {
            throw new InvalidArgumentException('Produto nao encontrado neste restaurante.');
        }

        $controlados = array_keys(array_filter($encontrados));
        if ($controlados === []) {
            return [];
        }
        $marcadores = implode(',', array_fill(0, count($controlados), '?'));
        $flag = Esquema::tem($this->db, 'insumo_sem_controle') ? 'controla_estoque' : '1';
        $ficha = $this->db->prepare(
            "SELECT id_produto, id_insumo, quantidade, $flag AS linha_controla_estoque FROM produto_insumos
             WHERE id_restaurante = ? AND id_produto IN ($marcadores)"
        );
        $ficha->execute([$idRestaurante, ...$controlados]);
        $necessidade = [];
        foreach ($ficha->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $idInsumo = (int) $linha['id_insumo'];
            $porUnidade = (int) $linha['linha_controla_estoque'] === 1
                ? Quantidade::paraMilesimos((string) $linha['quantidade']) : 0;
            // milesimos do insumo por unidade de venda x milesimos vendidos / 1000 (meio milesimo para cima).
            $necessidade[$idInsumo] = ($necessidade[$idInsumo] ?? 0) + intdiv($porUnidade * $itens[(int) $linha['id_produto']] + 500, 1000);
        }
        // Zeros permanecem como dependencias: precisam passar pela validacao de pausa.
        ksort($necessidade); // mesma ordem de travamento em todas as vendas: evita deadlock
        return $necessidade;
    }

    /** @return array<int,array<string,mixed>> */
    private function travarInsumos(int $idRestaurante, array $ids): array
    {
        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        // FOR UPDATE no MySQL; o SQLite (testes locais) ja trava o banco inteiro na transacao.
        $trava = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $flag = Esquema::tem($this->db, 'insumo_sem_controle') ? 'controla_estoque' : '1';
        $query = $this->db->prepare(
            "SELECT id, nome, unidade, estoque_atual, ativo, $flag AS controla_estoque FROM insumos
             WHERE id_restaurante = ? AND id IN ($marcadores) ORDER BY id" . $trava
        );
        $query->execute([$idRestaurante, ...$ids]);
        $insumos = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $insumos[(int) $row['id']] = $row;
        }
        return $insumos;
    }

    /** Usa a transacao do chamador (ex.: criacao do pedido) ou abre uma propria. */
    private function emTransacao(callable $operacao): mixed
    {
        if ($this->db->inTransaction()) {
            return $operacao();
        }
        $this->db->beginTransaction();
        try {
            $resultado = $operacao();
            $this->db->commit();
            return $resultado;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }
}
