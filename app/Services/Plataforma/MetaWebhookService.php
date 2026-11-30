<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Core\Config;
use Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;

final class MetaWebhookService
{
    private readonly MetaWebhookRepository $repo;

    public function __construct(private readonly PDO $db, private readonly UsuarioLogado $usuario)
    {
        $this->repo = new MetaWebhookRepository($db);
    }

    public function estado(): array
    {
        $cfg = $this->repo->buscar();
        $pronto = Esquema::tem($this->db, 'meta_otp_status');
        return [
            'configurado' => $cfg !== null,
            'waba_id' => (string) ($cfg['waba_id'] ?? ''),
            'verify_token' => (string) ($cfg['verify_token'] ?? ''),
            'url' => rtrim(Config::get('APP_URL', 'https://deliveryzim.com.br'), '/') . '/webhooks/meta',
            'pronto' => $pronto,
            'historico' => $pronto ? (new MetaOtpEnvioRepository($this->db))->resumo() : null,
        ];
    }

    public function salvar(string $wabaId, string $secret, bool $renovar): Resultado
    {
        if (!Cripto::disponivel() || !Esquema::tem($this->db, 'meta_otp_status')) {
            return Resultado::falha('O monitoramento ainda não está disponível.');
        }
        $atual = $this->repo->buscar();
        $secret = $secret !== '' ? $secret : (string) ($atual['app_secret'] ?? '');
        if (preg_match('/\A[0-9]{5,32}\z/', $wabaId) !== 1 || preg_match('/\A[a-fA-F0-9]{32}\z/', $secret) !== 1) {
            return Resultado::falha('Confira o WABA ID e a chave secreta do aplicativo Meta.');
        }
        $token = $renovar || empty($atual['verify_token']) ? bin2hex(random_bytes(32)) : $atual['verify_token'];
        $this->repo->salvar(['waba_id' => $wabaId, 'app_secret' => $secret, 'verify_token' => $token]);
        Auditoria::registrar($this->usuario, 'Webhook Meta OTP: configuração salva', 'Segredos protegidos.');
        return Resultado::sucesso('Webhook configurado. Copie a URL e o token de verificação para a Meta.');
    }
}
