<?php

declare(strict_types=1);

use Cardapim\Controllers\McpController;
use Cardapim\Controllers\McpLoginController;
use Cardapim\Core\Router;

// MCP das lojas. "mcp" e slug reservado. Nenhuma destas rotas usa a sessao do painel, exceto a tela de autorizacao.
return static function (Router $router): void {
    $router->post('/mcp', [McpController::class, 'chamar']);
    $router->get('/mcp', [McpController::class, 'soPost']);
    // Descoberta do login: em producao o Nginx nao entrega /.well-known ao PHP (ver Descoberta); os de /mcp/ sempre chegam.
    foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-protected-resource', '/mcp/.well-known/oauth-protected-resource'] as $caminho) {
        $router->get($caminho, [McpLoginController::class, 'recurso']);
    }
    foreach (['/.well-known/oauth-authorization-server/mcp', '/.well-known/openid-configuration/mcp', '/mcp/.well-known/openid-configuration', '/mcp/.well-known/oauth-authorization-server'] as $caminho) {
        $router->get($caminho, [McpLoginController::class, 'servidor']);
    }
    $router->get('/mcp/chaves', [McpLoginController::class, 'chaves']);
    $router->post('/mcp/registrar', [McpLoginController::class, 'registrar']);
    $router->get('/mcp/autorizar', [McpLoginController::class, 'iniciar']);
    $router->get('/mcp/autorizar/confirmar', [McpLoginController::class, 'confirmar']);
    $router->post('/mcp/autorizar/confirmar', [McpLoginController::class, 'decidir']);
    $router->post('/mcp/token', [McpLoginController::class, 'token']);
    $router->post('/mcp/encerrar', [McpLoginController::class, 'encerrar']);
};
