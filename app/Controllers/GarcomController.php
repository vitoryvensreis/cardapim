<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\Database;
use Cardapim\Core\Response;
use Cardapim\Core\Session;
use Cardapim\Core\View;
use Cardapim\Modules\Inventory\DisponibilidadeProdutos;
use Cardapim\Realtime\TempoReal;
use Cardapim\Repositories\Caixa\CaixaRepository;
use Cardapim\Services\Auth\AcessoRestaurante;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Caixa\CaixaService;
use Cardapim\Services\Caixa\ComandaService;
use Cardapim\Services\Caixa\MesaService;
use Cardapim\Services\Cardapio\CardapioPublico;
use Cardapim\Services\Garcom\ComandaPix;
use Cardapim\Services\Garcom\ComandaPixChave;
use Cardapim\Services\Garcom\PermissoesGarcom;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Impressao\FilaImpressao;
use Cardapim\Shared\Numero;
use PDO;

/**
 * Painel do garcom (/{slug}/garcom), feito para o celular:
 * mesas -> comanda (lancar itens; uma mesa pode ter varias comandas, uma por pessoa) -> fechar conta (10% opcional, receber ou Pix com QR Code) e consulta do cardapio.
 * Acesso: garcom e gerente do restaurante (ou adm_master), conferido a cada requisicao. Todo POST com CSRF.
 * Remover item lancado e cancelar comanda dependem do card "Perfil garçom" (PermissoesGarcom), conferido aqui no servidor.
 * As regras de comanda e pagamento sao as mesmas do modo caixa (ComandaService).
 */
final class GarcomController
{
    private const MAX_PRODUTOS_POR_ENVIO = 40;

    private UsuarioLogado $usuario;
    /** @var array{id:int,nome:string,slug:string,status:string} */
    private array $restaurante;
    private PDO $db;
    private ?PermissoesGarcom $permissoes = null;

    public function mesas(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $mesas = array_values(array_filter(
            (new MesaService($this->db, $this->restaurante['id'], $this->usuario))->listar(),
            static fn (array $m): bool => (int) $m['ativo'] === 1,
        ));
        return $this->tela('garcom/mesas', 'mesas', 'Mesas', ['mesas' => $mesas]);
    }

    public function abrirMesa(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->comandas()->abrirMesa((int) $id) : Resultado::falha('Mesa não encontrada.');
        if (!$res->ok || $res->id === null) {
            return $this->voltar($this->url(), 'erro', $res->mensagem);
        }
        return $this->voltar($this->url('comandas/' . $res->id), 'sucesso', '');
    }

    public function comanda(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $c = $this->detalhes($id);
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        if ($c['pedido']['status'] === 'cancelado') {
            return $this->voltar($this->url(), 'aviso', $c['rotulo'] . ': esta conta foi cancelada.');
        }
        if (!$c['aberta']) {
            return $this->voltar($this->url('comandas/' . (int) $c['pedido']['id'] . '/conta'), 'sucesso', '');
        }
        $impressao = $this->impressao();
        return $this->tela('garcom/comanda', 'mesas', $c['rotulo'], [
            'c' => $c,
            'cardapio' => $this->cardapio(),
            // "Imprimir": comanda inteira ou so o que entrou depois da ultima impressao (pelo Agent do computador).
            'impressaoAtiva' => $impressao->disponivel(),
            'itensNovos' => $impressao->itensNovos($c),
            'impressoras' => $impressao->opcoes('garcom'),
            'producaoAtiva' => $impressao->producaoAtiva(),
            'podeRemoverItens' => $this->permissoes()->podeRemoverItens($this->usuario),
            'podeCancelarComanda' => $this->permissoes()->podeCancelarComanda($this->usuario),
            'podeFecharConta' => $this->permissoes()->podeFecharConta($this->usuario),
            'voltar' => $this->url(),
            'subtitulo' => 'Pedido #' . \Cardapim\Services\Pedidos\NumeroDoDia::de($c['pedido']),
        ]);
    }

    /** Lanca varios produtos de uma vez: qtd[id_produto] = quantidade, obs[id_produto] = observacao, comp[id_produto][] = complementos. */
    public function lancar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idComanda = self::id($id);
        $volta = $this->url('comandas/' . (int) $idComanda);
        $qtds = is_array($_POST['qtd'] ?? null) ? $_POST['qtd'] : [];
        $obs = is_array($_POST['obs'] ?? null) ? $_POST['obs'] : [];
        $comps = is_array($_POST['comp'] ?? null) ? $_POST['comp'] : [];
        $pedidos = [];
        foreach ($qtds as $produto => $q) {
            $idProduto = self::id((string) $produto);
            // Unidades ("2") ou, no produto por quilo/litro, o peso ("0,846"). Vazio ou zero = nao lancar.
            $quantidade = is_string($q) ? trim($q) : '';
            if ($idProduto !== null && $quantidade !== '' && preg_match('/\A0*(?:[.,]0*)?\z/', $quantidade) !== 1) {
                $pedidos[$idProduto] = [mb_substr($quantidade, 0, 12), is_string($obs[$produto] ?? null) ? (string) $obs[$produto] : '',
                    // Lista de ids (checkbox) ou id => quantidade (escolhas do combo, ex.: 2 espetos de carne).
                    is_array($comps[$produto] ?? null) ? (array_is_list($comps[$produto]) ? array_values($comps[$produto]) : $comps[$produto]) : []];
            }
        }
        if ($idComanda === null || $pedidos === []) {
            return $this->voltar($volta, 'erro', 'Escolha pelo menos um produto.');
        }
        if (count($pedidos) > self::MAX_PRODUTOS_POR_ENVIO) {
            return $this->voltar($volta, 'erro', 'Lance até ' . self::MAX_PRODUTOS_POR_ENVIO . ' produtos diferentes de cada vez.');
        }
        $servico = $this->comandas();
        $lancados = 0;
        $falhas = [];
        foreach ($pedidos as $idProduto => [$quantidade, $observacao, $complementos]) {
            $res = $servico->lancar($idComanda, $idProduto, $quantidade, $observacao, $complementos);
            if ($res->ok) {
                $lancados += ctype_digit($quantidade) ? (int) $quantidade : 1;
            } else {
                $falhas[] = $res->mensagem;
            }
        }
        $impressao = $lancados > 0 ? $this->imprimirAoLancar((int) $idComanda) : null;
        $texto = $lancados === 1 ? '1 item lançado.' : $lancados . ' itens lançados.';
        if ($impressao !== null) {
            $texto .= $impressao->ok ? ' ' . $impressao->mensagem : ' Não imprimiu: ' . $impressao->mensagem . ' Os itens ficam em "Novos itens" no caixa.';
        }
        if ($falhas === []) {
            return $this->voltar($volta, $impressao === null || $impressao->ok ? 'sucesso' : 'aviso', $texto);
        }
        $msg = ($lancados > 0 ? $texto . ' ' : '') . implode(' ', array_slice($falhas, 0, 3));
        return $this->voltar($volta, $lancados > 0 ? 'aviso' : 'erro', $msg);
    }

    public function cancelarItem(string $slug, string $id, string $item): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!$this->permissoes()->podeRemoverItens($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para remover itens já lançados. Peça ao gerente ou ao caixa.');
        }
        $res = self::id($id) !== null && self::id($item) !== null
            ? $this->comandas()->cancelarItem((int) $id, (int) $item, $this->post('motivo'))
            : Resultado::falha('Item não encontrado.');
        return $this->voltar($this->url('comandas/' . (int) $id), $res->ok ? 'sucesso' : 'erro', $res->mensagem);
    }

    /**
     * Cancela a comanda inteira (mesa aberta por engano, cliente foi embora...). Devolve o estoque e libera a mesa.
     * Conta com pagamento nao pode ser cancelada aqui: so o caixa remove pagamentos.
     */
    public function cancelarComanda(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!$this->permissoes()->podeCancelarComanda($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para cancelar comandas. Peça ao gerente ou ao caixa.');
        }
        $c = $this->detalhes($id);
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        $volta = $this->url('comandas/' . (int) $c['pedido']['id']);
        if (!$c['aberta']) {
            return $this->voltar($this->url(), 'erro', 'Esta conta já foi fechada.');
        }
        if ($c['pago'] > 0) {
            return $this->voltar($volta, 'erro', 'Esta conta já tem pagamento. Peça ao caixa para cancelar.');
        }
        $motivos = ['Mesa aberta por engano', 'Cliente foi embora', 'Cliente desistiu'];
        $motivo = in_array($this->post('motivo'), $motivos, true) ? $this->post('motivo') : 'Cancelada pelo garçom';
        $res = $this->comandas()->cancelar((int) $c['pedido']['id'], $motivo . ' (' . $this->usuario->nome . ')');
        if (!$res->ok) {
            return $this->voltar($volta, 'erro', $res->mensagem);
        }
        if ($res->id !== null) {
            // A mesa ainda tem outras comandas: vai direto para a proxima.
            return $this->voltar($this->url('comandas/' . $res->id), 'sucesso', $c['rotulo'] . ' cancelada.' . ($c['itens'] !== [] ? ' O estoque foi devolvido.' : '') . ' As outras comandas da mesa continuam abertas.');
        }
        return $this->voltar($this->url(), 'sucesso', $c['rotulo'] . ' cancelada. ' . ($c['itens'] !== [] ? 'O estoque foi devolvido e a mesa está livre.' : 'A mesa está livre.'));
    }

    /** Aviso da tela (mesa-vazia.js): quem abriu saiu. Sem nenhum lancamento, a mesa volta a ficar livre. */
    public function liberarComanda(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (self::id($id) !== null) {
            $this->comandas()->liberarSeVazia((int) $id);
        }
        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /** Mais uma comanda na mesma mesa (quem chegou depois), com o nome da pessoa. */
    public function novaComanda(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->comandas()->novaComanda((int) $id, $this->post('nome')) : Resultado::falha('Mesa não encontrada.');
        $volta = $this->post('voltar_comanda') !== '' && self::id($this->post('voltar_comanda')) !== null ? $this->url('comandas/' . (int) $this->post('voltar_comanda')) : $this->url();
        return $res->ok && $res->id !== null
            ? $this->voltar($this->url('comandas/' . $res->id), 'sucesso', $res->mensagem)
            : $this->voltar($volta, 'erro', $res->mensagem);
    }

    /** Da ou troca o nome da comanda (nome da pessoa). */
    public function renomear(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $res = self::id($id) !== null ? $this->comandas()->renomear((int) $id, $this->post('nome')) : Resultado::falha('Conta não encontrada.');
        return $this->voltar($this->url('comandas/' . (int) $id), $res->ok ? 'sucesso' : 'erro', $res->mensagem);
    }

    /** Fechar a conta: total, 10% e formas de pagamento. Conta ja paga = tela de "Pago, mesa liberada". */
    /**
     * Imprimir a comanda pelo Deliveryzim Agent: modo=toda (pre-conta com o total) ou modo=novos
     * (so os itens lancados depois da ultima impressao). O cupom sai com a mesa e o nome da comanda.
     */
    public function imprimir(string $slug, string $id): Response
    {
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($r = $this->entrar($slug, true)) {
            return $json ? Response::json(['ok' => false, 'erro' => 'Sua sessão expirou. Atualize a página e tente de novo.'], 401) : $r;
        }
        $idComanda = self::id($id);
        $modo = match ($this->post('modo')) {
            'novos' => 'itens_novos',
            'toda' => 'pre_conta',
            default => '',
        };
        $c = $idComanda !== null ? $this->comandas()->detalhes($idComanda) : null;
        $res = match (true) {
            $c === null => Resultado::falha('Conta não encontrada.'),
            !$c['aberta'] => Resultado::falha('Esta conta já foi fechada.'),
            $modo === '' => Resultado::falha('Escolha o que imprimir.'),
            default => $this->impressao()->comanda((int) $idComanda, $modo, 'garcom', self::id($this->post('impressora'))),
        };
        if ($json) {
            return Response::json(
                $res->ok ? ['ok' => true, 'mensagem' => $res->mensagem, 'situacao' => $this->url('impressoes/' . (int) $res->id)] : ['ok' => false, 'erro' => $res->mensagem],
                $res->ok ? 202 : 409,
            )->comCabecalhos(['Cache-Control' => 'no-store']);
        }
        return $this->voltar($this->url('comandas/' . (int) $idComanda), $res->ok ? 'sucesso' : 'erro', $res->mensagem);
    }

    /** GET: situacao do cupom pedido pelo garcom (Imprimindo / Impresso / falha). */
    public function situacaoImpressao(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return Response::json(['erro' => 'Sessão expirada.'], 401);
        }
        $idImpressao = self::id($id);
        $s = $idImpressao !== null ? $this->impressao()->situacao($idImpressao) : null;
        return ($s === null ? Response::json(['erro' => 'Impressão não encontrada.'], 404) : Response::json($s))
            ->comCabecalhos(['Cache-Control' => 'no-store']);
    }

    public function conta(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $c = $this->detalhes($id);
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        if ($c['pedido']['status'] === 'cancelado') {
            return $this->voltar($this->url(), 'aviso', $c['rotulo'] . ': esta conta foi cancelada.');
        }
        $erros = Session::flash('garcom_erros');
        $enviado = Session::flash('garcom_enviado');
        return $this->tela('garcom/conta', 'mesas', $c['rotulo'], [
            'c' => $c,
            // Sem permissao de fechar: o garcom so ve a conta (valores e o que falta pagar).
            'podeFecharConta' => $this->permissoes()->podeFecharConta($this->usuario),
            'caixaAberto' => (new CaixaRepository($this->db))->aberto($this->restaurante['id']) !== null,
            // Um Pix por vez: com o Pix pela chave ligado, o QR e o da chave; senao, o do Asaas (se conectado).
            'pixChaveDisponivel' => $pixChave = $c['aberta'] && (new ComandaPixChave($this->db, $this->restaurante['id']))->disponivel(),
            'pixDisponivel' => $c['aberta'] && !$pixChave && $this->pix()->disponivel(),
            'troco' => Session::flash('garcom_troco'),
            'erros' => is_array($erros) ? $erros : [],
            'enviado' => is_array($enviado) ? $enviado : [],
            'voltar' => $c['aberta'] ? $this->url('comandas/' . (int) $c['pedido']['id']) : $this->url(),
            'subtitulo' => $c['aberta'] ? 'Fechar conta' : 'Pedido #' . \Cardapim\Services\Pedidos\NumeroDoDia::de($c['pedido']),
        ]);
    }

    /** Liga ou tira os 10% de servico (mantem o desconto que o caixa tiver dado). */
    public function servico(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        $c = $this->detalhes($id);
        $volta = $this->url('comandas/' . (int) $id . '/conta');
        if ($c === null || !$c['aberta']) {
            return $this->voltar($volta, 'erro', 'Esta conta já foi fechada.');
        }
        $p = $c['pedido'];
        $ligar = $this->post('servico') === '1';
        $res = $this->comandas()->ajustar((int) $p['id'], $ligar, Numero::dinheiroCampo((string) $p['desconto']), (string) ($p['motivo_desconto'] ?? ''), $p['pessoas'] !== null ? (string) $p['pessoas'] : '');
        return $this->voltar($volta, $res->ok ? 'sucesso' : 'erro', $res->ok ? ($ligar ? '10% de serviço incluído.' : '10% de serviço retirado.') : $res->mensagem);
    }

    /** Cupom do cliente na conta: so quem pode fechar a conta. $_POST['remover'] tira o cupom. */
    public function cupom(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idComanda = (int) self::id($id);
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . $idComanda), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        if ($this->post('remover') === '1') {
            $res = $this->comandas()->removerCupom($idComanda);
        } elseif (!\Cardapim\Core\RateLimiter::padrao(30, 600)->permitir('cupom-equipe|' . $this->usuario->id)) {
            $res = \Cardapim\Services\Gerencia\Resultado::falha('Muitas tentativas de cupom. Aguarde alguns minutos.');
        } else {
            $res = $this->comandas()->aplicarCupom($idComanda, mb_substr($this->post('cupom'), 0, 40), $this->post('cupom_whatsapp'));
        }
        if (!$res->ok && $res->erros !== []) {
            Session::set('garcom_erros', $res->erros);
            Session::set('garcom_enviado', ['cupom' => mb_substr($this->post('cupom'), 0, 40), 'cupom_whatsapp' => mb_substr($this->post('cupom_whatsapp'), 0, 20)]);
        }
        return $this->voltar($this->url('comandas/' . $idComanda . '/conta'), $res->ok ? 'sucesso' : 'erro', $res->mensagem);
    }

    public function pagar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        $idComanda = (int) self::id($id);
        $volta = $this->url('comandas/' . $idComanda . '/conta');
        $forma = $this->post('forma');
        $res = $this->comandas()->pagar($idComanda, $forma, $this->post('valor'), $forma === 'dinheiro' ? $this->post('recebido') : '', $this->post('taxa_vista'));
        if (!$res->ok) {
            if ($res->erros !== []) {
                Session::set('garcom_erros', $res->erros);
                Session::set('garcom_enviado', ['forma' => $forma, 'valor' => mb_substr($this->post('valor'), 0, 20), 'recebido' => mb_substr($this->post('recebido'), 0, 20)]);
            }
            return $this->voltar($volta, 'erro', $res->mensagem);
        }
        $q = $this->db->prepare('SELECT troco, valor FROM pedido_pagamentos WHERE id_pedido = ? AND id_restaurante = ? ORDER BY id DESC LIMIT 1');
        $q->execute([$idComanda, $this->restaurante['id']]);
        $ultimo = $q->fetch(PDO::FETCH_ASSOC);
        if ($ultimo !== false && Numero::centavos((string) $ultimo['troco']) > 0) {
            Session::set('garcom_troco', ['troco' => Numero::centavos((string) $ultimo['troco']), 'recebido' => Numero::centavos((string) $ultimo['troco']) + Numero::centavos((string) $ultimo['valor'])]);
        }
        return $this->voltar($volta, 'sucesso', $res->mensagem);
    }

    /** Gera o Pix (QR Code) do que falta pagar na conta Asaas do restaurante. */
    public function gerarPix(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        $c = $this->detalhes($id);
        $volta = $this->url('comandas/' . (int) $id . '/conta');
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        $res = $this->pix()->gerar($c, $this->usuario->id, $this->restaurante['nome']);
        if (!$res->ok || $res->id === null) {
            return $this->voltar($volta, 'erro', $res->mensagem);
        }
        return $this->voltar($this->url('pix/' . $res->id), 'sucesso', '');
    }

    /** Pix pela chave: QR Code e copia e cola do que falta pagar. O garcom confere no banco e toca em "Recebi o Pix". */
    public function pixChave(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $volta = $this->url('comandas/' . (int) self::id($id) . '/conta');
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . (int) self::id($id)), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        $c = $this->detalhes($id);
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        $codigo = (new ComandaPixChave($this->db, $this->restaurante['id']))->codigo($c);
        if ($codigo instanceof \Cardapim\Services\Gerencia\Resultado) {
            return $this->voltar($volta, 'erro', $codigo->mensagem);
        }
        return $this->tela('garcom/pix-chave', 'mesas', (string) $c['rotulo'], [
            'c' => $c,
            'pix' => $codigo,
            'voltar' => $volta,
            'subtitulo' => 'Pix pela chave',
            'pageScripts' => ['vendor/qrcode-generator/qrcode.js'],
        ]);
    }

    /** "Recebi o Pix": entra como Pix (taxa do Pix pela chave), so se a conta ainda e a mesma do QR mostrado. */
    public function pixChaveRecebido(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idComanda = (int) self::id($id);
        if (!$this->permissoes()->podeFecharConta($this->usuario)) {
            return $this->voltar($this->url('comandas/' . $idComanda), 'erro', 'Você não tem permissão para fechar a conta. Chame o caixa.');
        }
        $volta = $this->url('comandas/' . $idComanda . '/conta');
        $c = $this->detalhes($id);
        if ($c === null) {
            return $this->voltar($this->url(), 'erro', 'Conta não encontrada.');
        }
        $codigo = (new ComandaPixChave($this->db, $this->restaurante['id']))->codigo($c);
        if ($codigo instanceof \Cardapim\Services\Gerencia\Resultado) {
            return $this->voltar($volta, 'erro', $codigo->mensagem);
        }
        if ($this->post('total_visto') !== (string) $codigo['total']) {
            return $this->voltar($this->url('comandas/' . $idComanda . '/pix-chave'), 'aviso',
                'A conta mudou depois que o QR Code foi mostrado. Confira o novo valor (' . self::reais($codigo['total']) . ') com o cliente.');
        }
        $res = $this->comandas()->pagar($idComanda, 'pix', CaixaService::dec($codigo['conta']), '', (string) $codigo['taxa'], 'pix_chave');
        if (!$res->ok) {
            return $this->voltar($volta, 'erro', $res->mensagem);
        }
        \Cardapim\Services\Auditoria::registrar($this->usuario, 'Pix pela chave confirmado pelo garçom', sprintf('%s: %s conferido no banco por quem tocou em "Recebi o Pix".',
            (string) $c['rotulo'], self::reais($codigo['total'])));
        return $this->voltar($volta, 'sucesso', $res->mensagem);
    }

    /** Tela do QR Code. Com Accept: application/json devolve so a situacao (a tela consulta a cada 3 s). */
    public function verPix(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $pix = self::id($id) !== null ? $this->pix()->acompanhar((int) $id) : null;
        if ($pix === null) {
            return $json ? Response::json(['erro' => 'Pix não encontrado.'], 404, ['Cache-Control' => 'no-store']) : $this->voltar($this->url(), 'erro', 'Pix não encontrado.');
        }
        $c = $this->comandas()->detalhes((int) $pix['id_pedido']);
        $urlConta = $this->url('comandas/' . (int) $pix['id_pedido'] . '/conta');
        if ($json) {
            return Response::json([
                'status' => (string) $pix['status'],
                'conta_fechada' => $c !== null && !$c['aberta'],
                'url_conta' => $urlConta,
            ], 200, ['Cache-Control' => 'no-store']);
        }
        if ($pix['status'] !== 'pendente') {
            return $this->voltar($urlConta, $pix['status'] === 'pago' ? 'sucesso' : 'aviso',
                $pix['status'] === 'pago' ? 'Pix de ' . Numero::reais((string) $pix['valor']) . ' recebido.' : 'Este Pix não vale mais. Gere outro ou escolha outra forma.');
        }
        return $this->tela('garcom/pix', 'mesas', (string) ($c['rotulo'] ?? 'Mesa'), [
            'pix' => $pix,
            'c' => $c,
            'voltar' => $urlConta,
            'subtitulo' => 'QR Code Pix',
            'pageScripts' => ['vendor/qrcode-generator/qrcode.js'],
        ]);
    }

    public function cancelarPix(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $pix = self::id($id) !== null ? $this->pix()->buscar((int) $id) : null;
        if ($pix === null) {
            return $this->voltar($this->url(), 'erro', 'Pix não encontrado.');
        }
        $this->pix()->cancelar((int) $id);
        $atual = $this->pix()->buscar((int) $id);
        $volta = $this->url('comandas/' . (int) $pix['id_pedido'] . '/conta');
        if (($atual['status'] ?? '') === 'pago') {
            return $this->voltar($volta, 'sucesso', 'Este Pix já tinha sido pago.');
        }
        return $this->voltar($volta, 'sucesso', 'Pix cancelado. Escolha outra forma de pagamento.');
    }

    /** Consulta: preco, disponibilidade e quantas unidades ainda da para vender. */
    public function cardapioTela(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return $this->tela('garcom/cardapio', 'cardapio', 'Cardápio', ['cardapio' => $this->cardapio()]);
    }

    /* ---------- apoio ---------- */

    private function entrar(string $slug, bool $exigirCsrf = false): ?Response
    {
        $acesso = AcessoRestaurante::verificar($slug, 'garcom');
        if ($acesso instanceof Response) {
            return $acesso;
        }
        [$this->usuario, $this->restaurante] = $acesso;
        $this->db = Database::connect();
        \Cardapim\Services\Auditoria::noRestaurante($this->restaurante['nome']);
        if ($exigirCsrf && !Session::csrfValido($_POST['_csrf'] ?? null)) {
            return $this->voltar($this->url(), 'erro', 'Sua sessão expirou. Tente de novo.');
        }
        return null;
    }

    private function url(string $caminho = ''): string
    {
        return '/' . rawurlencode($this->restaurante['slug']) . '/garcom' . ($caminho !== '' ? '/' . ltrim($caminho, '/') : '');
    }

    private function voltar(string $url, string $tipo, string $mensagem): Response
    {
        if ($mensagem !== '') {
            Session::set('flash', ['tipo' => $tipo, 'mensagem' => $mensagem]);
        }
        return Response::redirect($url, 303);
    }

    /** @param array<string,mixed> $dados */
    private function tela(string $view, string $ativo, string $titulo, array $dados = []): Response
    {
        $flash = Session::flash('flash');
        return Guard::semCache(Response::html(View::render($view, [
            'pageTitle' => $titulo . ' · Garçom · ' . $this->restaurante['nome'] . ' | ' . marca(),
            'pageDescription' => 'Painel do garçom.',
            'noIndex' => true,
            'usuario' => $this->usuario,
            'csrf' => Session::tokenCsrf(),
            'restaurante' => $this->restaurante,
            'ativo' => $ativo,
            'tituloTela' => $titulo,
            'flash' => is_array($flash) ? $flash : null,
            'base' => $this->url(),
            'tempoReal' => TempoReal::ativo() ? '/api/v1/tempo-real/ticket?restaurante=' . rawurlencode($this->restaurante['slug']) : null,
            'voltar' => null,
            ...$dados,
        ], 'layouts/garcom')));
    }

    /** @return array<string,mixed>|null */
    private function detalhes(string $id): ?array
    {
        return self::id($id) !== null ? $this->comandas()->detalhes((int) $id) : null;
    }

    /**
     * Cardapio com disponibilidade e unidades restantes.
     * @return list<array{id:string,nome:string,produtos:list<array<string,mixed>>}>
     */
    private function cardapio(): array
    {
        $base = (new CardapioPublico($this->db))->categorias($this->restaurante['id']);
        $estoque = (new DisponibilidadeProdutos($this->db))->verificar($this->restaurante['id']);
        $categorias = [];
        foreach ($base['categorias'] as $cat) {
            foreach ($cat['produtos'] as &$p) {
                $d = $estoque[$p['id']] ?? null;
                $p['porcoes'] = $d['porcoes'] ?? null;
                $p['restante'] = $d['restante'] ?? null;
                $p['motivo'] = $d['motivo'] ?? null;
            }
            unset($p);
            $categorias[] = $cat;
        }
        return $categorias;
    }

    private function comandas(): ComandaService
    {
        return new ComandaService($this->db, $this->restaurante['id'], $this->usuario);
    }

    /** Impressao automatica do lancamento (ponto "Garcom: ao lancar itens"). Nunca desfaz o lancamento. */
    private function imprimirAoLancar(int $idComanda): ?Resultado
    {
        try {
            return $this->impressao()->aoLancar($idComanda);
        } catch (\Throwable $e) {
            error_log('[Cardapim] Impressao ao lancar indisponivel (' . get_class($e) . ').');
            return Resultado::falha('a impressora não respondeu. Use Imprimir > Só os itens novos.');
        }
    }

    private function permissoes(): PermissoesGarcom
    {
        return $this->permissoes ??= new PermissoesGarcom($this->db, $this->restaurante['id']);
    }

    private function impressao(): FilaImpressao
    {
        return new FilaImpressao($this->db, $this->restaurante['id'], $this->restaurante['nome'], $this->usuario);
    }

    private function pix(): ComandaPix
    {
        return new ComandaPix($this->db, $this->restaurante['id']);
    }

    private function post(string $campo): string
    {
        $valor = $_POST[$campo] ?? '';
        return is_string($valor) ? trim($valor) : '';
    }

    private static function id(string $valor): ?int
    {
        return ctype_digit($valor) && strlen($valor) <= 18 && (int) $valor > 0 ? (int) $valor : null;
    }

    /** Valor em centavos -> "R$ 12,34" (atalho das views). */
    public static function reais(int $centavos): string
    {
        return Numero::reais(CaixaService::dec($centavos));
    }
}
