<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Caixa;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Repositories\Caixa\CaixaRepository;
use Cardapim\Services\Caixa\ComandaService;
use Cardapim\Services\Caixa\MesaService;
use Cardapim\Services\Cardapio\CardapioPublico;
use Cardapim\Services\Fiscal\FiscalEmissao;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Validation\Documento;

/** Comanda da mesa ou do balcao: lancar itens, cancelar item, ajustes, transferir, receber e cancelar. */
final class ComandaController extends BaseCaixa
{
    public function balcao(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = $this->servico()->abrirBalcao($this->post('nome'));
        return $this->responder($res, $res->id !== null ? $this->url('comandas/' . $res->id) : $this->url('mesas'), $this->url('mesas'));
    }

    public function ver(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $c = self::id($id) !== null ? $this->servico()->detalhes((int) $id) : null;
        if ($c === null) {
            return $this->voltar($this->url('mesas'), 'erro', 'Comanda não encontrada.');
        }
        // Destinos para "Trocar de mesa": qualquer mesa em uso (ocupada recebe como mais uma comanda), menos a atual.
        $livres = [];
        if ($c['aberta']) {
            foreach ((new MesaService($this->db, $this->restaurante['id'], $this->usuario))->listar() as $m) {
                if ((int) $m['ativo'] === 1 && (int) $m['id'] !== (int) ($c['pedido']['id_mesa'] ?? 0)) {
                    $livres[] = $m;
                }
            }
        }
        return $this->tela('caixa/comanda', 'mesas', $c['rotulo'], [
            'c' => $c,
            'cardapio' => $c['aberta'] ? (new CardapioPublico($this->db))->categorias($this->restaurante['id'], false, ($c['pedido']['tipo'] ?? '') === 'balcao') : ['categorias' => [], 'total' => 0],
            'livres' => $livres,
            'notaFiscal' => $c['aberta'] ? null : FiscalEmissao::situacao($this->db, $this->restaurante['id'], (int) $id),
            'trocoAviso' => \Cardapim\Core\Session::flash('caixa_troco'),
            'caixaAberto' => (new CaixaRepository($this->db))->aberto($this->restaurante['id']) !== null,
            'impressoras' => $this->impressoras('caixa_conta'),
            // Vias de producao ligadas: botao "Novos itens" (cada item na impressora do produto).
            ...$this->producao($c),
        ]);
    }

    /** @param array<string,mixed> $c @return array{producaoAtiva:bool,itensNovos:int} */
    private function producao(array $c): array
    {
        $fila = new \Cardapim\Services\Impressao\FilaImpressao($this->db, $this->restaurante['id'], $this->restaurante['nome'], $this->usuario);
        $ativa = $c['aberta'] && empty($c['pedido']['agendado_para']) && $fila->producaoAtiva();
        return ['producaoAtiva' => $ativa, 'itensNovos' => $ativa ? $fila->itensNovos($c) : 0];
    }

    public function lancar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $produto = self::id($this->post('produto'));
        // Unidades ("2") ou peso/volume do produto por quilo/litro ("0,846"); o servico confere.
        $qtd = $this->post('quantidade') !== '' ? mb_substr($this->post('quantidade'), 0, 12) : '1';
        $res = self::id($id) !== null && $produto !== null
            ? $this->servico()->lancar((int) $id, $produto, $qtd, $this->post('observacao'), is_array($_POST['complementos'] ?? null) ? $_POST['complementos'] : [], $this->post('agendar') === '1' ? ['data' => $this->post('agenda_data'), 'hora' => $this->post('agenda_hora'), 'nome' => $this->post('agenda_nome'), 'whatsapp' => $this->post('agenda_whatsapp')] : [])
            : Resultado::falha('Escolha um produto.');
        return $this->responder($res, $this->url('comandas/' . (int) $id));
    }

    public function cancelarItem(string $slug, string $id, string $item): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null && self::id($item) !== null
            ? $this->servico()->cancelarItem((int) $id, (int) $item, $this->post('motivo'))
            : Resultado::falha('Item não encontrado.');
        return $this->responder($res, $this->url('comandas/' . (int) $id));
    }

    public function ajustar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null
            ? $this->servico()->ajustar((int) $id, ($_POST['servico'] ?? '') === '1', $this->post('desconto'), $this->post('motivo_desconto'), $this->post('pessoas'))
            : Resultado::falha('Comanda não encontrada.');
        $volta = $this->origem($this->url('comandas/' . (int) $id));
        return $this->responder($res, $volta);
    }

    /** Cupom do cliente: codigo e, no cupom "1 por cliente", o WhatsApp dele. */
    public function cupom(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!RateLimiter::padrao(30, 600)->permitir('cupom-equipe|' . $this->usuario->id)) {
            $res = Resultado::falha('Muitas tentativas de cupom. Aguarde alguns minutos.');
        } else {
            $res = self::id($id) !== null ? $this->servico()->aplicarCupom((int) $id, mb_substr($this->post('cupom'), 0, 40), $this->post('cupom_whatsapp')) : Resultado::falha('Comanda não encontrada.');
        }
        return $this->responder($res, $this->url('comandas/' . (int) $id . '/pagar'));
    }

    public function removerCupom(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->servico()->removerCupom((int) $id) : Resultado::falha('Comanda não encontrada.');
        return $this->responder($res, $this->url('comandas/' . (int) $id . '/pagar'));
    }

    public function renomear(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->servico()->renomear((int) $id, $this->post('nome')) : Resultado::falha('Comanda não encontrada.');
        return $this->responder($res, $this->url('comandas/' . (int) $id));
    }

    public function observacao(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $valor = $_POST['observacao'] ?? '';
        $res = self::id($id) !== null
            ? $this->servico()->observar((int) $id, is_string($valor) ? mb_substr($valor, 0, 400) : '')
            : Resultado::falha('Comanda não encontrada.');
        return $this->responder($res, $this->url('comandas/' . (int) $id));
    }

    public function transferir(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $mesa = self::id($this->post('mesa'));
        $res = self::id($id) !== null && $mesa !== null
            ? $this->servico()->transferir((int) $id, $mesa)
            : Resultado::falha('Escolha a mesa de destino.');
        return $this->responder($res, $this->url('comandas/' . (int) $id));
    }

    public function pagarForm(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $c = self::id($id) !== null ? $this->servico()->detalhes((int) $id) : null;
        if ($c === null) {
            return $this->voltar($this->url('mesas'), 'erro', 'Comanda não encontrada.');
        }
        if (!$c['aberta']) {
            return $this->voltar($this->url('comandas/' . (int) $id), 'aviso', 'Esta conta já foi fechada.');
        }
        return $this->tela('caixa/pagar', 'mesas', 'Receber · ' . $c['rotulo'], [
            'c' => $c,
            'caixaAberto' => (new CaixaRepository($this->db))->aberto($this->restaurante['id']) !== null,
            'trocoAviso' => \Cardapim\Core\Session::flash('caixa_troco'),
            // Campo "CPF na nota" só aparece quando o restaurante emite nota fiscal.
            'fiscalPronto' => FiscalEmissao::pronto($this->db, $this->restaurante['id']) !== null,
            'cpfNota' => (string) (\Cardapim\Core\Session::get('cpf_nota_' . (int) $id) ?? ''),
        ]);
    }

    public function pagamento(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (self::id($id) === null) {
            return $this->voltar($this->url('mesas'), 'erro', 'Comanda não encontrada.');
        }
        $cpf = Documento::somenteDigitos($this->post('cpf_nota'));
        if ($cpf !== '' && !(strlen($cpf) === 11 && Documento::cpfValido($cpf)) && !(strlen($cpf) === 14 && Documento::cnpjValido($cpf))) {
            return $this->responder(Resultado::falha('CPF ou CNPJ da nota inválido. Confira ou deixe em branco.', ['cpf_nota' => 'Confira o CPF ou CNPJ, ou deixe em branco.']), $this->url('comandas/' . (int) $id . '/pagar'));
        }
        $res = $this->servico()->pagar((int) $id, $this->post('forma'), $this->post('valor'), $this->post('recebido'), $this->post('taxa_vista'));
        $pedido = (new \Cardapim\Repositories\PedidoRepository($this->db))->buscar($this->restaurante['id'], (int) $id);
        if ($res->ok && ($pedido['status'] ?? '') === 'agendado') {
            return $this->responder($res, $this->url('delivery/' . (int) $id));
        }
        $c = $this->servico()->detalhes((int) $id);
        $fechada = $c !== null && !$c['aberta'];
        if ($res->ok) {
            $cpf = $cpf !== '' ? $cpf : (string) (\Cardapim\Core\Session::get('cpf_nota_' . (int) $id) ?? '');
            if ($fechada) {
                \Cardapim\Core\Session::remover('cpf_nota_' . (int) $id);
                if ($cpf !== '') {
                    FiscalEmissao::informarDocumento($this->db, $this->restaurante['id'], (int) $id, $cpf);
                }
            } elseif ($cpf !== '') {
                \Cardapim\Core\Session::set('cpf_nota_' . (int) $id, $cpf);
            }
        }
        // Teve troco? Mostra em destaque na proxima tela (valor grande para o caixa nao errar).
        $ultimo = $res->ok && $c !== null ? end($c['pagamentos']) : false;
        if (is_array($ultimo) && \Cardapim\Shared\Numero::centavos((string) $ultimo['troco']) > 0) {
            $troco = \Cardapim\Shared\Numero::centavos((string) $ultimo['troco']);
            \Cardapim\Core\Session::set('caixa_troco', ['troco' => $troco, 'recebido' => $troco + \Cardapim\Shared\Numero::centavos((string) $ultimo['valor'])]);
        }
        return $this->responder($res, $fechada ? $this->url('comandas/' . (int) $id) : $this->url('comandas/' . (int) $id . '/pagar'), $this->url('comandas/' . (int) $id . '/pagar'));
    }

    public function removerPagamento(string $slug, string $id, string $pagamento): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null && self::id($pagamento) !== null
            ? $this->servico()->removerPagamento((int) $id, (int) $pagamento)
            : Resultado::falha('Pagamento não encontrado.');
        return $this->responder($res, $this->url('comandas/' . (int) $id . '/pagar'));
    }

    public function cancelar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->servico()->cancelar((int) $id, $this->post('motivo')) : Resultado::falha('Comanda não encontrada.');
        // Ainda tem comanda aberta na mesma mesa? Vai direto para ela.
        return $this->responder($res, $res->id !== null ? $this->url('comandas/' . $res->id) : $this->url('mesas'), $this->url('comandas/' . (int) $id));
    }

    /** Aviso da tela (mesa-vazia.js): quem abriu saiu. Sem nenhum lancamento, a mesa volta a ficar livre. */
    public function liberar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (self::id($id) !== null) {
            $this->servico()->liberarSeVazia((int) $id);
        }
        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    private function servico(): ComandaService
    {
        return new ComandaService($this->db, $this->restaurante['id'], $this->usuario);
    }
}
