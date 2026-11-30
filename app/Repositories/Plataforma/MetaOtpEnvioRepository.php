<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use PDO;

final class MetaOtpEnvioRepository
{
    public const SITUACOES = [0 => 'Pendente', 1 => 'Aceito', 2 => 'Enviado', 3 => 'Falha', 4 => 'Entregue', 5 => 'Lido'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function criar(string $id, string $phoneId, string $tipo): void
    {
        $q = $this->db->prepare('INSERT INTO meta_otp_envios (id, phone_id, tipo) VALUES (?, ?, ?)');
        $q->execute([$id, $phoneId, $tipo]);
    }

    /** Vincula o ID da Meta somente a um envio conhecido e nunca regride o estado. */
    public function registrar(string $id, string $phoneId, string $messageId, int $situacao): void
    {
        $hash = hash('sha256', $messageId);
        $q = $this->db->prepare('UPDATE meta_otp_envios SET message_hash = COALESCE(message_hash, ?), atualizado_em = IF(situacao < ?, NOW(), atualizado_em), situacao = GREATEST(situacao, ?) WHERE id = ? AND phone_id = ? AND (message_hash IS NULL OR message_hash = ?)');
        $q->execute([$hash, $situacao, $situacao, $id, $phoneId, $hash]);
    }

    public function registrarPorMensagem(string $phoneId, string $messageId, int $situacao): void
    {
        $q = $this->db->prepare('UPDATE meta_otp_envios SET atualizado_em = IF(situacao < ?, NOW(), atualizado_em), situacao = GREATEST(situacao, ?) WHERE phone_id = ? AND message_hash = ?');
        $q->execute([$situacao, $situacao, $phoneId, hash('sha256', $messageId)]);
    }

    public function falhaImediata(string $id): void
    {
        $q = $this->db->prepare('UPDATE meta_otp_envios SET atualizado_em = NOW(), situacao = 3 WHERE id = ? AND situacao = 0');
        $q->execute([$id]);
    }

    public function falhou(string $id): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM meta_otp_envios WHERE id = ? AND tipo = 'login' AND situacao = 3");
        $q->execute([$id]);
        return $q->fetchColumn() !== false;
    }

    public function resumo(): array
    {
        $q = $this->db->query('SELECT situacao, COUNT(*) AS total FROM meta_otp_envios WHERE criado_em >= NOW() - INTERVAL 7 DAY GROUP BY situacao');
        $contagens = array_fill(0, 6, 0);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $contagens[(int) $r['situacao']] = (int) $r['total'];
        }
        $recentes = $this->db->query('SELECT tipo, situacao, criado_em, atualizado_em FROM meta_otp_envios ORDER BY criado_em DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
        return ['contagens' => $contagens, 'recentes' => $recentes];
    }

    public function limpar(): void
    {
        $this->db->exec('DELETE FROM meta_otp_envios WHERE criado_em < NOW() - INTERVAL 30 DAY LIMIT 500');
    }
}
