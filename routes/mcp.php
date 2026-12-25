<?php

declare(strict_types=1);

use Cardapim\Controllers\McpController;
use Cardapim\Controllers\McpLoginController;
use Cardapim\Core\Router;

// MCP das lojas. "mcp" e slug reservado. Nenhuma destas rotas usa a sessao do painel, exceto a tela de autorizacao.
return static function (Router $router): void {
    $router->post('/mcp', [McpController::class, 'chamar']);
    $router->get('/mcp', [McpController::class, 'soPost']);
    $router->get('/.well-known/oauth-protected-resource', [McpLoginController::class, 'recurso']);
    $router->get('/.well-known/oauth-protected-resource/mcp', [McpLoginController::class, 'recurso']);
    $router->get('/.well-known/oauth-authorization-server', [McpLoginController::class, 'servidor']);
    $router->post('/mcp/registrar', [McpLoginController::class, 'registrar']);
    $router->get('/mcp/autorizar', [McpLoginController::class, 'iniciar']);
    $router->get('/mcp/autorizar/confirmar', [McpLoginController::class, 'confirmar']);
    $router->post('/mcp/autorizar/confirmar', [McpLoginController::class, 'decidir']);
    $router->post('/mcp/token', [McpLoginController::class, 'token']);
    $router->post('/mcp/encerrar', [McpLoginController::class, 'encerrar']);
};
