<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

use PDO;

/**
 * Confirmacao em dois passos. O codigo so vale para a mesma conexao, ferramenta, dados e previa: se algo mudou no
 * meio do caminho (ex.: outro preco foi salvo), a previa seria outra e o codigo nao serve.
 */
final class Previas
{
    private const SEGUNDOS = 600;

    public function __construct(private readonly PDO $db, private readonly int $autorizacao)
    {
    }

    public function criar(string $ferramenta, array $args, array|string $resumo): string
    {
        $codigo = strtoupper(bin2hex(random_bytes(6)));
        $this->db->prepare('INSERT INTO mcp_previas (id_autorizacao, ferramenta, hash, impressao, expira_em) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->autorizacao, $ferramenta, $this->hash($codigo), self::impressao($args, $resumo), date('Y-m-d H:i:s', time() + self::SEGUNDOS)]);
        return $codigo;
    }

    /** Gasta o codigo numa unica instrucao: duas chamadas iguais ao mesmo tempo aplicam uma vez so. */
    public function usar(string $codigo, string $ferramenta, array $args, array|string $resumo): bool
    {
        $agora = date('Y-m-d H:i:s');
        $q = $this->db->prepare('UPDATE mcp_previas SET usado_em = ? WHERE hash = ? AND id_autorizacao = ? AND ferramenta = ? AND impressao = ? AND usado_em IS NULL AND expira_em > ?');
        $q->execute([$agora, $this->hash(strtoupper($codigo)), $this->autorizacao, $ferramenta, self::impressao($args, $resumo), $agora]);
        return $q->rowCount() === 1;
    }

    private function hash(string $codigo): string
    {
        return hash('sha256', $this->autorizacao . '|' . $codigo);
    }

    private static function impressao(array $args, array|string $resumo): string
    {
        return hash('sha256', json_encode([$args, $resumo], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
