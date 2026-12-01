<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use PDO;
use Throwable;

/** Configuração global de OTP, sem credenciais nem dados de clientes. */
final class OtpConfiguracaoRepository
{
    private const CHAVE = 'otp_roteamento_v1';
    public const PADRAO = '*{{codigo}}* é o seu código para entrar no {{marca}}.';

    public function __construct(private readonly PDO $db) {}

    public function buscar(): array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $q->execute([self::CHAVE]);
        $r = $q->fetchColumn();
        $d = is_string($r) ? json_decode($r, true) : null;
        return is_array($d) ? $d : ['ativo' => false, 'peso_waha' => 70, 'modelo' => 'padrao', 'modelos' => ['padrao' => self::PADRAO]];
    }

    public function salvar(array $d): void
    {
        $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', 'Roteamento de códigos de acesso') ON DUPLICATE KEY UPDATE valor = VALUES(valor)")
            ->execute([self::CHAVE, $json]);
    }

    /** Serializa alterações administrativas para não perder modelos nem sobrescrever a distribuição. */
    public function alterar(callable $fn): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT IGNORE INTO configuracoes (chave, valor, tipo) VALUES (?, '{}', 'texto')")->execute([self::CHAVE]);
            $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ? FOR UPDATE');
            $q->execute([self::CHAVE]);
            $d = $this->buscar();
            if (!isset($d['modelos'], $d['modelo'], $d['peso_waha'])) {
                $d = ['ativo' => false, 'peso_waha' => 70, 'modelo' => 'padrao', 'modelos' => ['padrao' => self::PADRAO]];
            }
            $d = $fn($d);
            $this->salvar($d);
            $this->db->commit();
            return $d;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Contagem de solicitações aceitas e última utilização por modelo e canal, sem dados pessoais. */
    public function registrarModelo(string $id, string $canal): void
    {
        if (!preg_match('/\A(?:padrao|[a-f0-9]{16})\z/', $id) || !in_array($canal, ['waha', 'sms'], true)) return;
        try {
            $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo) VALUES (?, '1', 'texto') ON DUPLICATE KEY UPDATE valor = CAST(valor AS UNSIGNED) + 1")->execute(['otp_modelo_' . $id . '_' . $canal]);
        } catch (Throwable) {}
    }

    public function usoModelos(): array
    {
        $q = $this->db->query("SELECT chave, valor, updated_at FROM configuracoes WHERE chave REGEXP '^otp_modelo_(padrao|[a-f0-9]{16})_(waha|sms)(string $texto): bool
    {
        return mb_strlen($texto) <= 300 && substr_count($texto, '{{codigo}}') === 1
            && substr_count($texto, '{{marca}}') === 1
            && !preg_match('~https?://|www\.|[<>]|\{\{(?!(?:codigo|marca)\}\})~i', $texto);
    }

    /** Contadores diários agregados, sem telefone, código ou conteúdo. */
    public function contar(string $canal, string $resultado): void
    {
        if (!in_array($canal, ['meta', 'waha', 'sms'], true) || !in_array($resultado, ['aceito', 'falha', 'incerto'], true)) return;
        try {
            $chave = 'otp_stat_' . date('Ymd') . '_' . $canal . '_' . $resultado;
            $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo) VALUES (?, '1', 'texto') ON DUPLICATE KEY UPDATE valor = CAST(valor AS UNSIGNED) + 1")->execute([$chave]);
            if (random_int(1, 100) === 1) {
                $this->db->prepare("DELETE FROM configuracoes WHERE chave REGEXP '^otp_stat_[0-9]{8}_(meta|waha|sms)_(aceito|falha|incerto)$' AND SUBSTRING(chave, 10, 8) < ?")->execute([date('Ymd', time() - 30 * 86400)]);
            }
        } catch (Throwable) {
            // Métricas não interferem na autenticação.
        }
    }

    public function resumo(): array
    {
        $q = $this->db->prepare('SELECT chave, valor FROM configuracoes WHERE chave LIKE ?');
        $q->execute(['otp_stat_' . date('Ymd') . '_%']);
        $r = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        $saida = [];
        foreach (['meta', 'waha', 'sms'] as $canal) {
            foreach (['aceito', 'falha', 'incerto'] as $estado) {
                $saida[$canal][$estado] = (int) ($r['otp_stat_' . date('Ymd') . '_' . $canal . '_' . $estado] ?? 0);
            }
        }
        return $saida;
    }
}
");
        $r = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            if (preg_match('/\Aotp_modelo_(padrao|[a-f0-9]{16})_(waha|sms)\z/', $linha['chave'], $m)) {
                $r[$m[1]][$m[2]] = ['total' => (int) $linha['valor'], 'ultimo' => $linha['updated_at']];
            }
        }
        return $r;
    }

    public static function modeloValido(string $texto): bool
    {
        return mb_strlen($texto) <= 300 && substr_count($texto, '{{codigo}}') === 1
            && substr_count($texto, '{{marca}}') === 1
            && !preg_match('~https?://|www\.|[<>]|\{\{(?!(?:codigo|marca)\}\})~i', $texto);
    }

    /** Contadores diários agregados, sem telefone, código ou conteúdo. */
    public function contar(string $canal, string $resultado): void
    {
        if (!in_array($canal, ['meta', 'waha', 'sms'], true) || !in_array($resultado, ['aceito', 'falha', 'incerto'], true)) return;
        try {
            $chave = 'otp_stat_' . date('Ymd') . '_' . $canal . '_' . $resultado;
            $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo) VALUES (?, '1', 'texto') ON DUPLICATE KEY UPDATE valor = CAST(valor AS UNSIGNED) + 1")->execute([$chave]);
            if (random_int(1, 100) === 1) {
                $this->db->prepare("DELETE FROM configuracoes WHERE chave REGEXP '^otp_stat_[0-9]{8}_(meta|waha|sms)_(aceito|falha|incerto)$' AND SUBSTRING(chave, 10, 8) < ?")->execute([date('Ymd', time() - 30 * 86400)]);
            }
        } catch (Throwable) {
            // Métricas não interferem na autenticação.
        }
    }

    public function resumo(): array
    {
        $q = $this->db->prepare('SELECT chave, valor FROM configuracoes WHERE chave LIKE ?');
        $q->execute(['otp_stat_' . date('Ymd') . '_%']);
        $r = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        $saida = [];
        foreach (['meta', 'waha', 'sms'] as $canal) {
            foreach (['aceito', 'falha', 'incerto'] as $estado) {
                $saida[$canal][$estado] = (int) ($r['otp_stat_' . date('Ymd') . '_' . $canal . '_' . $estado] ?? 0);
            }
        }
        return $saida;
    }
}
