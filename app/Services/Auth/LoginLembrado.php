<?php

declare(strict_types=1);

namespace Cardapim\Services\Auth;

use Cardapim\Shared\Esquema;
use PDO;

/**
 * "Manter conectado" com tokens divididos (seletor + validador):
 * - Cookie: seletor:validador (HttpOnly, SameSite=Lax, Secure em HTTPS), valido por 30 dias.
 * - Banco: seletor e SHA-256 do validador. Comparacao com hash_equals.
 * - A cada uso o validador e trocado (rotacao) e o prazo renovado.
 * - O validador anterior vale por mais 30 segundos: duas abas abertas juntas mandam o mesmo cookie.
 * - Fora disso, validador errado para um seletor existente indica cookie copiado: o acesso lembrado
 *   daquele aparelho e encerrado (os outros aparelhos continuam).
 */
final class LoginLembrado
{
    public const COOKIE = 'cardapim_lembrar';
    public const COOKIE_PARCEIRO = 'cardapim_parceiro_lembrar';
    public const DIAS = 30;
    private const MAX_APARELHOS = 10;
    /** Segundos em que o codigo anterior ainda vale (abas abertas juntas). */
    private const TOLERANCIA_SEGUNDOS = 30;

    private function __construct(private readonly PDO $db, private readonly string $tabela, private readonly string $coluna, private readonly string $cookie)
    {
    }

    /** Equipe das lojas e administracao. */
    public static function equipe(PDO $db): self
    {
        return new self($db, 'user_sessoes_lembradas', 'id_user', self::COOKIE);
    }

    /** Influenciadores (site dos parceiros): tabela e cookie proprios. */
    public static function parceiros(PDO $db): self
    {
        return new self($db, 'influenciador_sessoes_lembradas', 'id_influenciador', self::COOKIE_PARCEIRO);
    }

    public function criar(int $idUser, string $ip, string $navegador): void
    {
        $seletor = bin2hex(random_bytes(12));
        $validador = bin2hex(random_bytes(32));
        $expira = time() + self::DIAS * 86400;
        $this->db->prepare(
            "INSERT INTO {$this->tabela} ({$this->coluna}, seletor, validador_hash, expira_em, ip, navegador)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([$idUser, $seletor, hash('sha256', $validador), date('Y-m-d H:i:s', $expira), substr($ip, 0, 45), mb_substr($navegador, 0, 120)]);

        // Mantem so os aparelhos mais recentes e limpa os vencidos desta conta.
        $antigos = $this->db->prepare(
            "SELECT id FROM {$this->tabela} WHERE {$this->coluna} = ? ORDER BY id DESC LIMIT 1000 OFFSET " . self::MAX_APARELHOS
        );
        $antigos->execute([$idUser]);
        $ids = array_map('intval', $antigos->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $this->db->prepare("DELETE FROM {$this->tabela} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute($ids);
        }
        $this->db->prepare("DELETE FROM {$this->tabela} WHERE {$this->coluna} = ? AND expira_em < ?")
            ->execute([$idUser, date('Y-m-d H:i:s')]);

        $this->enviarCookie($seletor . ':' . $validador, $expira);
    }

    /**
     * @return array{status: 'ok'|'ausente'|'suspeito', id_user?: int}
     *         ok = valido (cookie ja rotacionado); ausente = vencido/removido/malformado;
     *         suspeito = validador errado (o acesso lembrado deste aparelho foi encerrado)
     */
    public function validar(string $cookie): array
    {
        if (preg_match('/\A([a-f0-9]{24}):([a-f0-9]{64})\z/', $cookie, $m) !== 1) {
            return ['status' => 'ausente'];
        }
        [, $seletor, $validador] = $m;
        $hash = hash('sha256', $validador);
        $tolera = Esquema::tem($this->db, 'lembrado_anterior');
        for ($tentativa = 0; $tentativa < 2; $tentativa++) {
            $busca = $this->db->prepare("SELECT id, {$this->coluna} AS conta, validador_hash, expira_em, " . ($tolera ? 'validador_anterior, trocado_em' : 'NULL AS validador_anterior, NULL AS trocado_em')
                . " FROM {$this->tabela} WHERE seletor = ?");
            $busca->execute([$seletor]);
            $row = $busca->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['status' => 'ausente'];
            }
            $agora = time();
            if ((string) $row['expira_em'] < date('Y-m-d H:i:s', $agora)) {
                $this->db->prepare("DELETE FROM {$this->tabela} WHERE id = ?")->execute([(int) $row['id']]);
                return ['status' => 'ausente'];
            }
            if (!hash_equals((string) $row['validador_hash'], $hash)) {
                // Outra aba acabou de trocar o codigo: entra, sem mandar cookie (o navegador ja recebeu o novo pela outra).
                if ($row['validador_anterior'] !== null && hash_equals((string) $row['validador_anterior'], $hash)
                    && (string) $row['trocado_em'] >= date('Y-m-d H:i:s', $agora - self::TOLERANCIA_SEGUNDOS)) {
                    return ['status' => 'ok', 'id_user' => (int) $row['conta']];
                }
                $this->db->prepare("DELETE FROM {$this->tabela} WHERE id = ?")->execute([(int) $row['id']]);
                return ['status' => 'suspeito', 'id_user' => (int) $row['conta']];
            }
            $novo = bin2hex(random_bytes(32));
            $expira = $agora + self::DIAS * 86400;
            // So troca se ninguem trocou antes: duas chamadas ao mesmo tempo nao gravam por cima uma da outra.
            $troca = $this->db->prepare("UPDATE {$this->tabela} SET validador_hash = ?, " . ($tolera ? 'validador_anterior = ?, trocado_em = ?, ' : '') . 'expira_em = ?, ultimo_uso_em = ? WHERE id = ? AND validador_hash = ?');
            $troca->execute([hash('sha256', $novo), ...($tolera ? [$hash, date('Y-m-d H:i:s', $agora)] : []), date('Y-m-d H:i:s', $expira), date('Y-m-d H:i:s', $agora), (int) $row['id'], $hash]);
            if ($troca->rowCount() === 1) {
                $this->enviarCookie($seletor . ':' . $novo, $expira);
                return ['status' => 'ok', 'id_user' => (int) $row['conta']];
            }
        }
        return ['status' => 'ausente'];
    }

    /** Remove o acesso lembrado deste aparelho (logout). */
    public function remover(string $cookie): void
    {
        if (preg_match('/\A([a-f0-9]{24}):/', $cookie, $m) === 1) {
            $this->db->prepare("DELETE FROM {$this->tabela} WHERE seletor = ?")->execute([$m[1]]);
        }
        $this->apagarCookie();
    }

    public function revogarTodos(int $idUser): void
    {
        $this->db->prepare("DELETE FROM {$this->tabela} WHERE {$this->coluna} = ?")->execute([$idUser]);
    }

    public function apagarCookie(): void
    {
        $this->enviarCookie('', time() - 3600);
    }

    private function enviarCookie(string $valor, int $expira): void
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        if (!headers_sent()) {
            setcookie($this->cookie, $valor, [
                'expires' => $expira,
                'path' => '/',
                'secure' => $https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_COOKIE[$this->cookie] = $valor; // mesma requisicao enxerga o valor novo
    }
}
