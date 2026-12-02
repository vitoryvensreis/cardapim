<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Services\Agendamentos\Calendario;

final class AgendamentosController extends BaseGerencia
{
    public function mostrar(string $slug): Response
    {
        if ($r = $this->entrar($slug)) return $r;
        $dados = (new Calendario($this->db))->dados((int) $this->restaurante['id'], $_GET['vista'] ?? 'mes', $_GET['data'] ?? '', $_GET['filtro'] ?? 'todos');
        return $this->tela('agendamentos/calendario', 'agendamentos', 'Agendamentos', $dados + ['urlAgenda' => $this->url('agendamentos'), 'urlPedido' => '/' . rawurlencode($slug) . '/caixa/delivery/']);
    }
}
