<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use PDO;

/** Mensagens enviadas (tabela mensagens_envios): anotacao, retorno da Meta e consultas do relatorio. */
final class EnvioMensagemRepository
{
    public const INCERTA = 0;
    public const ENVIADA = 1;
    public const FALHOU = 3;
    public const ENTREGUE = 4;
    public const LIDA = 5;

    /** Dias com o telefone. Depois a linha fica sem ele, so para as contas. */
    public const DIAS_TELEFONE = 90;
    private const MESES = 13;
    private const STATUS_META = ['sent' => self::ENVIADA, 'failed' => self::FALHOU, 'delivered' => self::ENTREGUE, 'read' => self::LIDA];

    public function __construct(private readonly PDO $db)
    {
    }

    /** O aviso da Meta pode chegar antes desta linha: as duas gravacoes se completam pelo codigo da mensagem. */
    public function saiu(int $loja, string $canal, string $motivo, ?int $pedido, ?string $destino, int $situacao, ?string $erro, ?string $mensagem): void
    {
        $agora = date('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO mensagens_envios (criado_em, atualizado_em, loja, canal, motivo, pedido, destino, situacao, erro, mensagem_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE loja = VALUES(loja), motivo = VALUES(motivo), pedido = VALUES(pedido), destino = COALESCE(VALUES(destino), destino), situacao = GREATEST(situacao, VALUES(situacao))')
            ->execute([$agora, $agora, $loja, $canal, substr($motivo, 0, 30), $pedido, $destino, $situacao, $erro === null ? null : substr($erro, 0, 20), $mensagem === null ? null : hash('sha256', $mensagem)]);
    }

    /**
     * Situacao e cobranca que a Meta avisa pelo webhook (assinatura ja conferida). Nunca volta uma situacao.
     * Mensagem desconhecida entra como "outro": saiu pelo numero, mas nao por este sistema.
     * @param array<string,mixed> $entry item de "entry"
     */
    public function daMeta(array $entry, string $phoneId, int $loja): void
    {
        $q = $this->db->prepare("INSERT INTO mensagens_envios (criado_em, atualizado_em, loja, canal, motivo, destino, situacao, erro, categoria, cobranca, mensagem_hash) VALUES (?, ?, ?, 'oficial', 'outro', ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE atualizado_em = IF(situacao < VALUES(situacao), VALUES(atualizado_em), atualizado_em), situacao = GREATEST(situacao, VALUES(situacao)),
                erro = COALESCE(VALUES(erro), erro), categoria = COALESCE(VALUES(categoria), categoria), cobranca = COALESCE(VALUES(cobranca), cobranca)");
        foreach (self::lista($entry['changes'] ?? null) as $c) {
            if (($c['field'] ?? null) !== 'messages' || ($c['value']['metadata']['phone_number_id'] ?? null) !== $phoneId) {
                continue;
            }
            foreach (self::lista($c['value']['statuses'] ?? null) as $s) {
                $id = $s['id'] ?? null;
                $situacao = is_string($s['status'] ?? null) ? (self::STATUS_META[$s['status']] ?? null) : null;
                if (!is_string($id) || $id === '' || strlen($id) > 512 || $situacao === null) {
                    continue;
                }
                $para = $s['recipient_id'] ?? null;
                $em = ctype_digit((string) ($s['timestamp'] ?? '')) ? min((int) $s['timestamp'], time()) : time();
                $erro = $s['errors'][0]['code'] ?? null;
                $q->execute([date('Y-m-d H:i:s', $em), date('Y-m-d H:i:s'), $loja, is_string($para) && preg_match('/\A[0-9]{10,15}\z/', $para) === 1 ? $para : null, $situacao,
                    is_int($erro) ? (string) $erro : null, self::termo($s['pricing']['category'] ?? null), self::termo($s['pricing']['type'] ?? null), hash('sha256', $id)]);
            }
        }
    }

    /** Termo curto da Meta em minusculas ("FREE_CUSTOMER_SERVICE" -> "free_customer_service"). */
    public static function termo(mixed $v): ?string
    {
        return is_string($v) && preg_match('/\A[A-Za-z_]{2,40}\z/', $v) === 1 ? strtolower($v) : null;
    }

    /** Tira o telefone das linhas antigas e apaga as muito antigas (LGPD). */
    public function limpar(): void
    {
        $this->db->prepare('UPDATE mensagens_envios SET destino = NULL WHERE criado_em < ? AND destino IS NOT NULL LIMIT 5000')->execute([date('Y-m-d H:i:s', time() - self::DIAS_TELEFONE * 86400)]);
        $this->db->prepare('DELETE FROM mensagens_envios WHERE criado_em < ? LIMIT 5000')->execute([date('Y-m-d H:i:s', (int) strtotime('-' . self::MESES . ' months'))]);
    }

    /* ---------- Relatorio ---------- */

    /** @param array<string,mixed> $f @return array{0:string,1:list<mixed>} */
    private static function filtro(array $f): array
    {
        $onde = ['criado_em >= ?', 'criado_em < ?'];
        $dados = [$f['de'] . ' 00:00:00', date('Y-m-d 00:00:00', (int) strtotime($f['ate'] . ' +1 day'))];
        if (($f['loja'] ?? null) !== null) {
            $onde[] = 'loja = ?';
            $dados[] = $f['loja'];
        }
        if (($f['canal'] ?? '') !== '') {
            $onde[] = 'canal = ?';
            $dados[] = $f['canal'];
        }
        if (($f['motivos'] ?? []) !== []) {
            $onde[] = 'motivo IN (' . implode(',', array_fill(0, count($f['motivos']), '?')) . ')';
            $dados = [...$dados, ...$f['motivos']];
        }
        if (($f['situacoes'] ?? []) !== []) {
            $onde[] = 'situacao IN (' . implode(',', array_map('intval', $f['situacoes'])) . ')';
        }
        if (($f['telefone'] ?? '') !== '') {
            $onde[] = 'destino LIKE ?';
            $dados[] = '%' . $f['telefone'] . '%';
        }
        return [implode(' AND ', $onde), $dados];
    }

    /** Contagem por tudo que muda o custo. @param array<string,mixed> $f @return list<array<string,mixed>> */
    public function grupos(array $f): array
    {
        [$onde, $dados] = self::filtro($f);
        $q = $this->db->prepare('SELECT loja, canal, motivo, situacao, categoria, cobranca, COUNT(*) AS n FROM mensagens_envios WHERE ' . $onde . ' GROUP BY loja, canal, motivo, situacao, categoria, cobranca');
        $q->execute($dados);
        return array_map(static fn (array $l): array => ['loja' => (int) $l['loja'], 'situacao' => (int) $l['situacao'], 'n' => (int) $l['n']] + $l, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $f @return list<array<string,mixed>> */
    public function buscar(array $f, int $limite, int $pular = 0): array
    {
        [$onde, $dados] = self::filtro($f);
        $q = $this->db->prepare('SELECT id, criado_em, atualizado_em, loja, canal, motivo, pedido, destino, situacao, erro, categoria, cobranca FROM mensagens_envios WHERE ' . $onde
            . ' ORDER BY criado_em DESC, id DESC LIMIT ' . max(1, $limite) . ' OFFSET ' . max(0, $pular));
        $q->execute($dados);
        return array_map(static fn (array $l): array => ['loja' => (int) $l['loja'], 'situacao' => (int) $l['situacao']] + $l, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Lojas que ja enviaram algo (filtro da tela). @return list<int> */
    public function lojas(): array
    {
        return array_map('intval', $this->db->query('SELECT DISTINCT loja FROM mensagens_envios')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string,mixed>> */
    private static function lista(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }
}
