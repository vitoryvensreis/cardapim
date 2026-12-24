<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Caixa;

use Cardapim\Core\Response;
use Cardapim\Services\Ifood\BotaoLojaIfood;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\NegociacaoIfood;

/** Modo caixa: botao "Abrir loja no iFood" do topo (JSON) e resposta ao pedido do cliente no iFood (cancelar/reembolso). */
final class IfoodController extends BaseCaixa
{
    public function situacao(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        return BotaoLojaIfood::situacao($this->db, $this->usuario, $this->restaurante['id']);
    }

    public function abrir(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        return BotaoLojaIfood::abrir($this->db, $this->usuario, $this->restaurante['id']);
    }

    /** Aceita ou recusa, no iFood, o pedido do cliente (cancelamento ou reembolso) mostrado no Delivery. */
    public function negociacao(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $volta = $this->url('delivery/' . (int) $id);
        $idPedido = ctype_digit($id) ? (int) $id : 0;
        $resposta = $this->post('resposta');
        if ($idPedido < 1 || !in_array($resposta, ['aceitar', 'recusar'], true)) {
            return $this->voltar($volta, 'erro', 'Escolha aceitar ou recusar.');
        }
        $conta = new IfoodConta($this->db, (int) $this->restaurante['id']);
        if (!$conta->conectada()) {
            return $this->voltar($volta, 'erro', 'A integração com o iFood está desligada. Responda pelo Gestor de Pedidos do iFood.');
        }
        $r = NegociacaoIfood::responder($this->db, $conta, $idPedido, $resposta === 'aceitar', $this->post('motivo'));
        return $this->voltar($volta, $r['ok'] ? 'sucesso' : 'erro', $r['mensagem']);
    }
}
