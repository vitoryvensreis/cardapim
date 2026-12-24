<?php

declare(strict_types=1);

/**
 * Rotas do endereco proprio dos parceiros (ex.: parceiros.deliveryzim.com.br). Nenhum painel de restaurante, API ou
 * webhook existe aqui: so o site dos influenciadores, as logos e os atalhos para as paginas legais.
 */

use Cardapim\Controllers\MidiaController;
use Cardapim\Controllers\PwaController;
use Cardapim\Core\AssetUrl;
use Cardapim\Core\Response;
use Cardapim\Core\Router;
use Cardapim\Services\Influenciadores\Programa;

$router = new Router();
$router->get('/midia/logos/{arquivo}', [MidiaController::class, 'logo']);
$router->get('/midia/marca/{arquivo}', [MidiaController::class, 'marca']);
$router->get('/pwa/manifesto', [PwaController::class, 'manifesto']);
foreach (['/privacidade', '/termos-de-uso', '/cookies', '/exclusao-de-dados', '/tratamento-de-dados', '/login'] as $pagina) {
    $router->get($pagina, static fn (): Response => Programa::externo(AssetUrl::base() . $pagina));
}
(require __DIR__ . '/parceiros.php')($router, '');
return $router;
