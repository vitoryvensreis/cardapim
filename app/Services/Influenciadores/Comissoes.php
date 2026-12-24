<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Numero;
use PDO;
use PDOException;
use Throwable;

/**
 * Extrato: transforma venda concluida e paga em comissao, ajustes, contestacoes e saldos.
 * Base da comissao = itens com desconto (entrega, servico e taxa de pagamento ficam fora).
 * A rotina le os pedidos depois: se algo falhar aqui, a venda ja aconteceu e a comissao entra na proxima passada.
 */
final class Comissoes
{
    public function __construct(private readonly PDO $db)
    {
    }

    /* ---------- Contabilizar ---------- */

    /** Pode rodar quantas vezes quiser: a chave unica (pedido + tipo) impede contar a mesma venda de novo. @return int comissoes novas */
    public function contabilizar(int $maximo = 1000): int
    {
        $taxa = (string) (new Programa($this->db))->config()['taxa'];
        $vendas = $this->db->query("SELECT o.id, o.id_restaurante, o.subtotal, o.desconto, o.concluido_em, COALESCE(o.cupom_em, o.criado_em) AS cupom_em, p.id AS id_parceria, p.id_influenciador, p.teto_mensal, p.codigo,
                p.comissao_tipo, p.comissao_valor
            FROM influenciador_parcerias p JOIN pedidos o ON o.id_cupom = p.id_cupom AND o.id_restaurante = p.id_restaurante
            LEFT JOIN influenciador_lancamentos l ON l.id_pedido = o.id AND l.tipo = 'comissao'
            WHERE o.status = 'concluido' AND o.pagamento_status = 'pago' AND l.id IS NULL ORDER BY o.concluido_em, o.id LIMIT " . max(1, $maximo))->fetchAll(PDO::FETCH_ASSOC);
        $novas = 0;
        foreach ($vendas as $v) {
            $novas += $this->contabilizarVenda($v, $taxa) ? 1 : 0;
        }
        return $novas;
    }

    /** @param array<string,mixed> $v */
    private function contabilizarVenda(array $v, string $taxa): bool
    {
        $base = max(0, Numero::centavos((string) $v['subtotal']) - Numero::centavos((string) $v['desconto']));
        $mes = substr((string) ($v['concluido_em'] ?? date('Y-m-d')), 0, 7);
        $this->db->beginTransaction();
        try {
            // Uma parceria por vez: duas rotinas ao mesmo tempo nao passam juntas pelo teto do mes.
            $this->db->prepare('SELECT id FROM influenciador_parcerias WHERE id = ? FOR UPDATE')->execute([$v['id_parceria']]);
            $q = $this->db->prepare('SELECT comissao_tipo, comissao_valor FROM influenciador_valores WHERE id_parceria = ? AND vale_de <= ? ORDER BY vale_de DESC, id DESC LIMIT 1');
            $q->execute([$v['id_parceria'], $v['cupom_em']]);
            $regra = $q->fetch(PDO::FETCH_ASSOC) ?: $v;
            $valor = Desconto::calcular((string) $regra['comissao_tipo'], (string) $regra['comissao_valor'], $base);
            if ($v['teto_mensal'] !== null) {
                $valor = max(0, min($valor, Numero::centavos((string) $v['teto_mensal']) - self::doMes($this->db, (int) $v['id_parceria'], $mes)));
            }
            $this->inserir(['id_restaurante' => $v['id_restaurante'], 'id_influenciador' => $v['id_influenciador'], 'id_parceria' => $v['id_parceria'], 'id_pedido' => $v['id'], 'tipo' => 'comissao',
                'venda' => Desconto::dec($base), 'valor' => Desconto::dec($valor), 'taxa_plataforma' => Desconto::dec(Desconto::calcular('percentual', $taxa, $base)), 'competencia' => $mes,
                'descricao' => 'Venda com o cupom ' . $v['codigo'], 'criado_em' => $v['concluido_em'] ?? date('Y-m-d H:i:s')]);
            $this->db->commit();
            return true;
        } catch (Throwable $erro) {
            $this->db->rollBack();
            if ($erro instanceof PDOException && $erro->getCode() === '23000') {
                return false; // outra rotina contou primeiro
            }
            throw $erro;
        }
    }

    /** Comissao da parceria no mes, em centavos (para o teto). */
    public static function doMes(PDO $db, int $idParceria, string $mes): int
    {
        $q = $db->prepare("SELECT COALESCE(SUM(valor), 0) FROM influenciador_lancamentos WHERE id_parceria = ? AND competencia = ? AND tipo <> 'ajuste'");
        $q->execute([$idParceria, $mes]);
        return Numero::centavos((string) $q->fetchColumn());
    }

    /** @param array<string,mixed> $v */
    private function inserir(array $v): void
    {
        $this->db->prepare('INSERT INTO influenciador_lancamentos (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
    }

    /* ---------- Ajustes e contestacoes ---------- */

    /** Adm soma ou desconta um valor na parceria: entra na proxima fatura do restaurante e no saldo do influenciador. */
    public function ajustar(int $idParceria, string $sinal, string $valorTexto, string $motivo, UsuarioLogado $autor): Resultado
    {
        $p = (new Parcerias($this->db))->buscar($idParceria);
        $valor = Numero::dinheiroParaDecimal($valorTexto);
        $motivo = mb_substr(trim($motivo), 0, 150);
        if ($p === null || !in_array($sinal, ['mais', 'menos'], true)) {
            return Resultado::falha('Escolha a parceria e se o ajuste soma ou desconta.');
        }
        if ($valor === null || Numero::centavos($valor) <= 0 || Numero::centavos($valor) > 1000000) {
            return Resultado::falha('Digite um valor de R$ 0,01 a R$ 10.000,00.');
        }
        if (mb_strlen($motivo) < 5) {
            return Resultado::falha('Conte o motivo do ajuste. Ele aparece no extrato dos dois lados.');
        }
        $decimal = ($sinal === 'menos' ? '-' : '') . $valor;
        $this->inserir(['id_restaurante' => $p['id_restaurante'], 'id_influenciador' => $p['id_influenciador'], 'id_parceria' => $idParceria, 'tipo' => 'ajuste', 'valor' => $decimal,
            'competencia' => date('Y-m'), 'descricao' => 'Ajuste: ' . $motivo, 'id_user' => $autor->id, 'criado_em' => date('Y-m-d H:i:s')]);
        Auditoria::registrar($autor, 'Influenciadores: ajuste', $p['influenciador'] . ' / ' . $p['restaurante'] . ': ' . Numero::reais($decimal) . '. Motivo: ' . $motivo . '.');
        return Resultado::sucesso('Ajuste de ' . Numero::reais($decimal) . ' registrado.');
    }

    /** O restaurante contesta uma venda ate o vencimento da fatura dela. */
    public function contestar(int $idRestaurante, int $id, string $motivo, UsuarioLogado $autor): Resultado
    {
        $motivo = mb_substr(trim($motivo), 0, 200);
        if (mb_strlen($motivo) < 5) {
            return Resultado::falha('Conte o que aconteceu com esta venda.');
        }
        $q = $this->db->prepare("UPDATE influenciador_lancamentos l LEFT JOIN influenciador_faturas f ON f.id = l.id_fatura SET l.contestacao = 'aberta', l.contestacao_motivo = ?
            WHERE l.id = ? AND l.id_restaurante = ? AND l.tipo = 'comissao' AND l.contestacao IS NULL AND (l.id_fatura IS NULL OR (f.status IN ('aberta','pendente') AND f.vencimento >= ?))");
        $q->execute([$motivo, $id, $idRestaurante, date('Y-m-d')]);
        if ($q->rowCount() !== 1) {
            return Resultado::falha('Esta venda não pode mais ser contestada.');
        }
        Auditoria::registrar($autor, 'Influenciadores: venda contestada', 'Lançamento #' . $id . '. Motivo: ' . $motivo . '.');
        return Resultado::sucesso('Contestação enviada. Nossa equipe vai analisar.');
    }

    /** Aceita: uma linha nova anula a comissao. A linha original nunca muda de valor. */
    public function decidir(int $id, bool $aceita, UsuarioLogado $autor): Resultado
    {
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT * FROM influenciador_lancamentos WHERE id = ? AND contestacao = 'aberta' FOR UPDATE");
            $q->execute([$id]);
            $l = $q->fetch(PDO::FETCH_ASSOC);
            if ($l === false) {
                $this->db->rollBack();
                return Resultado::falha('Esta contestação já foi decidida.');
            }
            $this->db->prepare('UPDATE influenciador_lancamentos SET contestacao = ? WHERE id = ?')->execute([$aceita ? 'aceita' : 'recusada', $id]);
            if ($aceita) {
                $this->inserir(['id_restaurante' => $l['id_restaurante'], 'id_influenciador' => $l['id_influenciador'], 'id_parceria' => $l['id_parceria'], 'id_pedido' => $l['id_pedido'], 'tipo' => 'contestacao',
                    'venda' => '-' . $l['venda'], 'valor' => '-' . $l['valor'], 'taxa_plataforma' => '-' . $l['taxa_plataforma'], 'competencia' => date('Y-m'),
                    'descricao' => 'Venda de ' . date('d/m', (int) strtotime((string) $l['criado_em'])) . ' anulada: ' . mb_substr((string) $l['contestacao_motivo'], 0, 120), 'id_user' => $autor->id, 'criado_em' => date('Y-m-d H:i:s')]);
            }
            $this->db->commit();
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
        Auditoria::registrar($autor, 'Influenciadores: contestação ' . ($aceita ? 'aceita' : 'recusada'), 'Lançamento #' . $id . '.');
        return Resultado::sucesso($aceita ? 'Contestação aceita. A comissão foi anulada.' : 'Contestação recusada. A comissão continua valendo.');
    }

    /* ---------- Consultas ---------- */

    /**
     * Saldos do influenciador em centavos. "Disponivel" so tem o que o restaurante ja pagou.
     * @return array{aberto:int, aguardando:int, disponivel:int, em_saque:int, pago:int}
     */
    public function saldo(int $idInfluenciador): array
    {
        $q = $this->db->prepare("SELECT COALESCE(SUM(IF(l.id_fatura IS NULL, l.valor, 0)), 0) AS aberto, COALESCE(SUM(IF(l.id_fatura IS NOT NULL AND f.status <> 'paga', l.valor, 0)), 0) AS aguardando,
                COALESCE(SUM(IF(f.status = 'paga', l.valor, 0)), 0) AS liberado
            FROM influenciador_lancamentos l LEFT JOIN influenciador_faturas f ON f.id = l.id_fatura WHERE l.id_influenciador = ?");
        $q->execute([$idInfluenciador]);
        $l = array_map(static fn ($v): int => Numero::centavos((string) $v), $q->fetch(PDO::FETCH_ASSOC));
        $q = $this->db->prepare("SELECT COALESCE(SUM(IF(status = 'pedido', valor, 0)), 0) AS em_saque, COALESCE(SUM(IF(status = 'pago', valor, 0)), 0) AS pago FROM influenciador_saques WHERE id_influenciador = ?");
        $q->execute([$idInfluenciador]);
        $s = array_map(static fn ($v): int => Numero::centavos((string) $v), $q->fetch(PDO::FETCH_ASSOC));
        return ['aberto' => $l['aberto'], 'aguardando' => $l['aguardando'], 'disponivel' => $l['liberado'] - $s['em_saque'] - $s['pago'], 'em_saque' => $s['em_saque'], 'pago' => $s['pago']];
    }

    /**
     * Linhas do extrato. Filtros: id_influenciador, id_restaurante, competencia, id_fatura, contestacao.
     * Nunca traz nome ou telefone do cliente. @param array<string,mixed> $filtros @return list<array<string,mixed>>
     */
    public function extrato(array $filtros, int $limite = 300): array
    {
        $onde = [];
        $p = [];
        foreach (['id_influenciador', 'id_restaurante', 'id_parceria', 'competencia', 'id_fatura', 'contestacao'] as $campo) {
            if (isset($filtros[$campo]) && $filtros[$campo] !== '') {
                $onde[] = 'l.' . $campo . ' = ?';
                $p[] = $filtros[$campo];
            }
        }
        $q = $this->db->prepare("SELECT l.*, r.nome AS restaurante, r.slug, i.nome AS influenciador, pa.codigo, f.status AS fatura_status, f.vencimento AS fatura_vencimento, o.numero AS pedido_numero, o.tipo AS pedido_tipo, o.origem AS pedido_origem,
                CONCAT(u.nome, ' ', u.sobrenome) AS atendente
            FROM influenciador_lancamentos l JOIN restaurantes r ON r.id = l.id_restaurante JOIN influenciadores i ON i.id = l.id_influenciador JOIN influenciador_parcerias pa ON pa.id = l.id_parceria
            LEFT JOIN influenciador_faturas f ON f.id = l.id_fatura LEFT JOIN pedidos o ON o.id = l.id_pedido AND o.id_restaurante = l.id_restaurante LEFT JOIN `user` u ON u.id = o.cupom_por"
            . ($onde !== [] ? ' WHERE ' . implode(' AND ', $onde) : '') . ' ORDER BY l.criado_em DESC, l.id DESC LIMIT ' . max(1, min(20000, $limite)));
        $q->execute($p);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Numeros gerais para o adm. @return array<string,int> centavos (vendas e a quantidade) */
    public function resumo(): array
    {
        $l = $this->db->query("SELECT COUNT(IF(tipo = 'comissao', 1, NULL)) AS vendas, COALESCE(SUM(l.venda), 0) AS vendido, COALESCE(SUM(l.valor), 0) AS comissoes, COALESCE(SUM(l.taxa_plataforma), 0) AS taxas,
                COALESCE(SUM(IF(l.id_fatura IS NULL, l.valor, 0)), 0) AS a_faturar, COALESCE(SUM(IF(f.status = 'paga', l.valor, 0)), 0) AS recebido
            FROM influenciador_lancamentos l LEFT JOIN influenciador_faturas f ON f.id = l.id_fatura")->fetch(PDO::FETCH_ASSOC);
        $f = $this->db->query("SELECT COALESCE(SUM(total), 0) FROM influenciador_faturas WHERE status IN ('aberta','pendente')")->fetchColumn();
        $s = $this->db->query("SELECT COALESCE(SUM(IF(status = 'pago', valor, 0)), 0) AS repassado, COALESCE(SUM(IF(status = 'pedido', valor, 0)), 0) AS pedido FROM influenciador_saques")->fetch(PDO::FETCH_ASSOC);
        $c = static fn (mixed $v): int => Numero::centavos((string) $v);
        return ['vendas' => (int) $l['vendas'], 'vendido' => $c($l['vendido']), 'comissoes' => $c($l['comissoes']), 'taxas' => $c($l['taxas']), 'a_faturar' => $c($l['a_faturar']), 'a_receber' => $c($f),
            'recebido' => $c($l['recebido']), 'repassado' => $c($s['repassado']), 'a_repassar' => $c($l['recebido']) - $c($s['repassado']), 'pedido' => $c($s['pedido'])];
    }

    /** Contas que precisam bater sempre. Vazio = tudo certo. @return list<string> */
    public function conferir(): array
    {
        $erros = [];
        foreach ($this->db->query("SELECT f.id, f.comissoes, f.taxa_plataforma, COALESCE(SUM(l.valor), 0) AS soma, COALESCE(SUM(l.taxa_plataforma), 0) AS taxas FROM influenciador_faturas f
            LEFT JOIN influenciador_lancamentos l ON l.id_fatura = f.id WHERE f.status <> 'cancelada' GROUP BY f.id, f.comissoes, f.taxa_plataforma HAVING soma <> f.comissoes OR taxas <> f.taxa_plataforma LIMIT 20") as $f) {
            $erros[] = 'Fatura #' . $f['id'] . ': ' . Numero::reais((string) $f['comissoes']) . ' na fatura e ' . Numero::reais((string) $f['soma']) . ' nas vendas.';
        }
        foreach ($this->db->query("SELECT i.id, i.nome, COALESCE((SELECT SUM(l.valor) FROM influenciador_lancamentos l JOIN influenciador_faturas f ON f.id = l.id_fatura AND f.status = 'paga' WHERE l.id_influenciador = i.id), 0)
                - COALESCE((SELECT SUM(s.valor) FROM influenciador_saques s WHERE s.id_influenciador = i.id AND s.status <> 'recusado'), 0) AS saldo
            FROM influenciadores i HAVING saldo < 0 LIMIT 20") as $i) {
            $erros[] = 'Saldo negativo de ' . $i['nome'] . ': ' . Numero::reais((string) $i['saldo']) . '. Confira se houve estorno depois do repasse.';
        }
        return $erros;
    }
}
