<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Caixa;

use Cardapim\Core\Response;
use Cardapim\Core\View;
use Cardapim\Repositories\Caixa\CaixaRepository;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Caixa\DeliveryService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Ifood\DadosPedidoIfood;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Pedidos\TrocarFormaPagamento;

/** Pedidos do cardapio online no caixa: fila, ver o pedido, aceitar, pronto, despachar, entregue, voltar etapa e cancelar. */
final class DeliveryController extends BaseCaixa
{
    public function lista(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $s = $this->servico();
        return $this->tela('caixa/delivery', 'delivery', 'Delivery', ['fila' => $s->fila(), 'recentes' => $s->recentes()]);
    }

    /** Pedaco do menu lateral (fila) para atualizar sem recarregar a pagina. */
    public function fila(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        // A fila e consultada a cada 60 s: aproveita para tentar de novo os avisos de WhatsApp que nao foram.
        \Cardapim\Services\Pedidos\AvisosWhatsApp::agendarEnvio((int) $this->restaurante['id']);
        $html = View::render('caixa/_fila', ['filaDelivery' => $this->servico()->fila(), 'slug' => $this->restaurante['slug']], 'layouts/fragmento');
        return Guard::semCache(Response::html($html));
    }

    public function ver(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $s = $this->servico();
        $d = self::id($id) !== null ? $s->detalhes((int) $id) : null;
        if ($d === null) {
            return $this->voltar($this->url('delivery'), 'erro', 'Pedido não encontrado.');
        }
        return $this->tela('caixa/delivery-ver', 'delivery', 'Pedido #' . \Cardapim\Services\Pedidos\NumeroDoDia::de($d['pedido']), [
            'd' => $d,
            'entregadores' => $s->entregadores(),
            'voltarEtapa' => $s->opcaoVoltar($d['pedido']),
            // Logo depois do "Aceitar" de um Pix pela chave: a tela abre sozinha a confirmacao do Pix.
            'abrirConfirmarPix' => ($_GET['confirmar-pix'] ?? '') === '1' && DeliveryService::pixParaConferir($d['pedido']),
            'notaFiscal' => \Cardapim\Services\Fiscal\FiscalEmissao::situacao($this->db, $this->restaurante['id'], (int) $d['pedido']['id']),
            'caixaAberto' => (new CaixaRepository($this->db))->aberto($this->restaurante['id']) !== null,
            'gestor' => in_array($this->usuario->cargo, ['gerente', 'adm_master'], true),
            'impressoras' => $this->impressoras('caixa_delivery'),
            // "Trocar forma de pagamento": so com o pagamento pendente e fora do iFood. No caixa o Pix so registra.
            'troca' => TrocarFormaPagamento::motivoBloqueio($d['pedido']) === null
                ? (new TrocarFormaPagamento($this->db, $this->restaurante['id'], $this->usuario))->opcoes($d['pedido']) : null,
            'pageScripts' => ['js/trocar-forma.js', 'js/confirmar-pix.js', 'js/ifood-motivos.js'],
            'pageStyles' => ['css/trocar-forma.css'],
            'ifood' => $d['pedido']['origem'] === 'ifood' ? [
                'dados' => DadosPedidoIfood::ler($d['pedido']['ifood_dados'] ?? null),
                'conectado' => (new IfoodConta($this->db, $this->restaurante['id']))->conectada(),
            ] : null,
        ]);
    }

    /** GET: motivos de cancelamento que o iFood aceita para este pedido (aberto em "Cancelar pedido"). JSON. */
    public function motivosIfood(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $pedido = self::id($id);
        $res = $pedido !== null ? $this->servico()->motivosCancelamentoIfood($pedido)
            : ['ok' => false, 'origem' => 'padrao', 'motivos' => [], 'aviso' => 'Pedido não encontrado.'];
        return Guard::semCache(Response::json($res, $res['ok'] ? 200 : 404));
    }

    public function acao(string $slug, string $id, string $acao): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $pedido = self::id($id);
        $s = $this->servico();
        $res = match (true) {
            $pedido === null => Resultado::falha('Pedido não encontrado.'),
            in_array($acao, ['aceitar', 'pronto', 'liberar-agendamento'], true) => $s->avancar($pedido, $acao),
            $acao === 'confirmar-pix' => $s->confirmarPix($pedido),
            // "Trocar forma de pagamento" (popup): escolha = "forma|taxa vista". No caixa o Pix so registra.
            $acao === 'forma' => (new TrocarFormaPagamento($this->db, $this->restaurante['id'], $this->usuario))->trocar($pedido,
                explode('|', $this->post('escolha') . '|')[0], explode('|', $this->post('escolha') . '|')[1], $this->post('troco_para')),
            $acao === 'despachar' => $s->despachar($pedido, self::id($this->post('entregador')) ?? 0),
            $acao === 'concluir' => $s->concluir($pedido),
            // "Voltar etapa": volta para a etapa anterior (concluido so o gerente; regras no servico).
            $acao === 'voltar' => $s->voltar($pedido, $this->post('motivo')),
            $acao === 'cancelar' => $s->cancelar($pedido, $this->post('motivo'), $this->post('motivo_ifood')),
            default => Resultado::falha('Ação desconhecida.'),
        };
        $destino = $this->url('delivery/' . (int) $pedido);
        if ($acao === 'aceitar' && $res->ok && $pedido !== null) {
            $atual = $s->detalhes($pedido);
            if ($atual !== null && DeliveryService::pixParaConferir($atual['pedido'])) {
                $destino .= '?confirmar-pix=1';
            }
        }
        return $this->responder($res, $destino);
    }

    private function servico(): DeliveryService
    {
        return new DeliveryService($this->db, $this->restaurante['id'], $this->usuario);
    }
}
