<?php

declare(strict_types=1);

namespace Cardapim\Services\Cliente;

use Cardapim\Modules\Integracoes\MetaOtpApi;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use PDO;
use Throwable;

/** Seleciona o canal oficial apenas no login do cliente final. */
final class MetaOtpPlataforma implements CanalCodigo
{
    public function __construct(private readonly MetaOtpApi $api)
    {
    }

    public static function canalDaPlataforma(PDO $db): CanalCodigo
    {
        try {
            $dados = (new MetaOtpRepository($db))->buscar();
            if (($dados['ativo'] ?? false) === true
                && MetaOtpApi::configuracaoValida((string) ($dados['phone_id'] ?? ''), (string) ($dados['token'] ?? ''), (string) ($dados['modelo'] ?? ''))) {
                return new self(new MetaOtpApi($dados['phone_id'], $dados['token'], $dados['modelo']));
            }
        } catch (Throwable $erro) {
            error_log('[Deliveryzim] Configuração Meta OTP indisponível: ' . get_class($erro));
        }
        return new WhatsAppPlataforma($db);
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
        $this->api->enviarCodigo($telefone, $codigo);
    }
}
