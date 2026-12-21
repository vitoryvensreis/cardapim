<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use PDO;

/** Promocoes das assinaturas (cupons do cadastro do restaurante). Regras em Services/Plataforma/PromocaoService. */
final class PromocaoRepository
{
    private const CAMPOS = 'p.id, p.nome, p.codigo, p.dias_gratis, p.desconto_tipo, p.desconto_valor, p.desconto_faturas,
        p.valida_ate, p.limite_usos, p.usos, p.ativo, p.criado_em';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Todas as promocoes, as ativas primeiro, com os nomes dos planos em que valem (vazio = todos os planos pagos)
     * e quantos restaurantes que usaram ja pagaram a 1a fatura.
     * @return list<array<string,mixed>>
     */
    public function listar(): array
    {
        return $this->db->query('SELECT ' . self::CAMPOS . ',
            (SELECT GROUP_CONCAT(CONCAT(pl.nome, \' \', pl.periodo) ORDER BY pl.valor SEPARATOR \', \') FROM promocao_planos pp JOIN planos pl ON pl.id = pp.plano_id WHERE pp.id_promocao = p.id) AS planos_nomes,
            (SELECT COUNT(DISTINCT a.id) FROM assinaturas a JOIN assinatura_faturas f ON f.id_assinatura = a.id AND f.status = \'paga\' WHERE a.id_promocao = p.id) AS pagantes
            FROM promocoes p ORDER BY p.ativo DESC, p.id DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $id, bool $travar = false): ?array
    {
        $q = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM promocoes p WHERE p.id = ?' . ($travar ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<string,mixed>|null */
    public function buscarPorCodigo(string $codigo): ?array
    {
        $q = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM promocoes p WHERE p.codigo = ?');
        $q->execute([$codigo]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** IDs dos planos em que a promocao vale (lista vazia = todos os planos pagos). @return list<int> */
    public function planos(int $id): array
    {
        $q = $this->db->prepare('SELECT plano_id FROM promocao_planos WHERE id_promocao = ? ORDER BY plano_id');
        $q->execute([$id]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    public function codigoEmUso(string $codigo, ?int $exceto): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM promocoes WHERE codigo = ? AND id <> ? LIMIT 1');
        $q->execute([$codigo, $exceto ?? 0]);
        return $q->fetchColumn() !== false;
    }

    /**
     * @param array{nome:string,codigo:string,dias_gratis:int,desconto_tipo:string,desconto_valor:string,desconto_faturas:int,valida_ate:?string,limite_usos:?int,ativo:int} $d
     * @param list<int> $planos
     */
    public function criar(array $d, array $planos, int $autor): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO promocoes (nome, codigo, dias_gratis, desconto_tipo, desconto_valor, desconto_faturas, valida_ate, limite_usos, ativo, criado_por)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$d['nome'], $d['codigo'], $d['dias_gratis'], $d['desconto_tipo'], $d['desconto_valor'], $d['desconto_faturas'],
                    $d['valida_ate'], $d['limite_usos'], $d['ativo'], $autor]);
            $id = (int) $this->db->lastInsertId();
            $this->gravarPlanos($id, $planos);
            $this->db->commit();
            return $id;
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * @param array{nome:string,codigo:string,dias_gratis:int,desconto_tipo:string,desconto_valor:string,desconto_faturas:int,valida_ate:?string,limite_usos:?int,ativo:int} $d
     * @param list<int> $planos
     */
    public function atualizar(int $id, array $d, array $planos): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE promocoes SET nome = ?, codigo = ?, dias_gratis = ?, desconto_tipo = ?, desconto_valor = ?, desconto_faturas = ?,
                valida_ate = ?, limite_usos = ?, ativo = ? WHERE id = ?')
                ->execute([$d['nome'], $d['codigo'], $d['dias_gratis'], $d['desconto_tipo'], $d['desconto_valor'], $d['desconto_faturas'],
                    $d['valida_ate'], $d['limite_usos'], $d['ativo'], $id]);
            $this->db->prepare('DELETE FROM promocao_planos WHERE id_promocao = ?')->execute([$id]);
            $this->gravarPlanos($id, $planos);
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    public function mudarAtivo(int $id, bool $ativo): void
    {
        $this->db->prepare('UPDATE promocoes SET ativo = ? WHERE id = ?')->execute([$ativo ? 1 : 0, $id]);
    }

    /** Conta um uso. Chamado dentro da transacao do cadastro, com a promocao travada (buscar(..., true)). */
    public function somarUso(int $id): void
    {
        $this->db->prepare('UPDATE promocoes SET usos = usos + 1 WHERE id = ?')->execute([$id]);
    }

    /** Usada por alguma assinatura (mesmo de restaurante ja excluido o contador fica): nao pode ser apagada. */
    public function foiUsada(int $id): bool
    {
        $q = $this->db->prepare('SELECT (SELECT usos FROM promocoes WHERE id = ?) > 0 OR EXISTS (SELECT 1 FROM assinaturas WHERE id_promocao = ?)');
        $q->execute([$id, $id]);
        return (bool) $q->fetchColumn();
    }

    public function excluir(int $id): void
    {
        $this->db->prepare('DELETE FROM promocoes WHERE id = ? AND usos = 0')->execute([$id]);
    }

    /**
     * Promocao com que o restaurante entrou (copia guardada na assinatura) e quantas faturas ja tiveram desconto.
     * @return array<string,mixed>|null
     */
    public function doRestaurante(int $idRestaurante): ?array
    {
        $q = $this->db->prepare('SELECT p.nome, p.codigo, a.promo_desconto_tipo AS desconto_tipo, a.promo_desconto_valor AS desconto_valor,
                a.promo_desconto_faturas AS desconto_faturas, a.promo_faturas_usadas AS faturas_usadas
            FROM assinaturas a JOIN promocoes p ON p.id = a.id_promocao
            WHERE a.id_restaurante = ? ORDER BY a.id DESC LIMIT 1');
        $q->execute([$idRestaurante]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param list<int> $planos */
    private function gravarPlanos(int $id, array $planos): void
    {
        $q = $this->db->prepare('INSERT INTO promocao_planos (id_promocao, plano_id) VALUES (?, ?)');
        foreach (array_unique($planos) as $plano) {
            $q->execute([$id, $plano]);
        }
    }
}
