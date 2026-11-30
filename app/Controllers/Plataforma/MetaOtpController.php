<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\Response;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\MetaOtpService;
use Cardapim\Services\Plataforma\MetaWebhookService;

final class MetaOtpController extends BasePlataforma
{
    private const URL = '/painel/integracoes/meta';

    public function inicio(): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        return $this->tela('plataforma/integracoes/meta', 'integracoes', 'Meta WhatsApp', [
            'meta' => $this->servico()->estado(),
            'webhook' => (new MetaWebhookService($this->db, $this->usuario))->estado(),
            'pageScripts' => ['js/forms.js'],
        ]);
    }

    public function salvar(): Response
    {
        return $this->acao(fn (): Resultado => $this->servico()->salvar($this->post('phone_id'), $this->post('token'), $this->post('modelo')));
    }

    public function testar(): Response
    {
        return $this->acao(fn (): Resultado => $this->servico()->testar($this->post('telefone')));
    }

    public function ativar(): Response
    {
        return $this->acao(fn (): Resultado => $this->servico()->ativar(true));
    }

    public function desativar(): Response
    {
        return $this->acao(fn (): Resultado => $this->servico()->ativar(false));
    }

    public function webhookSalvar(): Response
    {
        return $this->acao(fn (): Resultado => (new MetaWebhookService($this->db, $this->usuario))
            ->salvar($this->post('waba_id'), $this->post('app_secret'), false));
    }

    public function webhookRenovar(): Response
    {
        return $this->acao(fn (): Resultado => (new MetaWebhookService($this->db, $this->usuario))
            ->salvar($this->post('waba_id'), '', true));
    }

    private function acao(callable $executar): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        return $this->responder($executar(), self::URL);
    }

    private function servico(): MetaOtpService
    {
        return new MetaOtpService($this->db, $this->usuario);
    }
}
