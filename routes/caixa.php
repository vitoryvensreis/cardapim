<?php

declare(strict_types=1);

use Cardapim\Controllers\Caixa\CaixaController;
use Cardapim\Controllers\Caixa\ComandaController;
use Cardapim\Controllers\Caixa\DeliveryController;
use Cardapim\Controllers\Caixa\EntregaBalcaoController;
use Cardapim\Controllers\Caixa\FiscalCaixaController;
use Cardapim\Controllers\Caixa\HistoricoComandasController;
use Cardapim\Controllers\Caixa\IfoodController;
use Cardapim\Controllers\Caixa\ImpressaoController;
use Cardapim\Controllers\Caixa\MesasController;
use Cardapim\Core\Router;

// Modo caixa (caixa, gerente do restaurante ou adm_master). Registrado antes das rotas genericas /{slug}/...
return static function (Router $router): void {
    $c = '/{slug}/caixa';

    // Caixa: abrir, fechar, entradas/saidas e fechamentos
    $router->get($c, [CaixaController::class, 'resumo']);
    $router->post($c . '/abrir', [CaixaController::class, 'abrir']);
    $router->get($c . '/fechar', [CaixaController::class, 'fecharForm']);
    $router->post($c . '/fechar', [CaixaController::class, 'fechar']);
    $router->get($c . '/movimentos', [CaixaController::class, 'movimentos']);
    $router->post($c . '/movimentos', [CaixaController::class, 'registrarMovimento']);
    $router->get($c . '/historico', [CaixaController::class, 'historico']);
    $router->get($c . '/historico/{id}', [CaixaController::class, 'historicoVer']);

    // Botao "Abrir loja no iFood" do topo (JSON)
    $router->get($c . '/ifood/situacao', [IfoodController::class, 'situacao']);
    $router->post($c . '/ifood/abrir', [IfoodController::class, 'abrir']);

    // Mesas: mapa e cadastro
    $router->get($c . '/mesas', [MesasController::class, 'mapa']);
    $router->get($c . '/mesas/gerenciar', [MesasController::class, 'gerenciar']);
    $router->post($c . '/mesas', [MesasController::class, 'criar']);
    $router->post($c . '/mesas/varias', [MesasController::class, 'criarVarias']);
    $router->post($c . '/mesas/nova', [MesasController::class, 'criarProxima']);
    $router->post($c . '/mesas/{id}/abrir', [MesasController::class, 'abrir']);
    $router->post($c . '/mesas/{id}/comandas', [MesasController::class, 'novaComanda']);
    $router->post($c . '/mesas/{id}/excluir', [MesasController::class, 'excluir']);
    $router->post($c . '/mesas/{id}', [MesasController::class, 'atualizar']);

    // Comandas (mesa e balcao)
    $router->post($c . '/balcao', [ComandaController::class, 'balcao']);
    $router->get($c . '/comandas', [HistoricoComandasController::class, 'lista']);
    $router->get($c . '/comandas/{id}/detalhes', [HistoricoComandasController::class, 'ver']);
    $router->get($c . '/comandas/{id}', [ComandaController::class, 'ver']);
    $router->post($c . '/comandas/{id}/itens', [ComandaController::class, 'lancar']);
    $router->post($c . '/comandas/{id}/itens/{item}/cancelar', [ComandaController::class, 'cancelarItem']);
    $router->post($c . '/comandas/{id}/ajustes', [ComandaController::class, 'ajustar']);
    $router->post($c . '/comandas/{id}/cupom', [ComandaController::class, 'cupom']);
    $router->post($c . '/comandas/{id}/cupom/remover', [ComandaController::class, 'removerCupom']);
    $router->post($c . '/comandas/{id}/nome', [ComandaController::class, 'renomear']);
    $router->post($c . '/comandas/{id}/observacao', [ComandaController::class, 'observacao']);
    $router->post($c . '/comandas/{id}/transferir', [ComandaController::class, 'transferir']);
    $router->get($c . '/comandas/{id}/pagar', [ComandaController::class, 'pagarForm']);
    $router->post($c . '/comandas/{id}/pagamentos', [ComandaController::class, 'pagamento']);
    $router->post($c . '/comandas/{id}/pagamentos/{pagamento}/remover', [ComandaController::class, 'removerPagamento']);
    $router->post($c . '/comandas/{id}/cancelar', [ComandaController::class, 'cancelar']);
    $router->post($c . '/comandas/{id}/liberar', [ComandaController::class, 'liberar']);
    // Venda no balcao que vira entrega (aba "Entrega" e "Preparar pedido")
    $router->post($c . '/comandas/{id}/entrega/telefone', [EntregaBalcaoController::class, 'telefone']);
    $router->post($c . '/comandas/{id}/entrega/bairro', [EntregaBalcaoController::class, 'bairro']);
    $router->post($c . '/comandas/{id}/entrega/calcular', [EntregaBalcaoController::class, 'calcular']);
    $router->post($c . '/comandas/{id}/entrega', [EntregaBalcaoController::class, 'preparar']);

    // Imprimir pelo Deliveryzim Agent do computador (conta, pedido do delivery e resumo do caixa) e situacao do cupom
    $router->post($c . '/imprimir/comanda/{id}', [ImpressaoController::class, 'comanda']);
    $router->post($c . '/imprimir/pedido/{id}', [ImpressaoController::class, 'pedido']);
    $router->post($c . '/imprimir/caixa/{id}', [ImpressaoController::class, 'caixa']);
    $router->get($c . '/imprimir/{id}', [ImpressaoController::class, 'situacao']);

    // Delivery (pedidos do cardapio online)
    $router->get($c . '/agendamentos', [\Cardapim\Controllers\Caixa\AgendamentosController::class, 'mostrar']);
    $router->get($c . '/delivery', [DeliveryController::class, 'lista']);
    $router->get($c . '/delivery/fila', [DeliveryController::class, 'fila']);
    $router->get($c . '/delivery/{id}', [DeliveryController::class, 'ver']);
    // Motivos de cancelamento que o iFood aceita para o pedido (consultados ao abrir "Cancelar pedido")
    $router->get($c . '/delivery/{id}/motivos-ifood', [DeliveryController::class, 'motivosIfood']);
    // Pedido do cliente no iFood (cancelar ou reembolso): antes da rota generica de acoes.
    $router->post($c . '/delivery/{id}/ifood-negociacao', [IfoodController::class, 'negociacao']);
    $router->post($c . '/delivery/{id}/{acao}', [DeliveryController::class, 'acao']);

    // Nota fiscal da venda (so tem efeito com o modulo fiscal ligado)
    $router->post($c . '/fiscal/{id}/reenviar', [FiscalCaixaController::class, 'reenviar']);
    $router->post($c . '/fiscal/{id}/imprimir', [FiscalCaixaController::class, 'imprimir']);
};
