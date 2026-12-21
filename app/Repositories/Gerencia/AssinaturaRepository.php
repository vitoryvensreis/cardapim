<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

use PDO;

/**
 * Assinaturas do restaurante (historico completo, uma linha por periodo/plano contratado) e as faturas geradas
 * pelo Asaas da plataforma. Toda consulta filtra pelo restaurante.
 */
final class AssinaturaRepository
{
    private const CAMPOS = 'a.id, a.id_restaurante, a.plano_id, p.nome AS plano_nome, p.descricao AS plano_descricao, a.valor, a.periodo, a.status,
        a.inicio_em, a.vence_em, a.cancelada_em, a.encerrada_em, a.ambiente, a.asaas_cliente_id, a.asaas_assinatura_id, a.cobranca_erro, a.criado_em,
        a.id_promocao, a.promo_desconto_tipo, a.promo_desconto_valor, a.promo_desconto_faturas, a.promo_faturas_usadas';

    public function __construct(private readonly PDO $db)
    {
    }

    /** Assinatura vigente (aguardando, ativa ou cancelada ainda dentro do periodo pago). @return array<string,mixed>|null */
    public function vigente(int $idRestaurante): ?array
    {
        $query = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM assinaturas a JOIN planos p ON p.id = a.plano_id
            WHERE a.id_restaurante = ? AND a.status IN (\'aguardando\', \'ativa\', \'cancelada\') ORDER BY a.id DESC LIMIT 1');
        $query->execute([$idRestaurante]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $id): ?array
    {
        $query = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM assinaturas a JOIN planos p ON p.id = a.plano_id WHERE a.id = ?');
        $query->execute([$id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Assinatura dona de uma assinatura do Asaas (a mais recente: trocar de plano reaproveita a do Asaas). @return array<string,mixed>|null */
    public function porAsaas(string $ambiente, string $asaasId): ?array
    {
        $query = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM assinaturas a JOIN planos p ON p.id = a.plano_id
            WHERE a.ambiente = ? AND a.asaas_assinatura_id = ? ORDER BY a.id DESC LIMIT 1');
        $query->execute([$ambiente, $asaasId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Cliente ja cadastrado no Asaas para este restaurante (reaproveitado ao assinar de novo). */
    public function clienteAsaas(int $idRestaurante, string $ambiente): ?string
    {
        $query = $this->db->prepare('SELECT asaas_cliente_id FROM assinaturas WHERE id_restaurante = ? AND ambiente = ? AND asaas_cliente_id IS NOT NULL ORDER BY id DESC LIMIT 1');
        $query->execute([$idRestaurante, $ambiente]);
        $id = $query->fetchColumn();
        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return list<array<string,mixed>> */
    public function historico(int $idRestaurante, int $limite = 24): array
    {
        $query = $this->db->prepare('SELECT ' . self::CAMPOS . ' FROM assinaturas a JOIN planos p ON p.id = a.plano_id
            WHERE a.id_restaurante = ? ORDER BY a.id DESC LIMIT ' . max(1, min(100, $limite)));
        $query->execute([$idRestaurante]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Trava a linha do restaurante para alterar (evita dois cliques criando duas assinaturas). Chamar em transacao. */
    public function travarRestaurante(int $idRestaurante, string $sufixoTrava): void
    {
        $this->db->prepare('SELECT id FROM restaurantes WHERE id = ?' . $sufixoTrava)->execute([$idRestaurante]);
    }

    /**
     * @param array{plano_id:int,valor:string,periodo:string,inicio_em:string,vence_em:?string,status?:string,
     *   ambiente?:?string,asaas_cliente_id?:?string,asaas_assinatura_id?:?string} $d
     */
    public function criar(int $idRestaurante, array $d): int
    {
        // Promocao (cupom do cadastro): copia do beneficio. Editar a promocao depois nao muda esta assinatura.
        $p = $d['promocao'] ?? null;
        $this->db->prepare('INSERT INTO assinaturas (id_restaurante, plano_id, valor, periodo, status, inicio_em, vence_em, ambiente, asaas_cliente_id, asaas_assinatura_id,
                id_promocao, promo_desconto_tipo, promo_desconto_valor, promo_desconto_faturas)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$idRestaurante, $d['plano_id'], $d['valor'], $d['periodo'], $d['status'] ?? 'ativa', $d['inicio_em'], $d['vence_em'],
                $d['ambiente'] ?? null, $d['asaas_cliente_id'] ?? null, $d['asaas_assinatura_id'] ?? null,
                $p !== null ? (int) $p['id'] : null, $p['desconto_tipo'] ?? 'nenhum', $p['desconto_valor'] ?? '0.00', (int) ($p['desconto_faturas'] ?? 0)]);
        $id = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE restaurantes SET plano_id = ? WHERE id = ?')->execute([$d['plano_id'], $idRestaurante]);
        return $id;
    }

    public function mudarStatus(int $idRestaurante, int $id, string $status, string $agora): void
    {
        $sql = match ($status) {
            'ativa' => 'UPDATE assinaturas SET status = \'ativa\', cancelada_em = NULL WHERE id = ? AND id_restaurante = ?',
            'cancelada' => 'UPDATE assinaturas SET status = \'cancelada\', cancelada_em = ? WHERE id = ? AND id_restaurante = ?',
            'encerrada' => 'UPDATE assinaturas SET status = \'encerrada\', encerrada_em = ? WHERE id = ? AND id_restaurante = ?',
            default => throw new \InvalidArgumentException('Status invalido.'),
        };
        $this->db->prepare($sql)->execute($status === 'ativa' ? [$id, $idRestaurante] : [$agora, $id, $idRestaurante]);
    }

    /** Liga (ou desliga, com nulls) a assinatura do Cardapim a do Asaas. $erro = motivo de nao ter gerado a cobranca. */
    public function salvarAsaas(int $id, ?string $ambiente, ?string $cliente, ?string $assinatura, ?string $erro): void
    {
        $this->db->prepare('UPDATE assinaturas SET ambiente = ?, asaas_cliente_id = ?, asaas_assinatura_id = ?, cobranca_erro = ? WHERE id = ?')
            ->execute([$ambiente, $cliente, $assinatura, $erro !== null ? mb_substr($erro, 0, 255) : null, $id]);
    }

    /** Pagamento confirmado: assinatura ativa e paga ate $venceEm (nunca diminui). */
    public function marcarPaga(int $id, string $venceEm): void
    {
        $this->db->prepare('UPDATE assinaturas SET status = CASE WHEN status = \'aguardando\' THEN \'ativa\' ELSE status END,
            vence_em = CASE WHEN vence_em IS NULL OR vence_em < ? THEN ? ELSE vence_em END WHERE id = ?')
            ->execute([$venceEm, $venceEm, $id]);
    }

    /* ---------- Restaurante ---------- */

    public function statusRestaurante(int $idRestaurante): ?string
    {
        $query = $this->db->prepare('SELECT status_rest FROM restaurantes WHERE id = ?');
        $query->execute([$idRestaurante]);
        $s = $query->fetchColumn();
        return is_string($s) ? $s : null;
    }

    /** Bloqueia somente se a assinatura vigente continua cancelada e o direito de uso terminou. */
    public function bloquearCanceladaVencida(int $idRestaurante, string $hoje): bool
    {
        $q = $this->db->prepare("UPDATE restaurantes SET status_rest = 'inadimplente'
            WHERE id = ? AND status_rest IN ('ativo', 'pendente')
            AND EXISTS (SELECT 1 FROM assinaturas a WHERE a.id_restaurante = ?
                AND a.status = 'cancelada' AND (a.vence_em IS NULL OR a.vence_em < ?)
                AND a.id = (SELECT MAX(b.id) FROM assinaturas b WHERE b.id_restaurante = a.id_restaurante
                    AND b.status IN ('ativa', 'aguardando', 'cancelada')))");
        $q->execute([$idRestaurante, $idRestaurante, $hoje]);
        return $q->rowCount() > 0;
    }

    /** Expiração do período contratado, independente da existência de faturas locais. */
    public function bloquearPeriodoVencido(int $idRestaurante, string $limite): bool
    {
        $q = $this->db->prepare("UPDATE restaurantes SET status_rest = 'inadimplente'
            WHERE id = ? AND status_rest IN ('ativo', 'pendente')
            AND EXISTS (SELECT 1 FROM assinaturas a WHERE a.id_restaurante = ?
                AND a.status = 'ativa' AND a.valor > 0 AND a.vence_em IS NOT NULL AND a.vence_em < ?
                AND a.id = (SELECT MAX(b.id) FROM assinaturas b WHERE b.id_restaurante = a.id_restaurante
                    AND b.status IN ('ativa', 'aguardando', 'cancelada')))");
        $q->execute([$idRestaurante, $idRestaurante, $limite]);
        return $q->rowCount() > 0;
    }

    /** Fatura existente: preserva o contrato que originou a cobrança. */
    public function faturaPorAsaas(string $ambiente, string $id): ?array
    {
        $q = $this->db->prepare('SELECT id, id_restaurante, id_assinatura, status, valor, vencimento FROM assinatura_faturas WHERE ambiente = ? AND asaas_id = ?');
        $q->execute([$ambiente, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Lote por chave primária; inclui faturas históricas, sem depender do contrato vigente. */
    public function loteFaturasConciliacao(string $ambiente, int $cursor, ?string $desde = null): array
    {
        $sql = 'SELECT id, asaas_id FROM assinatura_faturas WHERE ambiente = ? AND id > ?';
        $args = [$ambiente, $cursor];
        if ($desde !== null) {
            $sql .= " AND (vencimento >= ? OR pago_em >= ?) AND vencimento <= ?";
            array_push($args, $desde, $desde, date('Y-m-d', strtotime('+7 days')));
        }
        $q = $this->db->prepare($sql . ' ORDER BY id LIMIT 25');
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Descobre novas faturas das recorrências vigentes. No cron, apenas períodos próximos ou recém-criados. */
    public function loteRecorrenciasConciliacao(string $ambiente, int $cursor, ?string $desde = null): array
    {
        $sql = "SELECT a.id FROM assinaturas a WHERE a.id > ? AND a.ambiente = ?
            AND a.asaas_assinatura_id IS NOT NULL AND a.status IN ('ativa', 'aguardando')
            AND a.id = (SELECT MAX(b.id) FROM assinaturas b WHERE b.id_restaurante = a.id_restaurante
                AND b.status IN ('ativa', 'aguardando', 'cancelada'))";
        $args = [$cursor, $ambiente];
        if ($desde !== null) {
            $sql .= " AND (a.vence_em BETWEEN ? AND ? OR a.criado_em >= ? OR a.status = 'aguardando')";
            array_push($args, $desde, date('Y-m-d', strtotime('+7 days')), $desde);
        }
        $q = $this->db->prepare($sql . ' ORDER BY a.id LIMIT 25');
        $q->execute($args);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Faturas pagas da recorrência, inclusive dos planos anteriores que a reutilizaram. */
    public function faturasPagasRecorrencia(int $idRestaurante, string $ambiente, string $asaasId): array
    {
        $q = $this->db->prepare("SELECT f.vencimento, a.periodo FROM assinatura_faturas f
            JOIN assinaturas a ON a.id = f.id_assinatura
            WHERE f.id_restaurante = ? AND a.id_restaurante = ? AND f.ambiente = ?
            AND a.ambiente = ? AND a.asaas_assinatura_id = ? AND f.status = 'paga'");
        $q->execute([$idRestaurante, $idRestaurante, $ambiente, $ambiente, $asaasId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function ajustarVencimento(int $id, int $idRestaurante, string $venceEm): void
    {
        // O schema exige vence_em > inicio_em. NULL representa ausência de cobertura
        // quando o pagamento inicial é integralmente revertido.
        $this->db->prepare("UPDATE assinaturas SET vence_em = CASE WHEN ? > inicio_em THEN ? ELSE NULL END
            WHERE id = ? AND id_restaurante = ? AND status IN ('ativa', 'aguardando')")
            ->execute([$venceEm, $venceEm, $id, $idRestaurante]);
    }

    /** Muda o acesso do restaurante so a partir dos status esperados (suspenso/inativo pela administracao nunca mudam aqui). */
    public function mudarRestaurante(int $idRestaurante, string $novo, array $deStatus, bool $registrarPagamento = false): bool
    {
        $marcas = implode(',', array_fill(0, count($deStatus), '?'));
        $sql = 'UPDATE restaurantes SET status_rest = ?' . ($registrarPagamento ? ', ultimo_pagamento = ?' : '') . ' WHERE id = ? AND status_rest IN (' . $marcas . ')';
        $params = [$novo, ...($registrarPagamento ? [date('Y-m-d')] : []), $idRestaurante, ...$deStatus];
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q->rowCount() > 0;
    }

    public function registrarPagamentoRestaurante(int $idRestaurante): void
    {
        $this->db->prepare('UPDATE restaurantes SET ultimo_pagamento = ? WHERE id = ?')->execute([date('Y-m-d'), $idRestaurante]);
    }

    /* ---------- Faturas ---------- */

    /**
     * Grava ou atualiza a fatura vinda do Asaas (mesmo id nunca duplica). @return array{id:int, status_antes:?string}
     * @param array{id:string,status:string,valor:string,vencimento:string,forma:string,link_fatura:?string,link_boleto:?string,pago_em:?string} $f
     */
    public function salvarFatura(int $idRestaurante, ?int $idAssinatura, string $ambiente, array $f, string $status): array
    {
        $q = $this->db->prepare('SELECT id, status, id_restaurante FROM assinatura_faturas WHERE ambiente = ? AND asaas_id = ?');
        $q->execute([$ambiente, $f['id']]);
        $atual = $q->fetch(PDO::FETCH_ASSOC);
        if ($atual !== false && (int) $atual['id_restaurante'] !== $idRestaurante) {
            throw new \RuntimeException('Fatura já vinculada a outro restaurante.');
        }
        $pagoEm = $f['pago_em'] !== null ? $f['pago_em'] . ' 00:00:00' : ($status === 'paga' ? date('Y-m-d H:i:s') : null);
        if ($atual === false) {
            $this->db->prepare('INSERT INTO assinatura_faturas (id_restaurante, id_assinatura, ambiente, asaas_id, valor, vencimento, status, forma, link_fatura, link_boleto, pago_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$idRestaurante, $idAssinatura, $ambiente, $f['id'], $f['valor'], $f['vencimento'], $status, $f['forma'] ?: null, $f['link_fatura'], $f['link_boleto'], $pagoEm]);
            return ['id' => (int) $this->db->lastInsertId(), 'status_antes' => null];
        }
        // O serviço reconcilia transições financeiras conflitantes diretamente com o Asaas.
        $novo = $status;
        $this->db->prepare('UPDATE assinatura_faturas SET id_assinatura = COALESCE(id_assinatura, ?), valor = ?, vencimento = ?, status = ?, forma = COALESCE(?, forma),
            link_fatura = COALESCE(?, link_fatura), link_boleto = COALESCE(?, link_boleto), pago_em = COALESCE(pago_em, ?) WHERE id = ?')
            ->execute([$idAssinatura, $f['valor'], $f['vencimento'], $novo, $f['forma'] ?: null, $f['link_fatura'], $f['link_boleto'], $novo === 'paga' ? $pagoEm : null, $atual['id']]);
        return ['id' => (int) $atual['id'], 'status_antes' => (string) $atual['status']];
    }

    /* ---------- Desconto de promocao nas primeiras faturas (AssinaturaCobranca::aplicarDescontoPromocional) ---------- */

    /**
     * Reserva a fatura para receber o desconto: grava o valor cheio em valor_original. So uma chamada consegue
     * (aviso do Asaas e sincronizacao podem chegar juntos). @return bool true = esta chamada aplica o desconto
     */
    public function reservarFaturaDesconto(string $ambiente, string $asaasId): bool
    {
        $q = $this->db->prepare('UPDATE assinatura_faturas SET valor_original = valor
            WHERE ambiente = ? AND asaas_id = ? AND valor_original IS NULL AND status IN (\'pendente\', \'vencida\')');
        $q->execute([$ambiente, $asaasId]);
        return $q->rowCount() === 1;
    }

    /** Conta mais uma fatura com desconto, se ainda houver. @return bool false = a promocao ja terminou */
    public function usarFaturaPromocional(int $idAssinatura): bool
    {
        $q = $this->db->prepare('UPDATE assinaturas SET promo_faturas_usadas = promo_faturas_usadas + 1
            WHERE id = ? AND promo_desconto_tipo <> \'nenhum\' AND promo_faturas_usadas < promo_desconto_faturas');
        $q->execute([$idAssinatura]);
        return $q->rowCount() === 1;
    }

    /** Desfaz a reserva quando o Asaas recusa a mudanca (a fatura continua com o valor cheio e tenta de novo depois). */
    public function desfazerDesconto(string $ambiente, string $asaasId, ?int $idAssinatura): void
    {
        $this->db->prepare('UPDATE assinatura_faturas SET valor_original = NULL WHERE ambiente = ? AND asaas_id = ?')->execute([$ambiente, $asaasId]);
        if ($idAssinatura !== null) {
            $this->db->prepare('UPDATE assinaturas SET promo_faturas_usadas = promo_faturas_usadas - 1 WHERE id = ? AND promo_faturas_usadas > 0')->execute([$idAssinatura]);
        }
    }

    public function confirmarDesconto(string $ambiente, string $asaasId, string $valor): void
    {
        $this->db->prepare('UPDATE assinatura_faturas SET valor = ? WHERE ambiente = ? AND asaas_id = ?')->execute([$valor, $ambiente, $asaasId]);
    }

    /** @return list<array<string,mixed>> */
    public function faturas(int $idRestaurante, int $limite = 24): array
    {
        $query = $this->db->prepare('SELECT id, valor, valor_original, vencimento, status, forma, link_fatura, link_boleto, pago_em FROM assinatura_faturas
            WHERE id_restaurante = ? AND status <> \'cancelada\' ORDER BY vencimento DESC, id DESC LIMIT ' . max(1, min(100, $limite)));
        $query->execute([$idRestaurante]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Fatura em aberto mais antiga vencida antes de $limite (Y-m-d). @return array<string,mixed>|null */
    public function faturaAtrasada(int $idRestaurante, string $limite): ?array
    {
        $query = $this->db->prepare('SELECT id, valor, vencimento, link_fatura FROM assinatura_faturas
            WHERE id_restaurante = ? AND status IN (\'pendente\', \'vencida\') AND vencimento < ? ORDER BY vencimento ASC LIMIT 1');
        $query->execute([$idRestaurante, $limite]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Proxima fatura em aberto (para o botao "Pagar"). @return array<string,mixed>|null */
    public function faturaEmAberto(int $idRestaurante): ?array
    {
        $query = $this->db->prepare('SELECT id, valor, vencimento, status, link_fatura, link_boleto FROM assinatura_faturas
            WHERE id_restaurante = ? AND status IN (\'pendente\', \'vencida\') ORDER BY vencimento ASC LIMIT 1');
        $query->execute([$idRestaurante]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Remove da lista as faturas ainda em aberto de uma assinatura (o Asaas apagou ao cancelar/trocar). */
    public function cancelarFaturasAbertas(int $idRestaurante, string $ambiente, string $asaasAssinatura): void
    {
        $this->db->prepare('UPDATE assinatura_faturas SET status = \'cancelada\' WHERE id_restaurante = ? AND ambiente = ? AND status IN (\'pendente\', \'vencida\')
            AND id_assinatura IN (SELECT id FROM assinaturas WHERE id_restaurante = ? AND asaas_assinatura_id = ?)')
            ->execute([$idRestaurante, $ambiente, $idRestaurante, $asaasAssinatura]);
    }
}
