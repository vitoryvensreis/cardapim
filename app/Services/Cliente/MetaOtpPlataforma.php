<?php

declare(strict_types=1);

namespace Cardapim\Services\Cliente;

use Cardapim\Modules\Integracoes\MetaOtpApi;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository;
use Cardapim\Shared\Esquema;
use PDO;
use Throwable;

/** Seleciona o canal oficial apenas no login do cliente final. */
final class MetaOtpPlataforma implements CanalCodigo
{
    private ?string $ultimoEnvio = null;

    public function __construct(private readonly MetaOtpApi $api, private readonly ?PDO $db = null, private readonly string $phoneId = '')
    {
    }

    public static function canalDaPlataforma(PDO $db): CanalCodigo
    {
        return self::oficial($db) ?? new WhatsAppPlataforma($db);
    }

    public static function oficial(PDO $db): ?self
    {
        try {
            $dados = (new MetaOtpRepository($db))->buscar();
            if (($dados['ativo'] ?? false) === true
                && MetaOtpApi::configuracaoValida((string) ($dados['phone_id'] ?? ''), (string) ($dados['token'] ?? ''), (string) ($dados['modelo'] ?? ''))) {
                return new self(new MetaOtpApi($dados['phone_id'], $dados['token'], $dados['modelo']), $db, $dados['phone_id']);
            }
        } catch (Throwable $erro) {
            error_log('[Deliveryzim] Configuração Meta OTP indisponível: ' . get_class($erro));
        }
        return null;
    }

    public function canal(): string
    {
        return 'whatsapp';
    }

    public function disponivel(): bool
    {
        return true;
    }

    public function enviarCodigo(string $telefone, string $codigo): void
    {
        $this->ultimoEnvio = null;
        if ($this->db === null) {
            $this->api->enviarCodigo($telefone, $codigo);
            return;
        }
        $this->ultimoEnvio = MetaOtpRastreado::enviar($this->db, $this->api, $this->phoneId, $telefone, $codigo, 'login');
    }
    public function ultimoEnvio(): ?string
    {
        return $this->ultimoEnvio;
    }

    public function falhou(string $id): bool
    {
        try {
            return $this->db !== null && Esquema::tem($this->db, 'meta_otp_status')
                && (new MetaOtpEnvioRepository($this->db))->falhou($id);
        } catch (Throwable $erro) {
            return false;
        }
    }
}
