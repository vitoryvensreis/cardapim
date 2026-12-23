<?php
declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;

final class MetaRestauranteApi
{
    public const VERSAO = 'v27.0';
    private const BASE = 'https://graph.facebook.com/' . self::VERSAO . '/';

    public function __construct(private readonly ClienteHttp $http = new ClienteHttp(10)) {}

    public static function idValido(string $id): bool
    {
        return preg_match('/\A[0-9]{5,32}\z/', $id) === 1;
    }

    private function chamar(string $metodo, string $path, string $token, ?array $corpo = null): array
    {
        try {
            $r = $this->http->enviar($metodo, self::BASE . $path, $token === '' ? [] : ['Authorization' => 'Bearer ' . $token], $corpo);
        } catch (ErroHttp) {
            throw new IntegracaoErro('Não foi possível conectar à Meta.');
        }
        $dados = $r->json();
        if (!$r->ok() || !is_array($dados) || isset($dados['error'])) {
            throw new IntegracaoErro('A Meta recusou a operação (HTTP ' . $r->status . '). Confira as permissões e a conta.');
        }
        return $dados;
    }

    public function trocar(string $app, string $secret, string $codigo): string
    {
        if (!self::idValido($app) || preg_match('/\A[a-fA-F0-9]{32}\z/', $secret) !== 1
            || preg_match('/\A[A-Za-z0-9._~-]{10,4096}\z/', $codigo) !== 1) {
            throw new IntegracaoErro('Autorização inválida. Inicie novamente.');
        }
        $r = $this->chamar('GET', 'oauth/access_token?' . http_build_query(['client_id'=>$app,'client_secret'=>$secret,'code'=>$codigo]), '');
        return self::tokenDe($r);
    }

    private static function tokenDe(array $r): string
    {
        $token = $r['access_token'] ?? null;
        if (!is_string($token) || preg_match('/\A[A-Za-z0-9._~-]{20,4096}\z/', $token) !== 1) {
            throw new IntegracaoErro('A Meta não retornou uma autorização válida.');
        }
        return $token;
    }

    public function verificarConta(string $waba, string $phone, string $token): string
    {
        if (!self::idValido($waba) || !self::idValido($phone)) {
            throw new IntegracaoErro('Conta ou número inválido.');
        }
        $r = $this->chamar('GET', $waba . '/phone_numbers?fields=id,display_phone_number&limit=100', $token);
        foreach ($r['data'] ?? [] as $n) {
            if (($n['id'] ?? null) === $phone && is_string($n['display_phone_number'] ?? null)) {
                return mb_substr($n['display_phone_number'],0,40);
            }
        }
        throw new IntegracaoErro('O número não pertence à conta autorizada.');
    }

    /** Numero que a loja conectou mantendo o aplicativo WhatsApp Business (a Meta so informa a conta). @return array{0:string,1:string} [phone_id, numero] */
    public function numeroDoAplicativo(string $waba, string $token): array
    {
        if (!self::idValido($waba)) {
            throw new IntegracaoErro('Conta inválida.');
        }
        $achados = [];
        foreach ($this->chamar('GET', $waba . '/phone_numbers?fields=id,display_phone_number,is_on_biz_app&limit=100', $token)['data'] ?? [] as $n) {
            if (($n['is_on_biz_app'] ?? false) === true && is_string($n['id'] ?? null) && self::idValido($n['id']) && is_string($n['display_phone_number'] ?? null)) {
                $achados[] = [$n['id'], mb_substr($n['display_phone_number'], 0, 40)];
            }
        }
        if (count($achados) !== 1) {
            throw new IntegracaoErro($achados === [] ? 'A Meta não informou o número do aplicativo. Tente conectar de novo.' : 'Esta conta tem mais de um número no aplicativo. Fale com o suporte.');
        }
        return $achados[0];
    }

    /**
     * Quem mantem o aplicativo tem 24 horas para esta etapa, senao a Meta exige conectar de novo. O Deliveryzim nao usa
     * nem guarda contatos e historico: os campos history e smb_app_state_sync nao sao assinados no aplicativo da Meta.
     */
    public function concluirAplicativo(string $phone, string $token): void
    {
        foreach (['smb_app_state_sync', 'history'] as $tipo) {
            $this->chamar('POST', $phone . '/smb_app_data', $token, ['messaging_product' => 'whatsapp', 'sync_type' => $tipo]);
        }
    }

    /** @return array{valido:bool, expira:?int} expira null = sem prazo */
    public function situacaoToken(string $app, string $secret, string $token): array
    {
        $d = $this->chamar('GET', 'debug_token?' . http_build_query(['input_token' => $token]), $app . '|' . $secret)['data'] ?? null;
        if (!is_array($d) || !is_bool($d['is_valid'] ?? null)) {
            throw new IntegracaoErro('A Meta não informou a situação da autorização.');
        }
        $expira = (int) ($d['expires_at'] ?? 0);
        return ['valido' => $d['is_valid'], 'expira' => $expira > 0 ? $expira : null];
    }

    /** Autorizacao nova com mais 60 dias, sem a loja precisar entrar na Meta. */
    public function renovar(string $app, string $secret, string $token): string
    {
        $r = $this->chamar('GET', 'oauth/access_token?' . http_build_query(['grant_type' => 'fb_exchange_token', 'client_id' => $app, 'client_secret' => $secret,
            'set_token_expires_in_60_days' => 'true', 'fb_exchange_token' => $token]), '');
        return self::tokenDe($r);
    }

    /** @return array<string,string> nome => situacao, dos modelos que comecam com $prefixo */
    public function situacaoModelos(string $waba, string $token, string $prefixo): array
    {
        if (!self::idValido($waba)) {
            throw new IntegracaoErro('Conta inválida.');
        }
        $r = [];
        foreach ($this->chamar('GET', $waba . '/message_templates?' . http_build_query(['fields' => 'name,status,language', 'limit' => 200]), $token)['data'] ?? [] as $m) {
            if (is_string($m['name'] ?? null) && str_starts_with($m['name'], $prefixo) && ($m['language'] ?? '') === 'pt_BR') {
                $r[$m['name']] = (string) ($m['status'] ?? '');
            }
        }
        return $r;
    }

    /** @param list<string> $exemplos um por variavel */
    public function criarModelo(string $waba, string $token, string $nome, string $texto, array $exemplos): void
    {
        $this->chamar('POST', $waba . '/message_templates', $token, ['name' => $nome, 'language' => 'pt_BR', 'category' => 'UTILITY',
            'components' => [['type' => 'BODY', 'text' => $texto, 'example' => ['body_text' => [$exemplos]]]]]);
    }

    public function registrar(string $phone, string $token, string $pin): void
    {
        if (!self::idValido($phone) || preg_match('/\A[0-9]{6}\z/', $pin) !== 1) {
            throw new IntegracaoErro('Informe um PIN de seis dígitos.');
        }
        if (($this->chamar('POST',$phone . '/register',$token,['messaging_product'=>'whatsapp','pin'=>$pin])['success'] ?? false) !== true) {
            throw new IntegracaoErro('Registro não confirmado pela Meta.');
        }
    }

    public function inscrever(string $waba, string $token): void
    {
        if (!self::idValido($waba) || ($this->chamar('POST',$waba . '/subscribed_apps',$token,[])['success'] ?? false) !== true) {
            throw new IntegracaoErro('Inscrição do webhook não confirmada.');
        }
    }

    public function modelos(string $waba, string $token): array
    {
        if (!self::idValido($waba)) {
            throw new IntegracaoErro('Conta inválida.');
        }
        $r = $this->chamar('GET',$waba . '/message_templates?fields=name,status,category,language,components&limit=100',$token);
        $modelos = [];
        foreach ($r['data'] ?? [] as $m) {
            // Piloto: apenas modelos estáticos de utilidade, sem variáveis, mídia ou botões.
            if (($m['status'] ?? '') !== 'APPROVED' || ($m['category'] ?? '') !== 'UTILITY'
                || ($m['language'] ?? '') !== 'pt_BR' || !is_string($m['name'] ?? null)
                || preg_match('/\A[a-z0-9_]{1,512}\z/', $m['name']) !== 1) {
                continue;
            }
            $body = null;
            $valido = true;
            foreach ($m['components'] ?? [] as $c) {
                if (!in_array($c['type'] ?? '', ['BODY','FOOTER'], true) || !is_string($c['text'] ?? null) || str_contains($c['text'],'{{')) {
                    $valido = false; break;
                }
                if ($c['type'] === 'BODY') { $body = $c['text']; }
            }
            if ($valido && $body !== null) { $modelos[$m['name']] = $body; }
        }
        return $modelos;
    }

    public function enviar(string $phone, string $token, string $tel, string $modelo, string $id): string
    {
        if (!self::idValido($phone) || preg_match('/\A[0-9]{10,11}\z/', $tel) !== 1
            || preg_match('/\A[a-z0-9_]{1,512}\z/', $modelo) !== 1 || preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
            throw new IntegracaoErro('Dados de envio inválidos.');
        }
        $r = $this->chamar('POST',$phone . '/messages',$token,[
            'messaging_product'=>'whatsapp','to'=>'55'.$tel,'type'=>'template',
            'biz_opaque_callback_data'=>'deliveryzim-loja:'.$id,
            'template'=>['name'=>$modelo,'language'=>['code'=>'pt_BR']],
        ]);
        $msg = $r['messages'][0]['id'] ?? null;
        if (!is_string($msg) || preg_match('/\A[\x21-\x7e]{1,512}\z/', $msg) !== 1) {
            throw new IntegracaoErro('Envio não confirmado pela Meta.');
        }
        return $msg;
    }
}
