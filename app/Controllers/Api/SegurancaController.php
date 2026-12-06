<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Api;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;

/**
 * POST /api/v1/seguranca/csp: o navegador avisa o que a politica de conteudo (CSP) bloquearia.
 * Grava uma linha curta no log do PHP (sem query string nem dados pessoais) para ajustar a politica
 * antes de ligar o bloqueio. Sem sessao e sem CSRF (quem envia e o proprio navegador); limitado por IP.
 */
final class SegurancaController
{
    private const TAMANHO_MAXIMO = 16384;

    public function csp(): Response
    {
        $vazio = new Response('', 204, ['Cache-Control' => 'no-store']);
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!RateLimiter::padrao(30, 600)->permitir('csp-relatorio|' . $ip)) {
            return $vazio;
        }
        $corpo = file_get_contents('php://input', false, null, 0, self::TAMANHO_MAXIMO + 1);
        if (!is_string($corpo) || $corpo === '' || strlen($corpo) > self::TAMANHO_MAXIMO) {
            return $vazio;
        }
        $dados = json_decode($corpo, true, 8);
        $relatorio = is_array($dados) && is_array($dados['csp-report'] ?? null) ? $dados['csp-report'] : null;
        if ($relatorio === null) {
            return $vazio;
        }
        error_log(sprintf(
            '[Cardapim][CSP] diretiva=%s bloqueado=%s pagina=%s',
            self::limpo($relatorio['violated-directive'] ?? $relatorio['effective-directive'] ?? ''),
            self::endereco($relatorio['blocked-uri'] ?? ''),
            self::endereco($relatorio['document-uri'] ?? ''),
        ));
        return $vazio;
    }

    /** So esquema + dominio + caminho (sem ?busca, que pode ter token ou telefone). */
    private static function endereco(mixed $valor): string
    {
        $texto = is_string($valor) ? $valor : '';
        if (!str_contains($texto, '://')) {
            return self::limpo($texto); // "inline", "eval", "data"...
        }
        $partes = parse_url($texto);
        if (!is_array($partes)) {
            return '?';
        }
        return self::limpo(($partes['scheme'] ?? '') . '://' . ($partes['host'] ?? '') . ($partes['path'] ?? ''));
    }

    private static function limpo(mixed $valor): string
    {
        $texto = is_string($valor) ? $valor : '';
        return mb_substr((string) preg_replace('/[^\w\-.:\/ \'@]/u', '', $texto), 0, 160);
    }
}
