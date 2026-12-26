<?php

declare(strict_types=1);

namespace Cardapim\Services\Cliente;

use Cardapim\Modules\Integracoes\MetaOtpApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository;
use Cardapim\Shared\Esquema;
use PDO;
use Throwable;

/** Monitoramento opcional: nunca conserva o telefone do cliente ou seu OTP. */
final class MetaOtpRastreado
{
    public static function enviar(PDO $db, MetaOtpApi $api, string $phoneId, string $telefone, string $codigo, string $tipo): ?string
    {
        $repo = new MetaOtpEnvioRepository($db);
        $id = null;
        try {
            if (Esquema::tem($db, 'meta_otp_status')) {
                $candidato = bin2hex(random_bytes(16));
                $repo->criar($candidato, $phoneId, $tipo);
                $id = $candidato;
                if (random_int(1, 50) === 1) {
                    $repo->limpar();
                }
            }
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Registro Meta OTP indisponível: ' . get_class($e));
        }
        \Cardapim\Shared\Http\RegistroEnvios::motivo($tipo === 'teste' ? 'teste' : 'codigo');
        try {
            $mensagem = $api->enviarCodigo($telefone, $codigo, $id);
        } catch (Throwable $e) {
            if ($id !== null && $e instanceof IntegracaoErro && !$e->envioIncerto()) {
                try {
                    $repo->falhaImediata($id);
                } catch (Throwable $registro) {
                    error_log('[Deliveryzim] Registro Meta OTP indisponível: ' . get_class($registro));
                }
            }
            throw $e;
        }
        if ($id !== null) {
            try {
                $repo->registrar($id, $phoneId, $mensagem, 1);
            } catch (Throwable $e) {
                error_log('[Deliveryzim] Registro Meta OTP indisponível: ' . get_class($e));
            }
        }
        return $id;
    }
}
