<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/**
 * Documentos que a IA le para achar o login (RFC 9728 e RFC 8414).
 * O emissor e <site>/mcp, e nao a raiz, porque o Nginx do CloudPanel atende /.well-known sozinho e nunca chama o PHP:
 * com caminho no emissor, a IA tambem procura em /mcp/.well-known/openid-configuration, que chega aqui.
 * bin/mcp-descoberta.php grava as copias estaticas em public/.well-known a cada publicacao, para quem so olha la.
 */
final class Descoberta
{
    public const CAMINHO_RECURSO = '/mcp/.well-known/oauth-protected-resource';

    public static function emissor(): string
    {
        return Conexoes::endereco('/mcp');
    }

    /** @return array<string,mixed> */
    public static function recurso(): array
    {
        return [
            'resource' => Conexoes::endereco(),
            'authorization_servers' => [self::emissor()],
            'scopes_supported' => ['loja.ler', 'loja.editar'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => marca(),
        ];
    }

    /** @return array<string,mixed> */
    public static function servidor(): array
    {
        return [
            'issuer' => self::emissor(),
            'authorization_endpoint' => Conexoes::endereco('/mcp/autorizar'),
            'token_endpoint' => Conexoes::endereco('/mcp/token'),
            'registration_endpoint' => Conexoes::endereco('/mcp/registrar'),
            'revocation_endpoint' => Conexoes::endereco('/mcp/encerrar'),
            'scopes_supported' => ['loja.ler', 'loja.editar'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
            // Exigidos pelo formato openid-configuration. Nao emitimos id_token: a lista de chaves e vazia.
            'jwks_uri' => Conexoes::endereco('/mcp/chaves'),
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
    }
}
