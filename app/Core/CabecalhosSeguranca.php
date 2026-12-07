<?php

declare(strict_types=1);

namespace Cardapim\Core;

/**
 * Cabecalhos de seguranca enviados em toda resposta.
 *
 * - X-Frame-Options SAMEORIGIN: nenhuma tela do Cardapim abre dentro de site de terceiros (clickjacking no caixa/gerencia).
 * - HSTS: so quando a requisicao ja chegou por HTTPS (nunca prende um ambiente sem certificado).
 * - CSP em modo "Report-Only": o navegador NAO bloqueia nada, so avisa o que bloquearia em /api/v1/seguranca/csp.
 *   Depois de alguns dias sem avisos legitimos (Google Tag Manager, pixel do Facebook, fontes, mapas),
 *   trocar CSP_MODO para 'bloquear' no .env (Content-Security-Policy de verdade).
 *
 * Respostas que ja trazem a propria CSP (imagens enviadas, cartao SEO) mantem a delas.
 */
final class CabecalhosSeguranca
{
    public const ROTA_RELATORIO = '/api/v1/seguranca/csp';

    /**
     * @param array<string,string> $proprios cabecalhos que a resposta ja definiu
     * @return array<string,string>
     */
    public static function para(array $proprios, bool $https, string $modoCsp = 'observar'): array
    {
        $tem = static function (string $nome) use ($proprios): bool {
            foreach (array_keys($proprios) as $chave) {
                if (strcasecmp((string) $chave, $nome) === 0) {
                    return true;
                }
            }
            return false;
        };

        $saida = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => 'camera=(), microphone=(), payment=()',
        ];
        if ($https) {
            $saida['Strict-Transport-Security'] = 'max-age=15552000';
        }
        $ehHtml = false;
        foreach ($proprios as $chave => $valor) {
            if (strcasecmp((string) $chave, 'Content-Type') === 0 && str_starts_with(strtolower((string) $valor), 'text/html')) {
                $ehHtml = true;
            }
        }
        if ($ehHtml && !$tem('Content-Security-Policy') && !$tem('Content-Security-Policy-Report-Only') && $modoCsp !== 'desligado') {
            $nome = $modoCsp === 'bloquear' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $saida[$nome] = self::politica();
        }
        // O que a propria resposta definiu tem prioridade (ex.: Referrer-Policy no-referrer).
        foreach (array_keys($saida) as $nome) {
            if ($tem($nome)) {
                unset($saida[$nome]);
            }
        }
        return $saida;
    }

    /**
     * Politica unica para todo o HTML. Sem 'unsafe-inline': o projeto nao usa script/estilo inline.
     * *.ifood.com.br: chat do iFood (Widget) no caixa e na gerencia (Services/Ifood/ChatIfood). Antes de trocar
     * CSP_MODO para 'bloquear', conferir em /api/v1/seguranca/csp se o widget pede outro endereco ou estilo inline.
     */
    public static function politica(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' https://www.googletagmanager.com https://connect.facebook.net https://widgets.ifood.com.br",
            "style-src 'self' https://fonts.googleapis.com https://*.ifood.com.br",
            "font-src 'self' https://fonts.gstatic.com data:",
            "img-src 'self' data: blob: https:",
            "connect-src 'self' wss: https:",
            "frame-src 'self' https://www.googletagmanager.com https://www.facebook.com https://*.ifood.com.br",
            "worker-src 'self' blob:",
            "manifest-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            'report-uri ' . self::ROTA_RELATORIO,
        ]);
    }

    public static function requisicaoHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}
