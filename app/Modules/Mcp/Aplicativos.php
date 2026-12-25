<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/**
 * Para quais enderecos o login pode devolver o codigo de acesso. Lista fechada: sem ela, um site malicioso
 * registraria um "aplicativo" com nome conhecido e receberia o acesso da loja.
 * O nome mostrado ao gerente sai daqui (do endereco), nunca do nome que o aplicativo informa.
 * IA nova: conferir o endereco de retorno na documentacao oficial dela e acrescentar aqui.
 */
final class Aplicativos
{
    private const REGRAS = [
        'Claude' => '~\Ahttps://claude\.(?:ai|com)/api/mcp/auth_callback\z~',
        'ChatGPT' => '~\Ahttps://chatgpt\.com/(?:connector_platform_oauth_redirect|connector/oauth(?:/[A-Za-z0-9_-]{1,120})?)\z~',
        'Gemini' => '~\Ahttps://(?:oauth-redirect\.googleusercontent\.com|gemini\.google\.com)/[A-Za-z0-9/_.-]{0,300}\z~',
        'Cursor' => '~\Acursor://anysphere\.cursor-mcp/oauth/callback\z~',
        // Programas instalados no proprio computador do gerente (ex.: Claude Code): o retorno nao sai da maquina.
        'Programa neste computador' => '~\Ahttp://(?:localhost|127\.0\.0\.1)(?::\d{1,5})?/[A-Za-z0-9/_-]{0,120}\z~',
    ];

    public static function nome(string $retorno): ?string
    {
        foreach (self::REGRAS as $nome => $regra) {
            if (preg_match($regra, $retorno) === 1) {
                return $nome;
            }
        }
        return null;
    }

    /** Porta livre so para retorno no proprio computador (RFC 8252); os demais precisam ser identicos. @param list<string> $registrados */
    public static function confere(string $retorno, array $registrados): bool
    {
        if (self::nome($retorno) === null) {
            return false;
        }
        $semPorta = static fn (string $u): string => (string) preg_replace('~\A(http://(?:localhost|127\.0\.0\.1)):\d{1,5}/~', '$1/', $u);
        foreach ($registrados as $r) {
            if ($r === $retorno || (str_starts_with($retorno, 'http://') && $semPorta($r) === $semPorta($retorno))) {
                return true;
            }
        }
        return false;
    }
}
