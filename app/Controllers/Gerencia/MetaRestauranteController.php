<?php
declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\Gerencia\MetaRestauranteRepository;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Plataforma\MetaRestaurantesConfig;
use Cardapim\Shared\Seguranca\Cripto;
use Cardapim\Shared\Validation\Documento;
use Throwable;

final class MetaRestauranteController extends BaseGerencia
{
    private function loja(): int { return (int) $this->restaurante['id']; }
    private function repo(): MetaRestauranteRepository { return new MetaRestauranteRepository($this->db); }
    private function config(): MetaRestaurantesConfig { return new MetaRestaurantesConfig($this->db); }
    private function destino(): string { return $this->url('integracoes/meta'); }

    public function inicio(string $slug): Response
    {
        if ($r = $this->entrar($slug)) { return $r; }
        $liberado = $this->config()->liberado($slug);
        $conta = $liberado ? $this->repo()->buscar($this->loja()) : null;
        $modelos = [];
        $erro = '';
        if ($conta && $conta['credenciais'] && $conta['registrado'] && $conta['inscrito']) {
            try {
                $modelos = (new MetaRestauranteApi())->modelos($conta['waba_id'],Cripto::decifrar($conta['credenciais']));
            } catch (Throwable) { $erro = 'Não foi possível consultar os modelos. Confira a autorização e a conta na Meta.'; }
        }
        if ($conta !== null) { $conta['conectado'] = !empty($conta['credenciais']); unset($conta['credenciais']); }
        $cfg = $liberado ? $this->config()->estado() : [];
        return $this->tela('gerencia/integracoes/meta','integracoes','WhatsApp oficial',[
            'liberado'=>$liberado,'conta'=>$conta,'cfg'=>$cfg,'modelos'=>$modelos,'erro'=>$erro,
            'envios'=>$liberado ? $this->repo()->recentes($this->loja()) : [],
            'pageScripts'=> $liberado ? ['js/meta-restaurante.js'] : [],
        ]);
    }

    public function conectar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            $cfg = $this->config()->estado();
            $webhook = (new MetaWebhookRepository($this->db))->buscar();
            $central = (new MetaOtpRepository($this->db))->buscar();
            $waba = $this->post('waba_id'); $phone = $this->post('phone_id');
            if (!MetaRestauranteApi::idValido($waba) || !MetaRestauranteApi::idValido($phone)
                || empty($webhook['waba_id']) || empty($central['phone_id'])
                || $waba === $webhook['waba_id'] || $phone === $central['phone_id']) {
                throw new \DomainException('Use uma conta e número próprios do restaurante, não o número de autenticação da plataforma.');
            }
            $api = new MetaRestauranteApi();
            $token = $api->trocar($cfg['app_id'],(string)($webhook['app_secret'] ?? ''),$this->post('code'));
            $numero = $api->verificarConta($waba,$phone,$token);
            $this->repo()->vincular($this->loja(),$waba,$phone,$numero,$token);
            Auditoria::registrar($this->usuario,'Meta: autorização da loja','Ativos verificados; credenciais protegidas.');
            return 'Autorização recebida. Complete o registro e a inscrição abaixo.';
        });
    }

    public function registrar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            [$c,$token] = $this->autorizacao();
            if (!$c['registrado']) {
                (new MetaRestauranteApi())->registrar($c['phone_id'],$token,$this->post('pin'));
                $this->repo()->marcar($this->loja(),'registrado',$c);
            }
            return 'Registro do número confirmado.';
        });
    }

    public function inscrever(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            [$c,$token] = $this->autorizacao();
            if (!$c['registrado']) { throw new \DomainException('Registre o número primeiro.'); }
            (new MetaRestauranteApi())->inscrever($c['waba_id'],$token);
            $this->repo()->marcar($this->loja(),'inscrito',$c);
            return 'Inscrição confirmada. Confira o faturamento da conta na Meta.';
        });
    }

    public function testar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            [$c,$token] = $this->autorizacao();
            if (!$c['registrado'] || !$c['inscrito'] || $this->post('consentimento') !== '1') {
                throw new \DomainException('Conclua a configuração e confirme o consentimento do destinatário.');
            }
            $numero = Documento::normalizarTelefone($this->post('telefone'));
            $api = new MetaRestauranteApi();
            $modelo = $this->post('modelo');
            if ($numero === null || !isset($api->modelos($c['waba_id'],$token)[$modelo])) {
                throw new \DomainException('Escolha um modelo de utilidade aprovado e um celular válido.');
            }
            $id = $this->repo()->criarEnvio($this->loja(),$c['phone_id']);
            try {
                $msg = $api->enviar($c['phone_id'],$token,$numero,$modelo,$id);
            } catch (IntegracaoErro $e) {
                $this->repo()->falha($this->loja(),$id);
                throw $e;
            }
            $this->repo()->status($this->loja(),$c['phone_id'],$id,$msg,1);
            Auditoria::registrar($this->usuario,'Meta: teste de mensagem','Envio de modelo de utilidade autorizado pelo gerente.');
            return 'Envio aceito. Confira o celular e atualize o histórico.';
        });
    }

    public function desconectar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            $this->repo()->desconectar($this->loja());
            Auditoria::registrar($this->usuario,'Meta: desconexão local','Credencial removida; número reservado à mesma loja.');
            return 'Conexão local removida. Revogue também o acesso do Deliveryzim nas configurações comerciais da Meta, se desejar.';
        }, true);
    }

    private function autorizacao(): array
    {
        $c = $this->repo()->buscar($this->loja());
        if (!$c || empty($c['credenciais'])) { throw new \DomainException('Conecte a conta pela Meta primeiro.'); }
        return [$c,Cripto::decifrar($c['credenciais'])];
    }

    private function acao(string $slug, callable $f, bool $desconectar = false): Response
    {
        if ($r = $this->entrar($slug,true)) { return $r; }
        if (!$this->config()->liberado($slug) && !($desconectar && \Cardapim\Shared\Esquema::tem($this->db,'meta_restaurantes'))) {
            return $this->voltar($this->destino(),'erro','Integração ainda não liberada.');
        }
        if (!$desconectar && !RateLimiter::padrao(12,3600)->permitir('meta-loja|' . $this->loja())) {
            return $this->voltar($this->destino(),'erro','Limite de operações atingido. Tente em uma hora.');
        }
        try {
            return $this->voltar($this->destino(),'sucesso',$f());
        } catch (IntegracaoErro|\DomainException $e) {
            return $this->voltar($this->destino(),'erro',$e->getMessage());
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Meta restaurante: ' . get_class($e));
            return $this->voltar($this->destino(),'erro','Não foi possível concluir. Confira a conta e tente novamente.');
        }
    }
}
