<?php

declare(strict_types=1);

use Cardapim\Controllers\Plataforma\AvisosLojaController;
use Cardapim\Controllers\Plataforma\ConfiguracoesController;
use Cardapim\Controllers\Plataforma\CustosController;
use Cardapim\Controllers\Plataforma\IntegracoesController;
use Cardapim\Controllers\Plataforma\MetaOtpController;
use Cardapim\Controllers\Plataforma\FiscalController;
use Cardapim\Controllers\Plataforma\FiscalCatalogosController;
use Cardapim\Controllers\Plataforma\PainelController;
use Cardapim\Controllers\Plataforma\PlanosController;
use Cardapim\Controllers\Plataforma\PromocoesController;
use Cardapim\Controllers\Plataforma\RestaurantesController;
use Cardapim\Controllers\Plataforma\SuporteController;
use Cardapim\Controllers\Plataforma\FaturasController;
use Cardapim\Controllers\Plataforma\LogsController;
use Cardapim\Controllers\Plataforma\MinhaContaController;
use Cardapim\Controllers\Plataforma\UsuariosController;
use Cardapim\Controllers\Plataforma\TagsController;
use Cardapim\Core\Router;

// Painel da PLATAFORMA (adm_master). Registrado antes das rotas /{slug}. Acesso conferido em BasePlataforma.
return static function (Router $router): void {
    $router->get('/painel', [PainelController::class, 'inicio']);

    $router->get('/painel/integracoes', [IntegracoesController::class, 'inicio']);
    $router->get('/painel/fiscal', [FiscalController::class, 'inicio']);
    $router->get('/painel/fiscal/catalogos', [FiscalCatalogosController::class, 'inicio']);
    $router->post('/painel/fiscal/catalogos/importar', [FiscalCatalogosController::class, 'importar']);
    $router->post('/painel/fiscal', [FiscalController::class, 'salvar']);
    $router->post('/painel/fiscal/aprovar-restaurante', [FiscalController::class, 'aprovarRestaurante']);
    $router->post('/painel/fiscal/liberar-restaurante', [FiscalController::class, 'liberarRestaurante']);
    $router->post('/painel/fiscal/producao', [FiscalController::class, 'producao']);
    $router->post('/painel/fiscal/conferir-credencial', [FiscalController::class, 'conferirCredencial']);
    $router->post('/painel/fiscal/refazer-vinculo', [FiscalController::class, 'refazerVinculo']);
    $router->post('/painel/fiscal/visibilidade', [FiscalController::class, 'visibilidade']);
    $router->post('/painel/fiscal/testar', [FiscalController::class, 'testar']);
    $router->post('/painel/fiscal/ativar', [FiscalController::class, 'ativar']);
    $router->post('/painel/fiscal/desativar', [FiscalController::class, 'desativar']);
    // Routes API global da plataforma: uma unica chave, apenas adm_master.
    $router->get('/painel/integracoes/meta', [MetaOtpController::class, 'inicio']);
    $router->post('/painel/integracoes/meta', [MetaOtpController::class, 'salvar']);
    $router->post('/painel/integracoes/meta/piloto', [MetaOtpController::class, 'pilotoSalvar']);
    $router->post('/painel/integracoes/meta/webhook', [MetaOtpController::class, 'webhookSalvar']);
    $router->post('/painel/integracoes/meta/webhook/renovar', [MetaOtpController::class, 'webhookRenovar']);
    $router->post('/painel/integracoes/meta/testar', [MetaOtpController::class, 'testar']);
    $router->post('/painel/integracoes/meta/ativar', [MetaOtpController::class, 'ativar']);
    $router->post('/painel/integracoes/meta/desativar', [MetaOtpController::class, 'desativar']);
    $router->get('/painel/integracoes/google-maps', [IntegracoesController::class, 'google']);
    $router->post('/painel/integracoes/google-maps', [IntegracoesController::class, 'googleSalvar']);
    $router->post('/painel/integracoes/google-maps/testar', [IntegracoesController::class, 'googleTestar']);
    $router->post('/painel/integracoes/google-maps/ativar', [IntegracoesController::class, 'googleAtivar']);
    $router->post('/painel/integracoes/google-maps/desativar', [IntegracoesController::class, 'googleDesativar']);
    $router->post('/painel/integracoes/google-maps/remover', [IntegracoesController::class, 'googleRemover']);
    $router->get('/painel/integracoes/asaas', [IntegracoesController::class, 'asaas']);
    $router->post('/painel/integracoes/asaas', [IntegracoesController::class, 'asaasConectar']);
    $router->post('/painel/integracoes/asaas/webhook', [IntegracoesController::class, 'asaasWebhook']);
    $router->post('/painel/integracoes/asaas/testar', [IntegracoesController::class, 'asaasTestar']);
    $router->post('/painel/integracoes/asaas/desconectar', [IntegracoesController::class, 'asaasDesconectar']);
    $router->post('/painel/integracoes/asaas/reativar', [IntegracoesController::class, 'asaasReativar']);
    $router->post('/painel/integracoes/asaas/cobranca', [IntegracoesController::class, 'asaasCobranca']);
    $router->get('/painel/integracoes/whatsapp', [IntegracoesController::class, 'whatsapp']);
    $router->post('/painel/integracoes/whatsapp/otp', [IntegracoesController::class, 'whatsappOtpSalvar']);
    $router->post('/painel/integracoes/whatsapp/otp/modelos', [IntegracoesController::class, 'whatsappOtpModelo']);
    $router->post('/painel/integracoes/whatsapp/conectar', [IntegracoesController::class, 'whatsappConectar']);
    $router->get('/painel/integracoes/whatsapp/estado', [IntegracoesController::class, 'whatsappEstado']);
    $router->post('/painel/integracoes/whatsapp/codigo', [IntegracoesController::class, 'whatsappCodigo']);
    $router->post('/painel/integracoes/whatsapp/teste', [IntegracoesController::class, 'whatsappTeste']);
    $router->post('/painel/integracoes/whatsapp/desconectar', [IntegracoesController::class, 'whatsappDesconectar']);
    $router->get('/painel/integracoes/bot', [IntegracoesController::class, 'bot']);
    $router->post('/painel/integracoes/bot', [IntegracoesController::class, 'botSalvar']);
    $router->post('/painel/integracoes/bot/testar', [IntegracoesController::class, 'botTestar']);
    $router->post('/painel/integracoes/bot/liberar', [IntegracoesController::class, 'botLiberar']);
    $router->get('/painel/integracoes/sms', [IntegracoesController::class, 'sms']);
    $router->post('/painel/integracoes/sms', [IntegracoesController::class, 'smsSalvar']);
    $router->post('/painel/integracoes/sms/teste', [IntegracoesController::class, 'smsTeste']);
    $router->post('/painel/integracoes/sms/remover', [IntegracoesController::class, 'smsRemover']);
    // Client ID / Client Secret do app da plataforma em cada marketplace (iFood, 99Food).
    $router->get('/painel/integracoes/aplicativos/{provedor}', [IntegracoesController::class, 'aplicativo']);
    $router->post('/painel/integracoes/aplicativos/{provedor}', [IntegracoesController::class, 'aplicativoSalvar']);
    $router->post('/painel/integracoes/aplicativos/ifood/widget', [IntegracoesController::class, 'ifoodWidgetSalvar']);
    $router->post('/painel/integracoes/aplicativos/{provedor}/remover', [IntegracoesController::class, 'aplicativoRemover']);

    // Planos: publicos (site) e privados (link de convite), vitalicio gratis.
    $router->get('/painel/planos', [PlanosController::class, 'lista']);
    $router->get('/painel/planos/novo', [PlanosController::class, 'novo']);
    $router->post('/painel/planos', [PlanosController::class, 'criar']);
    $router->get('/painel/planos/{id}', [PlanosController::class, 'editar']);
    $router->post('/painel/planos/{id}', [PlanosController::class, 'atualizar']);
    $router->post('/painel/planos/{id}/convite', [PlanosController::class, 'convite']);
    $router->post('/painel/planos/{id}/ativo', [PlanosController::class, 'alternar']);
    $router->post('/painel/planos/{id}/excluir', [PlanosController::class, 'excluir']);

    // Promocoes: cupons de dias gratis e desconto nas primeiras cobrancas, usados no cadastro (/cadastro?promo=CODIGO).
    $router->get('/painel/promocoes', [PromocoesController::class, 'lista']);
    $router->get('/painel/promocoes/nova', [PromocoesController::class, 'novo']);
    $router->post('/painel/promocoes', [PromocoesController::class, 'criar']);
    $router->get('/painel/promocoes/{id}', [PromocoesController::class, 'editar']);
    $router->post('/painel/promocoes/{id}', [PromocoesController::class, 'atualizar']);
    $router->post('/painel/promocoes/{id}/ativo', [PromocoesController::class, 'alternar']);
    $router->post('/painel/promocoes/{id}/excluir', [PromocoesController::class, 'excluir']);

    // Restaurantes: lista, cadastrar (com gerente e plano), ver/editar, situacao, plano e excluir (engano ou teste).
    $router->get('/painel/restaurantes', [RestaurantesController::class, 'lista']);
    $router->get('/painel/restaurantes/novo', [RestaurantesController::class, 'novo']);
    $router->post('/painel/restaurantes', [RestaurantesController::class, 'criar']);
    $router->get('/painel/restaurantes/{id}', [RestaurantesController::class, 'ver']);
    $router->post('/painel/restaurantes/{id}', [RestaurantesController::class, 'salvar']);
    $router->post('/painel/restaurantes/{id}/status', [RestaurantesController::class, 'status']);
    $router->post('/painel/restaurantes/{id}/whatsapp', [RestaurantesController::class, 'whatsapp']);
    $router->post('/painel/restaurantes/{id}/plano', [RestaurantesController::class, 'plano']);
    $router->post('/painel/restaurantes/{id}/excluir', [RestaurantesController::class, 'excluir']);

    // Usuarios: administradores e equipe de todos os restaurantes.
    $router->get('/painel/usuarios', [UsuariosController::class, 'lista']);
    $router->get('/painel/usuarios/novo', [UsuariosController::class, 'novo']);
    $router->post('/painel/usuarios', [UsuariosController::class, 'criar']);
    $router->get('/painel/usuarios/{id}', [UsuariosController::class, 'editar']);
    $router->post('/painel/usuarios/{id}', [UsuariosController::class, 'atualizar']);
    $router->post('/painel/usuarios/{id}/senha', [UsuariosController::class, 'senha']);
    $router->post('/painel/usuarios/{id}/acesso', [UsuariosController::class, 'acesso']);
    $router->post('/painel/usuarios/{id}/dois-fatores', [UsuariosController::class, 'doisFatores']);
    $router->post('/painel/usuarios/{id}/excluir', [UsuariosController::class, 'excluir']);

    // Avisos para as lojas: pop-up para os gerentes (periodo, vezes por dia e botao de acao).
    $router->get('/painel/avisos', [AvisosLojaController::class, 'lista']);
    $router->get('/painel/avisos/novo', [AvisosLojaController::class, 'novo']);
    $router->post('/painel/avisos', [AvisosLojaController::class, 'criar']);
    $router->get('/painel/avisos/{id}', [AvisosLojaController::class, 'editar']);
    $router->post('/painel/avisos/{id}', [AvisosLojaController::class, 'atualizar']);
    $router->post('/painel/avisos/{id}/ativo', [AvisosLojaController::class, 'alternar']);
    $router->post('/painel/avisos/{id}/excluir', [AvisosLojaController::class, 'excluir']);

    $router->get('/painel/tags', [TagsController::class, 'inicio']);
    $router->post('/painel/tags', [TagsController::class, 'salvar']);

    // Configuracoes: nome da marca, textos e logos.
    $router->get('/painel/configuracoes', [ConfiguracoesController::class, 'inicio']);
    $router->post('/painel/configuracoes/textos', [ConfiguracoesController::class, 'textos']);
    $router->post('/painel/configuracoes/logo', [ConfiguracoesController::class, 'logo']);
    $router->post('/painel/configuracoes/logo/padrao', [ConfiguracoesController::class, 'logoPadrao']);
    $router->post('/painel/configuracoes/seo', [ConfiguracoesController::class, 'seo']);
    $router->post('/painel/configuracoes/compartilhamento', [ConfiguracoesController::class, 'compartilhamento']);
    $router->post('/painel/configuracoes/compartilhamento/padrao', [ConfiguracoesController::class, 'compartilhamentoPadrao']);

    // Suporte: chamados dos restaurantes.
    $router->get('/painel/suporte', [SuporteController::class, 'lista']);
    $router->get('/painel/suporte/{id}', [SuporteController::class, 'ver']);
    $router->post('/painel/suporte/{id}/responder', [SuporteController::class, 'responderChamado']);
    $router->post('/painel/suporte/{id}/status', [SuporteController::class, 'status']);

    // Faturas das assinaturas (Asaas da plataforma).
    // Custos das APIs
    $router->get('/painel/custos', [CustosController::class, 'inicio']);
    $router->get('/painel/custos/exportar', [CustosController::class, 'exportar']);
    $router->get('/painel/custos/envios/exportar', [CustosController::class, 'exportarEnvios']);
    $router->post('/painel/custos/meta/atualizar', [CustosController::class, 'atualizarMeta']);
    $router->get('/painel/custos/api/{api}', [CustosController::class, 'api']);
    $router->post('/painel/custos/precos', [CustosController::class, 'precos']);
    $router->post('/painel/custos/limites', [CustosController::class, 'limites']);
    $router->post('/painel/custos/lojas/{id}', [CustosController::class, 'loja']);
    // Programa de influenciadores
    $i = \Cardapim\Controllers\Plataforma\InfluenciadoresController::class;
    $router->get('/painel/influenciadores', [$i, 'inicio']);
    $router->post('/painel/influenciadores/regras', [$i, 'regras']);
    $router->get('/painel/influenciadores/exportar/{tipo}', [$i, 'exportar']);
    $router->get('/painel/influenciadores/pessoas/{id}', [$i, 'influenciador']);
    $router->post('/painel/influenciadores/pessoas/{id}/{acao}', [$i, 'acaoInfluenciador']);
    $router->get('/painel/influenciadores/restaurantes/{id}', [$i, 'restaurante']);
    $router->post('/painel/influenciadores/restaurantes/{id}/liberacao', [$i, 'liberar']);
    $router->get('/painel/influenciadores/parcerias/{id}', [$i, 'parceria']);
    $router->post('/painel/influenciadores/parcerias/{id}', [$i, 'salvarParceria']);
    $router->post('/painel/influenciadores/parcerias/{id}/{acao}', [$i, 'acaoParceria']);
    $router->post('/painel/influenciadores/contestacoes/{id}', [$i, 'decidirContestacao']);
    $router->post('/painel/influenciadores/faturas/{id}/{acao}', [$i, 'acaoFatura']);
    $router->post('/painel/influenciadores/saques/{id}/{acao}', [$i, 'acaoSaque']);
    $router->get('/painel/faturas', [FaturasController::class, 'lista']);
    $router->post('/painel/faturas/atualizar', [FaturasController::class, 'atualizar']);

    // Logs de auditoria.
$router->get('/painel/logs', [LogsController::class, 'lista']);
$router->get('/painel/logs/planilha', [LogsController::class, 'planilha']);
// Minha conta do administrador (mesmo fluxo da Minha conta do gerente).
$router->get('/painel/minha-conta', [MinhaContaController::class, 'mostrar']);
$router->post('/painel/minha-conta/dados', [MinhaContaController::class, 'dados']);
$router->post('/painel/minha-conta/senha', [MinhaContaController::class, 'senha']);
$router->get('/painel/minha-conta/dois-fatores/app', [MinhaContaController::class, 'appIniciar']);
$router->post('/painel/minha-conta/dois-fatores/app', [MinhaContaController::class, 'appConfirmar']);
$router->post('/painel/minha-conta/dois-fatores/email', [MinhaContaController::class, 'emailEnviar']);
$router->get('/painel/minha-conta/dois-fatores/email', [MinhaContaController::class, 'emailForm']);
$router->post('/painel/minha-conta/dois-fatores/email/confirmar', [MinhaContaController::class, 'emailConfirmar']);
$router->post('/painel/minha-conta/dois-fatores/desativar', [MinhaContaController::class, 'desativar']);
$router->get('/painel/minha-conta/codigos', [MinhaContaController::class, 'codigos']);
$router->post('/painel/minha-conta/codigos', [MinhaContaController::class, 'novosCodigos']);
$router->post('/painel/minha-conta/aparelhos/sair-todos', [MinhaContaController::class, 'sairOutros']);
$router->post('/painel/minha-conta/aparelhos/{id}/sair', [MinhaContaController::class, 'sairAparelho']);
// E-mail de teste (Configuracoes).
    $router->post('/painel/configuracoes/email-teste', [ConfiguracoesController::class, 'emailTeste']);

    // Demais secoes (em construcao): dashboard, restaurantes, planos, faturas, usuarios, logs...
    $router->get('/painel/{secao}', [PainelController::class, 'secao']);
};
