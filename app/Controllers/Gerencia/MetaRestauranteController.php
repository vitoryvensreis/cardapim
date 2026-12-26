<?php
declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\MetaRestauranteRepository;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Plataforma\MetaRestaurantesConfig;
use Cardapim\Services\WhatsApp\WhatsAppOficial;
use Cardapim\Shared\Esquema;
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
        $avisos = [];
        $emUso = $liberado && WhatsAppOficial::emUso($this->db,$this->loja());
        if ($conta && $conta['credenciais'] && $conta['registrado'] && $conta['inscrito']) {
            try {
                $token = Cripto::decifrar($conta['credenciais']);
                $modelos = (new MetaRestauranteApi())->modelos($conta['waba_id'],$token);
                $avisos = $emUso ? WhatsAppOficial::modelos(new MetaRestauranteApi(),$conta['waba_id'],$token) : [];
            } catch (Throwable) { $erro = 'Não foi possível consultar os modelos. Confira a autorização e a conta na Meta.'; }
        }
        if ($conta !== null) { $conta['conectado'] = !empty($conta['credenciais']); unset($conta['credenciais']); }
        $cfg = $liberado ? $this->config()->estado() : [];
        return $this->tela('gerencia/integracoes/meta','integracoes','WhatsApp oficial',[
            'liberado'=>$liberado,'conta'=>$conta,'cfg'=>$cfg,'modelos'=>$modelos,'erro'=>$erro,'emUso'=>$emUso,'avisos'=>$avisos,
            'podeUsar'=>Esquema::tem($this->db,'meta_oficial'),
            'envios'=>$liberado ? $this->repo()->recentes($this->loja()) : [],
            'pageStyles' => ['css/integracoes.css'],
            'pageScripts'=> $liberado ? ['js/meta-restaurante.js','js/forms.js'] : [],
        ]);
    }

    public function conectar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            $cfg = $this->config()->estado();
            $webhook = (new MetaWebhookRepository($this->db))->buscar();
            $central = (new MetaOtpRepository($this->db))->buscar();
            $waba = $this->post('waba_id'); $phone = $this->post('phone_id');
            // Numero que continua no aplicativo do celular: a Meta so informa a conta; o numero e conferido no servidor.
            $aplicativo = $cfg['aplicativo'] && $this->post('aplicativo') === '1';
            if (!MetaRestauranteApi::idValido($waba) || (!$aplicativo && !MetaRestauranteApi::idValido($phone))
                || empty($webhook['waba_id']) || empty($central['phone_id'])) {
                throw new \DomainException('A Meta não informou a conta e o número. Tente conectar de novo.');
            }
            $api = new MetaRestauranteApi();
            $secret = (string)($webhook['app_secret'] ?? '');
            $token = $api->trocar($cfg['app_id'],$secret,$this->post('code'));
            [$phone,$numero] = $aplicativo ? $api->numeroDoAplicativo($waba,$token) : [$phone,$api->verificarConta($waba,$phone,$token)];
            if ($waba === $webhook['waba_id'] || $phone === $central['phone_id']) {
                throw new \DomainException('Use uma conta e número próprios do restaurante, não o número de autenticação da plataforma.');
            }
            try {
                $expira = $api->situacaoToken($cfg['app_id'],$secret,$token)['expira'];
            } catch (IntegracaoErro) { $expira = null; } // o vigia confere e grava a validade depois
            try {
                $this->repo()->vincular($this->loja(),$waba,$phone,$numero,$token,$aplicativo,$expira);
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') { throw $e; }
                throw new \DomainException('Este número já está conectado a outro restaurante. Fale com o suporte.');
            }
            Auditoria::registrar($this->usuario,'Meta: autorização da loja',$aplicativo ? 'Número mantido também no aplicativo WhatsApp Business.' : 'Ativos verificados; credenciais protegidas.');
            $conta = $this->repo()->buscar($this->loja());
            if (WhatsAppOficial::emUso($this->db,$this->loja())) {
                WhatsAppOficial::ligar($this->db,$this->loja(),$conta,$token); // conectou de novo: o canal volta com a autorizacao nova
            }
            if (!$conta['registrado']) {
                return 'Autorização recebida. Complete o registro e a inscrição abaixo.';
            }
            $api->inscrever($waba,$token);
            $this->repo()->marcar($this->loja(),'inscrito',$conta);
            if ($aplicativo) {
                $api->concluirAplicativo($phone,$token);
            }
            return 'Número conectado. Falta só escolher se ele cuida dos avisos e do bot, abaixo.';
        });
    }

    /** O numero oficial passa a cuidar dos avisos de pedido, das boas-vindas e do bot (junto com o QR Code, se houver). */
    public function usar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            [$c,$token] = $this->autorizacao();
            if (!$c['registrado'] || !$c['inscrito'] || !Esquema::tem($this->db,'meta_oficial')) {
                throw new \DomainException('Conclua a conexão do número primeiro.');
            }
            $qr = (new IntegracaoRepository($this->db))->buscar($this->loja(),'whatsapp');
            $numero = WhatsAppOficial::contato((string) $c['numero']);
            if ($qr['status'] !== 'desconectado' && $numero !== null && WhatsAppOficial::contato((string) ($qr['dados']['numero'] ?? '')) === $numero) {
                throw new \DomainException('Este mesmo número já está conectado por QR Code. Desconecte em Integrações > WhatsApp ou use outro número: juntos, o cliente receberia tudo em dobro.');
            }
            $criados = WhatsAppOficial::criarModelos(new MetaRestauranteApi(),$c['waba_id'],$token);
            if (!WhatsAppOficial::emUso($this->db,$this->loja())) {
                WhatsAppOficial::ligar($this->db,$this->loja(),$c,$token);
                Auditoria::registrar($this->usuario,'WhatsApp oficial em uso','Número oficial disponível para avisos de pedido, boas-vindas e bot.');
            }
            return $criados > 0 ? 'Pronto. Enviamos ' . $criados . ' modelos de aviso para a análise da Meta, que costuma levar de minutos a 1 dia.' : 'Pronto. O número oficial está em uso.';
        });
    }

    public function parar(string $slug): Response
    {
        return $this->acao($slug, function (): string {
            if (WhatsAppOficial::desligar($this->db,$this->loja())) {
                Auditoria::registrar($this->usuario,'WhatsApp oficial fora de uso','Avisos de pedido, boas-vindas e bot pararam de usar o número oficial.');
            }
            return 'Avisos e bot não usam mais o número oficial. O WhatsApp por QR Code, se houver, continua.';
        }, true);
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
            \Cardapim\Shared\Http\RegistroEnvios::motivo('teste');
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
            WhatsAppOficial::desligar($this->db,$this->loja());
            $this->repo()->desconectar($this->loja());
            Auditoria::registrar($this->usuario,'Meta: desconexão local','Credencial removida.');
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
        if (!$this->config()->liberado($slug) && !($desconectar && Esquema::tem($this->db,'meta_restaurantes'))) {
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
