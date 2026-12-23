<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\Response;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\MetaOtpService;
use Cardapim\Services\Plataforma\MetaWebhookService;
use Cardapim\Services\Plataforma\MetaRestaurantesConfig;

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
            'piloto' => (new MetaRestaurantesConfig($this->db))->estado(),
            'pageStyles' => ['css/integracoes-comunicacao.css'],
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

    public function pilotoSalvar(): Response
    {
        return $this->acao(function (): Resultado {
            try {
                (new MetaRestaurantesConfig($this->db))->salvar($this->post('app_id'), $this->post('config_id'), $this->post('slug'), $this->post('piloto_ativo') === '1',
                    $this->post('todas') === '1', $this->post('aplicativo') === '1');
                \Cardapim\Services\Auditoria::registrar($this->usuario,'Meta: piloto de restaurantes','Todas as lojas: ' . ($this->post('todas') === '1' ? 'sim' : 'não') . '. Número do aplicativo: ' . ($this->post('aplicativo') === '1' ? 'sim' : 'não') . '.');
                return Resultado::sucesso('Configuração salva.');
            } catch (\DomainException $e) {
                return Resultado::falha($e->getMessage());
            }
        });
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
