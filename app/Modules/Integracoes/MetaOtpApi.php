<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;

/** Cloud API exclusiva para o template de autenticacao com botao Copiar codigo. */
final class MetaOtpApi
{
    public const VERSAO = 'v25.0';

    public function __construct(
        private readonly string $phoneId,
        private readonly string $token,
        private readonly string $modelo,
        private readonly ClienteHttp $http = new ClienteHttp(5),
    ) {
    }

    public static function configuracaoValida(string $phoneId, string $token, string $modelo): bool
    {
        return preg_match('/\A[0-9]{5,32}\z/', $phoneId) === 1
            && preg_match('/\A[A-Za-z0-9._~-]{20,4096}\z/', $token) === 1
            && preg_match('/\A[a-z0-9_]{1,512}\z/', $modelo) === 1;
    }

    /** Telefone nacional, sem DDI. Nunca registra corpo, token ou codigo. */
    public function enviarCodigo(string $telefone, string $codigo, ?string $rastreio = null): string
    {
        if (!self::configuracaoValida($this->phoneId, $this->token, $this->modelo)
            || preg_match('/\A[0-9]{10,11}\z/', $telefone) !== 1
            || preg_match('/\A[0-9]{6}\z/', $codigo) !== 1
            || ($rastreio !== null && preg_match('/\A[a-f0-9]{32}\z/', $rastreio) !== 1)) {
            throw new IntegracaoErro('Configuração ou dados de autenticação inválidos.');
        }
        $parametros = [['type' => 'text', 'text' => $codigo]];
        try {
            $r = $this->http->enviar('POST',
                'https://graph.facebook.com/' . self::VERSAO . '/' . $this->phoneId . '/messages',
                ['Authorization' => 'Bearer ' . $this->token],
                [
                    'messaging_product' => 'whatsapp',
                    ...($rastreio !== null ? ['biz_opaque_callback_data' => MetaWebhook::PREFIXO . $rastreio] : []),
                    'to' => '55' . $telefone,
                    'type' => 'template',
                    'template' => [
                        'name' => $this->modelo,
                        'language' => ['code' => 'pt_BR'],
                        'components' => [
                            ['type' => 'body', 'parameters' => $parametros],
                            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => $parametros],
                        ],
                    ],
                ]
            );
        } catch (ErroHttp) {
            throw new IntegracaoErro('A Meta não confirmou o resultado do envio.', IntegracaoErro::ENVIO_INCERTO);
        }
        $id = $r->json()['messages'][0]['id'] ?? null;
        if ($r->status >= 500 || $r->status === 408 || ($r->ok() && (!is_string($id) || $id === ''))) {
            throw new IntegracaoErro('A Meta não confirmou o resultado do envio.', IntegracaoErro::ENVIO_INCERTO);
        }
        if (!$r->ok() || !is_string($id) || preg_match('/\A[\x21-\x7e]{1,512}\z/', $id) !== 1) {
            throw new IntegracaoErro('A Meta não confirmou o envio (HTTP ' . $r->status . '). Confira token, número, modelo e faturamento.');
        }
        return $id;
    }
}
