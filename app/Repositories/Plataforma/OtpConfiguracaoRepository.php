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
