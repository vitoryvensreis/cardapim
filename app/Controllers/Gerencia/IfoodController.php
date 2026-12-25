<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Core\Session;
use Cardapim\Core\View;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\Gerencia\IfoodPrecoRepository;
use Cardapim\Repositories\Gerencia\IfoodVinculoRepository;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Gerencia\Integracoes\IfoodService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Ifood\BotaoLojaIfood;
use Cardapim\Services\Ifood\ChatIfood;
use Cardapim\Services\Ifood\EstadoLoja;
use Cardapim\Services\Ifood\EventosIfood;
use Cardapim\Services\Ifood\FusoLojaIfood;
use Cardapim\Services\Ifood\IfoodCatalogo;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\IfoodDiagnostico;
use Cardapim\Services\Ifood\IfoodPublicacao;
use Cardapim\Services\Ifood\PrecoIfood;
use Cardapim\Shared\Seguranca\Cripto;

/** iFood na gerencia: conexao, cardapio, precos, pausas, horarios e configuracoes. Rotas em /{slug}/gerencia/integracoes/ifood/... */
final class IfoodController extends BaseGerencia
{
    public function inicio(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return Response::redirect($this->url('integracoes/ifood/status'));
    }

    public function status(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'status');
    }

    public function configuracoes(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'configuracoes');
    }

    /** Aba antiga "Loja": conta e horarios agora ficam em Configuracoes. */
    public function abaLoja(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return Response::redirect($this->url('integracoes/ifood/configuracoes'));
    }

    public function abaCardapio(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'cardapio');
    }

    /** Aba antiga "Dados": os dados tecnicos ficam em Configuracoes, em "Detalhes tecnicos". */
    public function dados(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return Response::redirect($this->url('integracoes/ifood/configuracoes#detalhes'));
    }

    private function abrirAbaIfood(string $slug, string $aba): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return $this->telaIfood($aba);
    }

    /** Renderiza somente os dados da aba selecionada. */
    private function telaIfood(string $aba = 'status', array $erros = [], array $valores = [], int $status = 200): Response
    {
        $conta = new IfoodConta($this->db, (int) $this->restaurante['id']);
        $catalogo = new IfoodCatalogo($this->db, (int) $this->restaurante['id']);
        $mostrarCatalogo = $conta->conectada() && $aba === 'cardapio';
        $erroCatalogo = $mostrarCatalogo ? $this->atualizarCatalogoIfood($catalogo, $conta) : null;
        $itens = $mostrarCatalogo ? $catalogo->itens() : [];
        $produtosLocais = $mostrarCatalogo ? $catalogo->produtos() : [];
        $pedidosHoje = 0;
        $naoImportados = 0;
        if ($aba === 'status') {
            $hoje = $this->db->prepare("SELECT COUNT(*) FROM pedidos WHERE id_restaurante = ? AND origem = 'ifood' AND criado_em >= ?");
            $hoje->execute([$this->restaurante['id'], date('Y-m-d 00:00:00')]);
            $pedidosHoje = (int) $hoje->fetchColumn();
            $naoImportados = $conta->conectada() ? EventosIfood::pedidosNaoImportados($this->db, (int) $this->restaurante['id']) : 0;
        }
        return $this->tela('gerencia/integracoes/ifood', 'integracoes', 'iFood', [
            'integracao' => (new IntegracaoRepository($this->db))->buscar($this->restaurante['id'], 'ifood'),
            'disponivel' => IfoodApi::disponivel(),
            'regraPreco' => $conta->conectada() ? $conta->regraPreco() : PrecoIfood::regra(null),
            'opcoes' => ['aceitar_automatico' => $conta->opcao('aceitar_automatico'), 'sincronizar_estoque' => $conta->opcao('sincronizar_estoque'), 'chat_widget' => $conta->opcao('chat_widget')],
            'chatWidgetPlataforma' => ChatIfood::widget($this->db)['id'] !== '',
            'resumoCardapio' => [
                'locais' => count($produtosLocais),
                'total' => count($itens),
                'ligados' => count(array_filter($itens, static fn (array $i): bool => $i['id_produto'] !== null && (int) $i['produto_ativo'] === 1)),
                'arquivados' => count(array_filter($itens, static fn (array $i): bool => $i['id_produto'] !== null && (int) $i['produto_ativo'] !== 1)),
                'erros' => count(array_filter($itens, static fn (array $i): bool => $i['ultimo_erro'] !== null)),
                'confirmado' => $mostrarCatalogo && $erroCatalogo === null,
            ],
            'erroCatalogo' => $erroCatalogo,
            'abaIfood' => $aba,
            'pedidosHoje' => $pedidosHoje,
            'naoImportados' => $naoImportados,
            'painel' => $conta->conectada() && $aba !== 'cardapio' ? $this->ifoodLojaServico()->painel() : null,
            'diagnosticoMerchant' => $conta->conectada() && $aba === 'configuracoes' ? IfoodDiagnostico::recentes((int) $this->restaurante['id'], 30) : [],
            'erros' => $erros,
            'valores' => $valores,
            'pageStyles' => ['css/integracoes.css', 'css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js', 'js/ifood.js'],
        ], $status);
    }

    public function iniciar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->iniciar(), 'integracoes/ifood/status');
    }

    public function concluir(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->concluir($this->post('codigo')), 'integracoes/ifood/status');
    }

    public function loja(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->escolherLoja($this->post('loja')), 'integracoes/ifood/status');
    }

    public function testar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->testar(), 'integracoes/ifood/configuracoes');
    }

    public function cancelar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->cancelar(), 'integracoes/ifood/status');
    }

    public function desconectar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->desconectar(), 'integracoes/ifood/status');
    }

    public function opcoes(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarOpcoes(isset($_POST['aceitar_automatico']), isset($_POST['sincronizar_estoque']), isset($_POST['chat_widget'])), 'integracoes/ifood/configuracoes#opcoes');
    }

    /** Cardapio do iFood: cada item ligado a um produto (estoque e disponibilidade). */
    public function cardapio(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $conta = new IfoodConta($this->db, (int) $this->restaurante['id']);
        if (!$conta->conectada()) {
            return $this->voltar($this->url('integracoes/ifood/status'), 'erro', 'Conecte o iFood primeiro.');
        }
        $catalogo = new IfoodCatalogo($this->db, (int) $this->restaurante['id']);
        $erroCatalogo = $this->atualizarCatalogoIfood($catalogo, $conta);
        $filtro = in_array($_GET['filtro'] ?? '', ['soltos', 'erros'], true) ? (string) $_GET['filtro'] : 'todos';
        $itens = $catalogo->itens();
        return $this->tela('gerencia/integracoes/ifood-cardapio', 'integracoes', 'Cardápio do iFood', [
            'itens' => $itens,
            'erroCatalogo' => $erroCatalogo,
            'filtro' => $filtro,
            'produtos' => $catalogo->produtos(),
            'sincronizar' => $conta->opcao('sincronizar_estoque'),
            'pageStyles' => ['css/integracoes.css', 'css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js', 'js/ifood.js'],
        ]);
    }

    /** Consulta o catalogo real; em falha de API preserva o ultimo cache. */
    private function atualizarCatalogoIfood(IfoodCatalogo $catalogo, IfoodConta $conta): ?string
    {
        try {
            $catalogo->importar($conta, false);
            return null;
        } catch (IntegracaoErro $erro) {
            return $erro->getMessage();
        }
    }

    public function precos(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarRegraPreco($this->post('preco_tipo'), $this->post('preco_valor'),
            $this->post('preco_arredondar')), 'integracoes/ifood/cardapio#preco-ifood');
    }

    public function cardapioBuscar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->buscarCardapio(),
            $this->post('volta') === 'publicar' ? 'integracoes/ifood/publicar#itens-portal' : 'integracoes/ifood/cardapio/vinculos');
    }

    public function cardapioLigar(string $slug): Response
    {
        $escolhas = is_array($_POST['produto'] ?? null) ? $_POST['produto'] : [];
        $volta = $this->post('volta') === 'publicar' ? 'integracoes/ifood/publicar#itens-portal'
            : 'integracoes/ifood/cardapio/vinculos' . (in_array($_POST['filtro'] ?? '', ['soltos', 'erros'], true) ? '?filtro=' . $_POST['filtro'] : '');
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarLigacoes($escolhas), $volta);
    }

    public function sincronizar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->sincronizarAgora(), 'integracoes/ifood/cardapio/vinculos');
    }

    /* ---------- Cardapio publicado no iFood (Catalog) ---------- */

    public function publicar(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $conta = new IfoodConta($this->db, (int) $this->restaurante['id']);
        if (!$conta->conectada()) {
            return $this->voltar($this->url('integracoes/ifood/status'), 'erro', 'Conecte o iFood primeiro.');
        }
        $pronto = IfoodPublicacao::disponivel($this->db);
        return $this->tela('gerencia/integracoes/ifood-publicar', 'integracoes', 'Cardápio no iFood', [
            'pronto' => $pronto,
            'categorias' => $pronto ? (new IfoodPublicacao($this->db, (int) $this->restaurante['id']))->painel($conta->regraPreco()) : [],
            'precoPorProduto' => IfoodPrecoRepository::disponivel($this->db),
            'itensPortal' => $pronto ? $this->itensDoPortal() : [],
            'produtos' => (new IfoodCatalogo($this->db, (int) $this->restaurante['id']))->produtos(),
            'pageStyles' => ['css/integracoes.css', 'css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js', 'js/ifood.js'],
        ]);
    }

    /**
     * Itens que existem no iFood e nao foram publicados por aqui (montados no Portal ou vindos em um pedido).
     * Le o que ja esta guardado: a aba Cardapio e o botao "Buscar" consultam o iFood.
     * @return list<array<string,mixed>>
     */
    private function itensDoPortal(): array
    {
        $id = (int) $this->restaurante['id'];
        $daqui = array_column((new IfoodVinculoRepository($this->db, $id))->todos('item'), 'ifood_id');
        return array_values(array_filter((new IfoodCatalogo($this->db, $id))->itens(),
            static fn (array $i): bool => !in_array((string) $i['ifood_item_id'], $daqui, true)));
    }

    public function publicarEnviar(string $slug): Response
    {
        $ids = is_array($_POST['produtos'] ?? null) ? array_values($_POST['produtos']) : [];
        // Os precos digitados na mesma tela valem antes de publicar (preco invalido: nada e publicado).
        $precos = is_array($_POST['precos'] ?? null) ? $_POST['precos'] : [];
        return $this->acao($slug, function () use ($ids, $precos): Resultado {
            if ($precos !== [] && IfoodPrecoRepository::disponivel($this->db)) {
                $salvo = $this->ifoodServico()->salvarPrecosProdutos($precos);
                if (!$salvo->ok) {
                    return $salvo;
                }
            }
            return $this->ifoodServico()->publicarCardapio($ids);
        }, 'integracoes/ifood/publicar');
    }

    public function precosProdutos(string $slug): Response
    {
        $precos = is_array($_POST['precos'] ?? null) ? $_POST['precos'] : [];
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarPrecosProdutos($precos), 'integracoes/ifood/publicar');
    }

    public function publicarSincronizar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->sincronizarPublicacao(), 'integracoes/ifood/publicar');
    }

    /* ---------- Loja no iFood (Merchant): dados, pausas e horarios ---------- */

    public function minhaLoja(string $slug): Response
    {
        // Compatibilidade com links antigos: a mesma pagina unica, sem painel duplicado.
        return $this->inicio($slug);
    }

    /** Cria pausa. Pela tela (fetch) devolve o card de pausas pronto, com o aviso dentro dele; sem JS, volta para a pagina. */
    public function pausaCriar(string $slug): Response
    {
        $porJs = self::pedidoPorJs();
        if ($r = $this->entrar($slug, !$porJs)) {
            return $porJs ? BotaoLojaIfood::semSessao() : $r;
        }
        if ($porJs && !Session::csrfValido($_POST['_csrf'] ?? null)) {
            return Response::json(['ok' => false, 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 419);
        }
        $valores = ['descricao' => $this->post('descricao'), 'inicio' => $this->post('inicio'), 'fim' => $this->post('fim')];
        $servico = $this->ifoodLojaServico();
        $res = $servico->criarPausa($valores['descricao'], $valores['inicio'], $valores['fim']);
        BotaoLojaIfood::esquecer($this->restaurante['id']);
        if ($porJs) {
            return $this->cardPausas($servico, $res, $res->ok ? IfoodLojaService::novaPausa($servico->fusoDaLoja()) : $valores);
        }
        if ($res->ok || $res->erros === []) {
            return $this->responder($res, $this->url('integracoes/ifood/status#pausas'));
        }
        return $this->telaLojaIfood(['pausa' => $res->erros + ['_geral' => $res->mensagem]], ['pausa' => $valores], 422);
    }

    /**
     * POST .../integracoes/ifood/pausas/rapida - "Pausar so o iFood" por 30 min, 1 h, 2 h ou ate o fim do dia.
     * O cardapio proprio segue so o horario do Perfil (#106), entao o link continua recebendo pedidos.
     */
    public function pausaRapida(string $slug): Response
    {
        $porJs = self::pedidoPorJs();
        if ($r = $this->entrar($slug, !$porJs)) {
            return $porJs ? BotaoLojaIfood::semSessao() : $r;
        }
        if ($porJs && !Session::csrfValido($_POST['_csrf'] ?? null)) {
            return Response::json(['ok' => false, 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 419);
        }
        $servico = $this->ifoodLojaServico();
        $res = $servico->pausaRapida($this->post('duracao'));
        BotaoLojaIfood::esquecer($this->restaurante['id']);
        if ($porJs) {
            return $this->cardPausas($servico, $res, IfoodLojaService::novaPausa($servico->fusoDaLoja()),
                $servico->periodoDaUltimaRapida() ?? []);
        }
        return $this->responder($res, $this->url('integracoes/ifood/status#pausas'));
    }

    public function pausaRemover(string $slug): Response
    {
        $porJs = self::pedidoPorJs();
        if (!$porJs) {
            return $this->acao($slug, function (): Resultado {
                BotaoLojaIfood::esquecer($this->restaurante['id']);
                return $this->ifoodLojaServico()->removerPausa($this->post('pausa'));
            }, 'integracoes/ifood/status#pausas');
        }
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        if (!Session::csrfValido($_POST['_csrf'] ?? null)) {
            return Response::json(['ok' => false, 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 419);
        }
        $servico = $this->ifoodLojaServico();
        $res = $servico->removerPausa($this->post('pausa'));
        BotaoLojaIfood::esquecer($this->restaurante['id']);
        return $this->cardPausas($servico, $res, IfoodLojaService::novaPausa($servico->fusoDaLoja()));
    }

    /** GET de confirmacao: remover depende somente da ausencia do ID em GET /interruptions. */
    public function pausaEstado(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        $id = (string) ($_GET['pausa'] ?? '');
        $acao = (string) ($_GET['acao'] ?? '');
        if (preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $id) !== 1 || !in_array($acao, ['criar', 'remover'], true)) {
            return Response::json(['ok' => false, 'mensagem' => 'Identificador da pausa inválido.'], 422);
        }
        $servico = $this->ifoodLojaServico();
        $estado = $servico->acompanharPausa($acao !== 'remover');
        $lista = $estado['pausas'];
        $erros = $estado['erros'];
        $presente = in_array($id, array_column($lista, 'id'), true);
        // [] devolvido com HTTP OK confirma que nao ha interrupcoes.
        // [] por falha na API NAO confirma exclusao.
        $listaConsultada = !isset($erros['pausas']) && !isset($erros['geral']);
        $registroConfirmado = $listaConsultada && ($acao === 'criar' ? $presente : !$presente);
        $pausaVigente = false;
        foreach ($lista as $pausa) {
            if ($pausa['id'] !== $id) {
                continue;
            }
            $ini = IfoodApi::data((string) ($pausa['inicio'] ?? ''))?->getTimestamp();
            $fim = IfoodApi::data((string) ($pausa['fim'] ?? ''))?->getTimestamp();
            $pausaVigente = $ini !== null && $fim !== null && $ini <= time() && $fim > time();
            break;
        }
        $operacoes = $estado['situacao'];
        $situacaoConsultada = $operacoes !== [] && !isset($erros['situacao']) && !isset($erros['geral']);

        // Na remocao, a ausencia do ID no GET /interruptions continua sendo
        // a UNICA confirmacao. Apenas depois dela buscamos GET /status para
        // atualizar o card e o snapshot MySQL que alimenta o botao do topo.
        if ($acao === 'remover' && $registroConfirmado) {
            $atualizacao = $servico->atualizarDisponibilidadeConfirmada($lista);
            $operacoes = $atualizacao['situacao'];
            $situacaoConsultada = $atualizacao['erro'] === null;
            if ($atualizacao['erro'] !== null) {
                $erros['situacao'] = $atualizacao['erro'];
            }
        } elseif ($acao === 'criar' && $listaConsultada && $situacaoConsultada) {
            // Um GET validado apos criar pausa atualiza o cabecalho sem aguardar o cron.
            EstadoLoja::reconciliar(
                $this->db, (int) $this->restaurante['id'], $operacoes, $lista
            );
        }

        $disponivel = $situacaoConsultada
            ? !EstadoLoja::resumoOperacional($operacoes, $lista)['fechado'] : null;
        $estado['situacao'] = $operacoes;
        $estado['erros'] = $erros;
        $estado['divergencia'] = $listaConsultada && $situacaoConsultada
            && EstadoLoja::resumoOperacional($operacoes, $lista)['divergente'];

        $botao = null;
        if ($listaConsultada && $situacaoConsultada) {
            BotaoLojaIfood::esquecer((int) $this->restaurante['id']);
            $botao = $servico->situacaoAgora();
        } elseif ($acao === 'remover' && $registroConfirmado) {
            $botao = [
                'estado' => 'erro', 'texto' => 'Verificando iFood',
                'detalhe' => 'A pausa foi removida, mas o iFood ainda não confirmou a disponibilidade.',
                'pode_abrir' => false,
            ];
        }

        // A mesma pausa pode ser devolvida com horas diferentes do que foi solicitado.
        // Confirmar o periodo no fuso fixo antes de informar agendamento correto.
        $inicioEsperado = (string) ($_GET['inicio'] ?? '');
        $fimEsperado = (string) ($_GET['fim'] ?? '');
        $periodoConfirmado = $acao === 'remover' || ($inicioEsperado === '' && $fimEsperado === '');
        if ($acao === 'criar' && $inicioEsperado !== '' && $fimEsperado !== ''
            && preg_match('/\\A\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}(?::\\d{2})?\\z/', $inicioEsperado) === 1
            && preg_match('/\\A\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}(?::\\d{2})?\\z/', $fimEsperado) === 1) {
            $periodoConfirmado = false;
            foreach ($lista as $pausa) {
                if ($pausa['id'] !== $id) {
                    continue;
                }
                $inicio = IfoodApi::data((string) ($pausa['inicio'] ?? ''));
                $fim = IfoodApi::data((string) ($pausa['fim'] ?? ''));
                $zona = new \DateTimeZone(FusoLojaIfood::PADRAO);
                $formatoInicio = strlen($inicioEsperado) === 19 ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i';
                $formatoFim = strlen($fimEsperado) === 19 ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i';
                $periodoConfirmado = $inicio !== null && $fim !== null
                    && $inicio->setTimezone($zona)->format($formatoInicio) === $inicioEsperado
                    && $fim->setTimezone($zona)->format($formatoFim) === $fimEsperado;
                break;
            }
        }
        $fuso = $servico->fusoDaLoja();
        $htmlPausas = View::render('gerencia/integracoes/_ifood-pausas', [
            'pausas' => $lista, 'erroLista' => $erros['pausas'] ?? ($erros['geral'] ?? null),
            'eP' => [], 'vP' => IfoodLojaService::novaPausa($fuso),
            'nota' => null, 'fusoLoja' => $fuso,
            'base' => $this->url(), 'csrf' => Session::tokenCsrf(),
        ], 'layouts/fragmento');
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $aviso = static fn (?string $msg): string => $msg
            ? '<div class="notice notice-warning"><div><p>' . htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></div></div>' : '';
        // Ao confirmar a remocao, renderiza disponibilidade atual obtida do
        // Merchant (ou o erro da consulta); nao reutiliza HTML anterior ao DELETE.
        $htmlStatus = ($acao === 'criar' || $registroConfirmado)
            ? View::render('gerencia/integracoes/_ifood-situacao', [
                'p' => $estado, 'e' => $escape, 'aviso' => $aviso,
            ], 'layouts/fragmento')
            : null;
        return Guard::semCache(Response::json([
            'ok' => true, 'lista_consultada' => $listaConsultada, 'registro_confirmado' => $registroConfirmado,
            'vigente' => $pausaVigente,
            'periodo_confirmado' => $periodoConfirmado,
            'situacao_consultada' => $situacaoConsultada,
            'disponivel' => $disponivel,
            'html' => $htmlPausas, 'html_status' => $htmlStatus,
            'situacao_botao' => $botao,
            'erro_consulta' => $erros !== [],
        ]));
    }

    /** Horario no iFood: o do Perfil (padrao) ou um horario diferente so para o iFood. */
    public function horarios(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (($_POST['horario_proprio'] ?? '') !== '1') {
            return $this->responder($this->ifoodLojaServico()->usarHorarioDoPerfil(), $this->url('integracoes/ifood/configuracoes#horarios'));
        }
        $entrada = is_array($_POST['h'] ?? null) ? $_POST['h'] : [];
        $res = $this->ifoodLojaServico()->salvarHorarios($entrada);
        if ($res->ok || $res->erros === []) {
            return $this->responder($res, $this->url('integracoes/ifood/configuracoes#horarios'));
        }
        return $this->telaLojaIfood(['horarios' => $res->erros + ['_geral' => $res->mensagem]], ['horarios' => $entrada, 'horario_proprio' => true], 422);
    }

    /** Botao "Abrir loja no iFood" do topo: situacao (JSON). */
    public function botaoSituacao(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        return BotaoLojaIfood::situacao($this->db, $this->usuario, $this->restaurante['id']);
    }

    /** Botao "Abrir loja no iFood" do topo: abre a loja (JSON, X-CSRF-Token). */
    public function botaoAbrir(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        return BotaoLojaIfood::abrir($this->db, $this->usuario, $this->restaurante['id']);
    }

    /* ---------- Internos ---------- */

    /** Envio feito pelo JS da tela (fetch com X-Requested-With: fetch). */
    private static function pedidoPorJs(): bool
    {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    }

    /** JSON com o card de pausas atualizado e o aviso dentro dele. @param array<string,string> $valores */
    /** @param array{inicio?:string, fim?:string} $periodo periodo calculado no servidor (pausa rapida), para a tela acompanhar */
    private function cardPausas(IfoodLojaService $servico, Resultado $res, array $valores, array $periodo = []): Response
    {
        $lista = $servico->pausasAgora();
        $pendente = $res->ok && ($lista['erro'] !== null || !$servico->alteracaoConfirmada($lista['pausas']));
        $html = View::render('gerencia/integracoes/_ifood-pausas', [
            'pausas' => $lista['pausas'],
            'erroLista' => $lista['erro'],
            'eP' => $res->ok ? [] : $res->erros,
            'vP' => $valores,
            'fusoLoja' => $servico->fusoDaLoja(),
            'nota' => [
                'tipo' => $res->ok ? ($pendente ? 'pendente' : 'sucesso') : 'erro',
                'mensagem' => $pendente
                    ? $res->mensagem . ' Ainda não foi possível confirmar a alteração na consulta ao iFood.'
                    : ($res->ok || $res->erros === [] ? $res->mensagem : 'Confira os campos destacados.'),
            ],
            'base' => $this->url(),
            'csrf' => Session::tokenCsrf(),
        ], 'layouts/fragmento');
        return Guard::semCache(Response::json([
            'ok' => $res->ok,
            'mensagem' => $res->mensagem,
            'html' => $html,
            'id_pausa' => $res->ok ? ($servico->idCriado() ?? $servico->idRemovido()) : null,
            'acao' => $servico->idCriado() !== null ? 'criar' : 'remover',
            'inicio' => (string) ($periodo['inicio'] ?? ''),
            'fim' => (string) ($periodo['fim'] ?? ''),
            'registro_confirmado' => $res->ok && !$pendente,
        ], $res->ok ? 200 : 422));
    }

    /** @param array<string,array<string,string>> $erros @param array<string,mixed> $valores */
    private function telaLojaIfood(array $erros, array $valores, int $status = 200): Response
    {
        return $this->telaIfood(isset($erros['horarios']) ? 'loja' : 'status', $erros, $valores, $status);
    }

    private function ifoodLojaServico(): IfoodLojaService
    {
        return new IfoodLojaService($this->db, $this->usuario, $this->restaurante['id']);
    }

    /** POST simples: CSRF, executa e volta com o aviso. @param callable():Resultado $executar */
    private function acao(string $slug, callable $executar, string $voltarPara): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!Cripto::disponivel()) {
            return $this->voltar($this->url($voltarPara), 'erro', 'A criptografia do servidor não está disponível. Avise o suporte.');
        }
        return $this->responder($executar(), $this->url($voltarPara));
    }

    private function ifoodServico(): IfoodService
    {
        return new IfoodService($this->db, $this->usuario, $this->restaurante['id']);
    }
}
