<?php

declare(strict_types=1);

use Cardapim\Controllers\ParceirosController as P;
use Cardapim\Core\Router;

/** Site dos influenciadores. $p = '' no endereco proprio (PARCEIROS_URL) ou '/parceiros' no endereco principal. */
return static function (Router $router, string $p): void {
    $router->get($p === '' ? '/' : $p, [P::class, 'apresentacao']);
    $router->get($p . '/termos', [P::class, 'termos']);
    $router->get($p . '/cep/{cep}', [P::class, 'cep']);
    $router->get($p . '/cadastro', [P::class, 'cadastro']);
    $router->post($p . '/cadastro', [P::class, 'cadastrar']);
    $router->get($p . '/entrar', [P::class, 'entrar']);
    $router->post($p . '/entrar', [P::class, 'autenticar']);
    $router->post($p . '/sair', [P::class, 'sair']);
    $router->get($p . '/recuperar-senha', [P::class, 'recuperar']);
    $router->post($p . '/recuperar-senha', [P::class, 'enviarLink']);
    $router->get($p . '/nova-senha', [P::class, 'novaSenha']);
    $router->post($p . '/nova-senha', [P::class, 'salvarNovaSenha']);
    $router->get($p . '/nova-senha/{token}', [P::class, 'linkSenha']);
    $router->post($p . '/confirmar-email', [P::class, 'confirmarEmail']);
    $router->post($p . '/codigo', [P::class, 'codigo']);
    $router->get($p . '/inicio', [P::class, 'inicio']);
    $router->get($p . '/restaurantes', [P::class, 'restaurantes']);
    $router->post($p . '/parcerias', [P::class, 'pedirParceria']);
    $router->post($p . '/parcerias/{id}/{acao}', [P::class, 'responderParceria']);
    $router->get($p . '/financeiro', [P::class, 'financeiro']);
    $router->post($p . '/saques', [P::class, 'pedirSaque']);
    $router->get($p . '/conta', [P::class, 'conta']);
    $router->post($p . '/conta/{parte}', [P::class, 'salvarConta']);
};
