<?php

declare(strict_types=1);

namespace Cardapim\Services\Cliente;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\ProvedorWhatsApp;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use PDO;

/**
 * Envio de mensagens pelo WhatsApp DA PLATAFORMA (conectado pelo adm_master em /painel/integracoes/whatsapp).
 * Usado para os codigos de verificacao do cliente final. Nunca usa o WhatsApp de um restaurante.
 */
final class WhatsAppPlataforma implements CanalCodigo
{
    public function __construct(private readonly PDO $db, private readonly ?ProvedorWhatsApp $api = null)
    {
    }

    public function canal(): string
    {
        return 'whatsapp';
    }

    public function enviarCodigo(string $telefone, string $codigo): void
    {
        $this->enviar($telefone, CodigoVerificacao::mensagem($codigo));
    }

    public function disponivel(): bool
    {
        $integracao = (new IntegracaoRepository($this->db))->buscar(null, 'whatsapp');
        return ($this->api ?? WhatsAppProvedores::daIntegracao($integracao['dados']))->configurado()
            && $integracao['status'] === 'conectado' && is_string($integracao['dados']['sessao'] ?? null)
            && !WhatsAppProvedores::legado($integracao['dados']);
    }

    /** Consulta real antes de selecionar o canal auxiliar; timeout limitado. */
    public function disponivelAgora(): bool
    {
        try {
            if (!$this->disponivel()) return false;
            $repo = new IntegracaoRepository($this->db);
            $i = $repo->buscar(null, 'whatsapp');
            $sessao = $i['dados']['sessao'] ?? '';
            $token = $repo->credenciais(null, 'whatsapp')['token'] ?? '';
            if (!is_string($sessao) || !preg_match('/\Adeliveryzim_plataforma_[a-f0-9]{8}\z/', $sessao) || !is_string($token) || $token === '') return false;
            $api = $this->api ?? new \Cardapim\Modules\Integracoes\WahaApi(new \Cardapim\Shared\Http\ClienteHttp(3));
            return ($api->estado($sessao, $token)['status'] ?? null) === 'CONNECTED';
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param string $whatsapp DDD + numero (10 ou 11 digitos) */
    public function enviar(string $whatsapp, string $mensagem): void
    {
        $repo = new IntegracaoRepository($this->db);
        $integracao = $repo->buscar(null, 'whatsapp');
        $sessao = $integracao['dados']['sessao'] ?? null;
        $token = $repo->credenciais(null, 'whatsapp')['token'] ?? null;
        $api = $this->api ?? WhatsAppProvedores::daIntegracao($integracao['dados']);
        if (!$api->configurado() || $integracao['status'] !== 'conectado' || !is_string($sessao) || !is_string($token) || $token === ''
            || WhatsAppProvedores::legado($integracao['dados'])) {
            throw new IntegracaoErro('O envio de códigos pelo WhatsApp está indisponível no momento. Tente de novo em alguns minutos.');
        }
        \Cardapim\Shared\Http\RegistroEnvios::motivo('codigo');
        $api->enviarTexto($sessao, $token, '55' . $whatsapp, $mensagem);
    }
}
