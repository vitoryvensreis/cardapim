<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\Database;
use Cardapim\Core\Response;
use Cardapim\Modules\Integracoes\MetaWebhook;
use Cardapim\Repositories\Plataforma\EnvioMensagemRepository;
use Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Shared\Esquema;
use Throwable;

final class MetaWebhookController
{
    public function verificar(): Response
    {
        try {
            $cfg = (new MetaWebhookRepository(Database::connect()))->buscar();
            $desafio = MetaWebhook::desafio($_GET, (string) ($cfg['verify_token'] ?? ''));
            return $desafio === null
                ? Response::json(['erro' => 'Verificação inválida.'], 403)
                : new Response($desafio, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
        } catch (Throwable $e) {
            return Response::json(['erro' => 'Serviço indisponível.'], 503);
        }
    }

    public function receber(): Response
    {
        $corpo = file_get_contents('php://input', false, null, 0, 3145729);
        if (!is_string($corpo) || strlen($corpo) > 3145728) {
            return Response::json(['erro' => 'Payload inválido.'], 413);
        }
        try {
            $db = Database::connect();
            $cfg = (new MetaWebhookRepository($db))->buscar();
            $assinatura = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
            if (!MetaWebhook::assinaturaValida($corpo, $assinatura, (string) ($cfg['app_secret'] ?? ''))) {
                return Response::json(['erro' => 'Assinatura inválida.'], 403);
            }
            $dados = json_decode($corpo, true, 64);
            if (!is_array($dados)) {
                return Response::json(['erro' => 'Payload inválido.'], 400);
            }
            if (!Esquema::tem($db, 'meta_otp_status')) {
                return Response::json(['erro' => 'Monitoramento indisponível.'], 503);
            }
            $otp = (new MetaOtpRepository($db))->buscar();
            $phoneId = (string) ($otp['phone_id'] ?? '');
            $repo = new MetaOtpEnvioRepository($db);
            foreach (MetaWebhook::extrair($dados, (string) ($cfg['waba_id'] ?? ''), $phoneId) as $evento) {
                if ($evento['id'] !== null) {
                    $repo->registrar($evento['id'], $phoneId, $evento['message_id'], $evento['situacao']);
                } else {
                    $repo->registrarPorMensagem($phoneId, $evento['message_id'], $evento['situacao']);
                }
            }
            self::anotarEnvios($db, $dados, (string) ($cfg['waba_id'] ?? ''), $phoneId);
            if (Esquema::tem($db, 'meta_restaurantes')) {
                $lojas = new \Cardapim\Repositories\Gerencia\MetaRestauranteRepository($db);
                $entries = is_array($dados['entry'] ?? null) ? $dados['entry'] : [];
                foreach ($entries as $entry) {
                    $waba = is_array($entry) ? ($entry['id'] ?? '') : '';
                    if (!is_string($waba) || $waba === ($cfg['waba_id'] ?? '') || !\Cardapim\Modules\Integracoes\MetaRestauranteApi::idValido($waba)) {
                        continue;
                    }
                    \Cardapim\Services\WhatsApp\WhatsAppOficial::receber($db, $entry);
                    foreach ($lojas->contasPorWaba($waba) as $loja) {
                        foreach (MetaWebhook::extrair(['object'=>$dados['object'] ?? '', 'entry'=>[$entry]], $waba, $loja['phone_id'], 'deliveryzim-loja:') as $evento) {
                            // O hash da mensagem é vinculado apenas a uma loja e número conhecidos.
                            $lojas->status((int)$loja['id_restaurante'],$loja['phone_id'],$evento['id'],$evento['message_id'],$evento['situacao']);
                        }
                    }
                }
            }
            return Response::json(['ok' => true]);
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Meta webhook indisponível: ' . get_class($e));
            return Response::json(['erro' => 'Serviço indisponível.'], 503);
        }
    }

    /** Entrega e cobranca de cada mensagem, para o relatorio do adm. Falha aqui nao pode fazer a Meta repetir o aviso. @param array<string,mixed> $dados */
    private static function anotarEnvios(\PDO $db, array $dados, string $waba, string $phoneId): void
    {
        try {
            if (!Esquema::tem($db, 'envios') || ($dados['object'] ?? null) !== 'whatsapp_business_account') {
                return;
            }
            $repo = new EnvioMensagemRepository($db);
            $lojas = Esquema::tem($db, 'meta_restaurantes') ? new \Cardapim\Repositories\Gerencia\MetaRestauranteRepository($db) : null;
            foreach (array_filter((array) ($dados['entry'] ?? []), 'is_array') as $entry) {
                $id = (string) ($entry['id'] ?? '');
                if ($id !== '' && $id === $waba && $phoneId !== '') {
                    $repo->daMeta($entry, $phoneId, 0);
                    continue;
                }
                foreach ($id === '' || $lojas === null ? [] : $lojas->contasPorWaba($id) as $loja) {
                    $repo->daMeta($entry, (string) $loja['phone_id'], (int) $loja['id_restaurante']);
                }
            }
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Meta webhook, registro de envios: ' . get_class($e));
        }
    }
}
