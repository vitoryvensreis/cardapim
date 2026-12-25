<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\Database;
use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Core\Router;
use Cardapim\Modules\Mcp\Conexoes;
use Cardapim\Modules\Mcp\Descoberta;
use Cardapim\Modules\Mcp\Servidor;

/** POST /mcp: cada chamada e independente (sem sessao e sem cookie) e traz o token no cabecalho Authorization. */
final class McpController
{
    private const MAX_CORPO = 400000;
    private const POR_MINUTO = 120;

    public function chamar(): Response
    {
        $db = Database::connect();
        if (!Conexoes::disponivel($db)) {
            return Router::naoEncontrada();
        }
        $conexoes = new Conexoes($db);
        $cabecalho = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $token = preg_match('/\ABearer\s+(\S+)\z/i', $cabecalho, $m) === 1 ? $m[1] : '';
        $contexto = $token !== '' ? $conexoes->entrar($token) : null;
        if ($contexto === null) {
            return Response::json(['error' => 'invalid_token', 'error_description' => 'Conecte o ' . marca() . ' de novo na sua IA.'], 401, [
                'WWW-Authenticate' => 'Bearer ' . ($token !== '' ? 'error="invalid_token", ' : '')
                    . 'resource_metadata="' . Conexoes::endereco(Descoberta::CAMINHO_RECURSO) . '", scope="loja.ler loja.editar"',
            ]);
        }
        if (!RateLimiter::padrao(self::POR_MINUTO, 60)->permitir('mcp|' . $contexto->loja)) {
            return Response::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Muitas chamadas seguidas. Aguarde um minuto.']], 429, ['Retry-After' => '60']);
        }
        $corpo = (string) file_get_contents('php://input', false, null, 0, self::MAX_CORPO + 1);
        if (strlen($corpo) > self::MAX_CORPO) {
            return Response::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Pedido grande demais. Divida em partes.']], 413);
        }
        [$saida, $status] = (new Servidor($contexto, $conexoes))->responder($corpo, (string) ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? ''));
        return $saida === null ? new Response('', 202, ['Cache-Control' => 'no-store']) : Response::json($saida, $status);
    }

    /** O servidor nao abre canal de eventos (GET do protocolo antigo): o aplicativo segue so com POST. */
    public function soPost(): Response
    {
        return Response::json(['error' => 'method_not_allowed', 'error_description' => 'Use POST. Para conectar, adicione este endereco na sua IA.'], 405, ['Allow' => 'POST']);
    }
}
