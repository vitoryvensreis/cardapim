<?php

declare(strict_types=1);

use Cardapim\Controllers\AreaController;
use Cardapim\Controllers\AuthController;
use Cardapim\Controllers\CatalogoController;
use Cardapim\Controllers\HomeController;
use Cardapim\Controllers\LegalController;
use Cardapim\Controllers\MidiaController;
use Cardapim\Controllers\PwaController;
use Cardapim\Controllers\RecuperarSenhaController;
use Cardapim\Controllers\RestauranteController;
use Cardapim\Controllers\SeoController;
use Cardapim\Controllers\StatusController;
use Cardapim\Controllers\WebhookController;

use Cardapim\Core\Router;
use Cardapim\Services\Auth\Guard;

$router = new Router();
$router->get('/', Guard::paginaPublica([HomeController::class, 'index']));
$router->get('/login', [AuthController::class, 'login']);
$router->post('/login', [AuthController::class, 'entrar']);
$router->get('/login/verificacao', [AuthController::class, 'verificacao']);
$router->post('/login/verificacao', [AuthController::class, 'verificar']);
$router->post('/login/verificacao/reenviar', [AuthController::class, 'reenviar']);
// Esqueci minha senha (link assinado no e-mail; "nova" antes de {token}).
$router->get('/recuperar-senha', Guard::paginaPublica([RecuperarSenhaController::class, 'pedir']));
$router->post('/recuperar-senha', Guard::paginaPublica([RecuperarSenhaController::class, 'enviar']));
$router->get('/recuperar-senha/nova', Guard::paginaPublica([RecuperarSenhaController::class, 'nova']));
$router->post('/recuperar-senha/nova', Guard::paginaPublica([RecuperarSenhaController::class, 'salvar']));
$router->get('/recuperar-senha/{token}', Guard::paginaPublica([RecuperarSenhaController::class, 'link']));
$router->post('/sair', [AuthController::class, 'sair']);
$router->get('/cadastro', Guard::paginaPublica([AuthController::class, 'register']));
$router->post('/cadastro', Guard::paginaPublica([AuthController::class, 'cadastrar']));
$router->get('/status', [StatusController::class, 'index']);
// Assistente de IA das lojas (MCP): servidor, login do aplicativo e metadados. Ver docs/architecture/mcp.md.
(require __DIR__ . '/mcp.php')($router);
// App instalavel (PWA) da equipe
// Sem extensao de arquivo de proposito: o Nginx manda direto ao PHP (com o tipo certo e sem cache), sem regra de estaticos.
$router->get('/pwa/manifesto', [PwaController::class, 'manifesto']);
$router->get('/pwa/sw', [PwaController::class, 'serviceWorker']);
$router->get('/pwa/offline', [PwaController::class, 'offline']);
$router->get('/catalogo', Guard::paginaPublica([CatalogoController::class, 'index']));
$router->get('/restaurantes', static fn (): \Cardapim\Core\Response => \Cardapim\Core\Response::redirect('/catalogo', 301));
$router->get('/privacidade', Guard::paginaPublica([LegalController::class, 'privacidade']));
$router->get('/politica-de-privacidade', static fn (): \Cardapim\Core\Response => \Cardapim\Core\Response::redirect('/privacidade', 301));
$router->get('/termos-de-uso', Guard::paginaPublica([LegalController::class, 'termos']));
// /cookies abre tambem para a equipe logada: o aviso de cookies dos paineis aponta para ela.
$router->get('/cookies', [LegalController::class, 'cookies']);
$router->get('/exclusao-de-dados', Guard::paginaPublica([LegalController::class, 'exclusao']));
$router->get('/tratamento-de-dados', Guard::paginaPublica([LegalController::class, 'tratamento']));

// Paginas publicas passam por Guard::paginaPublica: equipe logada volta para o proprio painel.
// Areas autenticadas (cargo validado no servidor em AreaController/Autorizacao).
(require __DIR__ . '/plataforma.php')($router);
// Site dos parceiros (influenciadores), enquanto nao tem endereco proprio.
(require __DIR__ . '/parceiros.php')($router, '/parceiros');
$router->get('/minha-conta', [AreaController::class, 'minhaConta']);
$router->get('/midia/logos/{arquivo}', [MidiaController::class, 'logo']);
$router->get('/midia/marca/{arquivo}', [MidiaController::class, 'marca']);
$router->get('/midia/cardapio/{arquivo}', [MidiaController::class, 'cardapio']);
$router->get('/midia/popups/{arquivo}', [MidiaController::class, 'popup']);
// Google e redes sociais: mapa do site, regras para buscadores e a imagem dos links compartilhados.
$router->get('/robots.txt', [SeoController::class, 'robots']);
$router->get('/sitemap.xml', [SeoController::class, 'sitemap']);
$router->get('/midia/cartao', [SeoController::class, 'cartao']);
$router->get('/midia/cartao/{slug}', [SeoController::class, 'cartaoRestaurante']);
$router->get('/webhooks/meta', [\Cardapim\Controllers\MetaWebhookController::class, 'verificar']);
$router->post('/webhooks/meta', [\Cardapim\Controllers\MetaWebhookController::class, 'receber']);
$router->post('/webhooks/asaas/{id}', [WebhookController::class, 'asaas']);
$router->post('/webhooks/waha/{token}', [\Cardapim\Controllers\WahaWebhookController::class, 'mensagem']);
(require __DIR__ . '/gerencia.php')($router);
(require __DIR__ . '/caixa.php')($router);
(require __DIR__ . '/garcom.php')($router);
$router->get('/{slug}/gerencia', [AreaController::class, 'gerencia']);
$router->get('/{slug}/gerencia/{secao}', [AreaController::class, 'gerencia']);
// Cardapio online: finalizar o pedido e acompanhar (cliente final).
$router->get('/{slug}/finalizar', Guard::paginaPublica([RestauranteController::class, 'finalizar'], true));
$router->get('/{slug}/pedido/{id}', Guard::paginaPublica([RestauranteController::class, 'pedido'], true));
// Painel do entregador (motoqueiro): entregas, confirmar entrega e localizacao em tempo real.
$router->get('/{slug}/entregas', [\Cardapim\Controllers\EntregadorController::class, 'painel']);
$router->post('/{slug}/entregas/localizacao', [\Cardapim\Controllers\EntregadorController::class, 'localizacao']);
$router->post('/{slug}/entregas/localizacao/parar', [\Cardapim\Controllers\EntregadorController::class, 'pararLocalizacao']);
$router->post('/{slug}/entregas/{id}/entregue', [\Cardapim\Controllers\EntregadorController::class, 'entregue']);
$router->post('/{slug}/entregas/{id}/forma', [\Cardapim\Controllers\EntregadorController::class, 'trocarForma']);
$router->get('/{slug}/entregas/{id}/pix', [\Cardapim\Controllers\EntregadorController::class, 'pix']);

// API JSON versionada.
(require __DIR__ . '/api.php')($router);

// Deve ser a ultima rota: endereco publico do restaurante (/slug-do-restaurante).
// Novas rotas fixas precisam ser registradas acima e o slug incluido em Shared\Slug::RESERVADOS.
$router->get('/{slug}', Guard::paginaPublica([RestauranteController::class, 'show'], true));

return $router;
