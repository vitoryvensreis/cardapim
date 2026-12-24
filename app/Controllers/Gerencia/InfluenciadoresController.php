<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Influenciadores\Comissoes;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;

/** Gerencia > Influenciadores: ligar com simulacao, aprovar parcerias, ver vendas, contestar e pagar a fatura. */
final class InfluenciadoresController extends BaseGerencia
{
    public function inicio(string $slug): Response
    {
        return $this->entrarNoPrograma($slug) ?? $this->mostrar();
    }

    /** @param array<string,mixed> $enviado */
    private function mostrar(?Resultado $r = null, array $enviado = []): Response
    {
        $id = $this->restaurante['id'];
        $programa = new Programa($this->db);
        $mes = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', (string) ($_GET['mes'] ?? '')) === 1 ? (string) $_GET['mes'] : date('Y-m');
        return $this->tela('gerencia/influenciadores/inicio', 'influenciadores', 'Influenciadores', [
            'programa' => $programa->programa($id), 'config' => $programa->config(), 'tarifas' => $programa->tarifas(), 'parcerias' => (new Parcerias($this->db))->doRestaurante($id),
            'faturas' => (new Faturas($this->db))->doRestaurante($id), 'vendas' => (new Comissoes($this->db))->extrato(['id_restaurante' => $id, 'competencia' => $mes], 500), 'mes' => $mes,
            'erros' => $r->erros ?? [], 'enviado' => $enviado, 'erroGeral' => $r !== null && !$r->ok ? $r->mensagem : null, 'pageScripts' => ['js/forms.js', 'js/influenciadores.js'],
        ], $r !== null ? 422 : 200);
    }

    public function salvar(string $slug): Response
    {
        if ($r = $this->entrarNoPrograma($slug, true)) {
            return $r;
        }
        $res = (new Programa($this->db))->salvar($this->restaurante['id'], $_POST, $this->usuario);
        return $res->ok ? $this->responder($res, $this->url('influenciadores')) : $this->mostrar($res, $_POST);
    }

    public function desligar(string $slug): Response
    {
        return $this->entrarNoPrograma($slug, true) ?? $this->responder((new Programa($this->db))->desligar($this->restaurante['id'], $this->usuario), $this->url('influenciadores'));
    }

    public function parceria(string $slug, string $id): Response
    {
        return $this->entrarNoPrograma($slug) ?? $this->mostrarParceria($id);
    }

    /** @param array<string,mixed> $enviado */
    private function mostrarParceria(string $id, ?Resultado $r = null, array $enviado = []): Response
    {
        $p = self::id($id) !== null ? (new Parcerias($this->db))->buscar((int) $id, $this->restaurante['id']) : null;
        if ($p === null) {
            return $this->naoEncontrado('Parceria', $this->url('influenciadores'));
        }
        return $this->tela('gerencia/influenciadores/parceria', 'influenciadores', (string) $p['influenciador'], ['p' => $p, 'config' => (new Programa($this->db))->config(),
            'vendas' => (new Comissoes($this->db))->extrato(['id_restaurante' => $this->restaurante['id'], 'id_parceria' => (int) $p['id']], 200), 'erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem,
            'enviado' => $enviado, 'pageScripts' => ['js/forms.js', 'js/influenciadores.js']], $r !== null ? 422 : 200);
    }

    public function salvarParceria(string $slug, string $id): Response
    {
        if ($r = $this->entrarNoPrograma($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? (new Parcerias($this->db))->salvar($this->restaurante['id'], (int) $id, $_POST, $this->usuario) : Resultado::falha('Parceria não encontrada.');
        return $res->ok || $res->erros === [] ? $this->responder($res, $this->url('influenciadores')) : $this->mostrarParceria($id, $res, $_POST);
    }

    public function acao(string $slug, string $id, string $acao): Response
    {
        if ($r = $this->entrarNoPrograma($slug, true)) {
            return $r;
        }
        return $this->responder(self::id($id) !== null ? (new Parcerias($this->db))->acao($this->restaurante['id'], (int) $id, $acao, $this->post('motivo'), $this->usuario) : Resultado::falha('Parceria não encontrada.'), $this->url('influenciadores'));
    }

    public function contestar(string $slug, string $id): Response
    {
        if ($r = $this->entrarNoPrograma($slug, true)) {
            return $r;
        }
        return $this->responder(self::id($id) !== null ? (new Comissoes($this->db))->contestar($this->restaurante['id'], (int) $id, $this->post('motivo'), $this->usuario) : Resultado::falha('Venda não encontrada.'), $this->url('influenciadores'));
    }

    /** Aba so existe com o programa liberado. Quem ja tem fatura continua entrando para pagar. */
    private function entrarNoPrograma(string $slug, bool $csrf = false): ?Response
    {
        if ($r = $this->entrar($slug, $csrf)) {
            return $r;
        }
        return (new Programa($this->db))->programa($this->restaurante['id'])['liberado'] || (new Faturas($this->db))->doRestaurante($this->restaurante['id']) !== []
            ? null : $this->voltar($this->url(), 'erro', 'O programa de influenciadores ainda não está liberado para este restaurante.');
    }
}
