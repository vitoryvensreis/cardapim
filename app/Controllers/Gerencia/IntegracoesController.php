<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Core\Session;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Services\Pedidos\AvisosWhatsApp;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Gerencia\Integracoes\AsaasService;
use Cardapim\Services\Gerencia\Integracoes\BaseIntegracao;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Gerencia\Integracoes\IfoodService;
use Cardapim\Services\Gerencia\Integracoes\WhatsAppService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Ifood\BotaoLojaIfood;
use Cardapim\Services\Ifood\IfoodCatalogo;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\IfoodDiagnostico;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Services\WhatsApp\WhatsAppOficial;
use Cardapim\Shared\Seguranca\Cripto;

/** Aba Integracoes: iFood, WhatsApp (WAHA) e Asaas. Rotas em /{slug}/gerencia/integracoes/... */
final class IntegracoesController extends BaseGerencia
{
    public function inicio(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $integracoes = (new IntegracaoRepository($this->db))->todas($this->restaurante['id']);
        if (!$this->qrPermitido()) {
            $integracoes['whatsapp'] = $integracoes['whatsapp_oficial']; // so o oficial: o cartao leva aos avisos e boas-vindas dele
        }
        return $this->tela('gerencia/integracoes/inicio', 'integracoes', 'Integrações', [
            'integracoes' => $integracoes,
            'ifoodDisponivel' => IfoodApi::disponivel(),
            'whatsappPermitido' => $this->oficial() || $this->qrPermitido(),
            'whatsappDisponivel' => $this->oficial() || WhatsAppProvedores::algumDisponivel(),
            'oficial' => $this->oficial(),
            'metaTodas' => (static fn (array $c): bool => $c['ativo'] && $c['todas'])((new \Cardapim\Services\Plataforma\MetaRestaurantesConfig($this->db))->estado()),
            'bot' => BotWhatsApp::config($this->db, (int) $this->restaurante['id']),
            'agentConectado' => $this->agentConectado(),
            'agentDownload' => self::agentDownload(),
        ]);
    }

    /** Instalador mais recente do Deliveryzim Agent, no proprio site (deploy/scripts/agent-publicar.sh). */
    public static function agentDownload(): string
    {
        $dados = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/public/assets/agent/versao.json'), true);
        $versao = is_array($dados) ? (string) ($dados['versao'] ?? '') : '';
        return preg_match('/\A\d+\.\d+\.\d+\z/', $versao) === 1
            ? '/assets/agent/Deliveryzim-Agent-Setup-' . $versao . '.exe'
            // So ate a primeira publicacao no site: depois dela este endereco nao e mais usado.
            : 'https://github.com/vitoryvensreis/cardapim/releases/latest/download/Deliveryzim-Agent-Setup.exe';
    }

    private function agentConectado(): bool
    {
        try {
            return \Cardapim\Controllers\Api\DesktopAgentController::agenteConectado($this->db, (int) $this->restaurante['id']);
        } catch (\Throwable) {
            return false;
        }
    }

    /* ---------- Asaas ---------- */

    public function asaas(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return $this->telaAsaas([], []);
    }

    public function asaasConectar(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        if (!Cripto::disponivel()) {
            return $this->voltar($this->url('integracoes/asaas'), 'erro', 'A criptografia do servidor não está disponível. Avise o suporte.');
        }
        $resultado = $this->asaasServico()->conectar($this->post('ambiente'), (string) ($_POST['chave'] ?? ''), $this->post('email_avisos'));
        if ($resultado->ok) {
            return $this->voltar($this->url('integracoes/asaas'), 'sucesso', $resultado->mensagem);
        }
        return $this->telaAsaas($resultado->erros + ['_geral' => $resultado->mensagem], ['ambiente' => $this->post('ambiente'), 'email_avisos' => $this->post('email_avisos')], 422);
    }

    public function asaasWebhook(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->asaasServico()->configurarWebhook(), 'integracoes/asaas');
    }

    public function asaasTestar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->asaasServico()->testar(), 'integracoes/asaas');
    }

    public function asaasDesconectar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->asaasServico()->desconectar(), 'integracoes/asaas');
    }

    /* ---------- WhatsApp ---------- */

    public function whatsapp(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug)) {
            return $r;
        }
        $integracao = (new IntegracaoRepository($this->db))->buscar($this->restaurante['id'], 'whatsapp');
        AvisosWhatsApp::agendarEnvio((int) $this->restaurante['id']); // tenta de novo o que ficou na fila
        return $this->tela('gerencia/integracoes/whatsapp', 'integracoes', 'WhatsApp', [
            'integracao' => $integracao,
            'disponivel' => WhatsAppProvedores::algumDisponivel(),
            'erros' => [],
            'valores' => ['mensagem' => 'Olá! Esta é uma mensagem de teste do ' . $this->restaurante['nome'] . ' pelo ' . marca() . '.'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
        ] + $this->dadosAvisos());
    }

    public function whatsappConectar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->whatsappServico()->conectar(), 'integracoes/whatsapp');
    }

    /** JSON consultado pela tela enquanto o QR Code esta aberto. */
    public function whatsappEstado(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, false, true)) {
            return Response::json(['estado' => 'sessao', 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 401);
        }
        return Guard::semCache(Response::json($this->whatsappServico()->estado()));
    }

    /** JSON: codigo para conectar digitando no celular (quando a camera nao le o QR Code). */
    public function whatsappCodigo(string $slug): Response
    {
        if ($this->entrarWhatsapp($slug, false, true) !== null || !Session::csrfValido($_POST['_csrf'] ?? null)) {
            return Response::json(['ok' => false, 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 401);
        }
        $r = $this->whatsappServico()->pedirCodigo($this->post('telefone'));
        return Guard::semCache(Response::json($r, $r['ok'] ? 200 : 422));
    }

    public function whatsappTeste(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true, true)) {
            return $r;
        }
        $resultado = $this->whatsappServico()->enviarTeste($this->post('telefone'), (string) ($_POST['mensagem'] ?? ''));
        if ($resultado->ok || $resultado->erros === []) {
            return $this->responder($resultado, $this->url('integracoes/whatsapp') . '#teste');
        }
        return $this->tela('gerencia/integracoes/whatsapp', 'integracoes', 'WhatsApp', [
            'integracao' => (new IntegracaoRepository($this->db))->buscar($this->restaurante['id'], 'whatsapp'),
            'disponivel' => WhatsAppProvedores::algumDisponivel(),
            'erros' => $resultado->erros,
            'valores' => ['telefone' => $this->post('telefone'), 'mensagem' => (string) ($_POST['mensagem'] ?? '')],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
        ] + $this->dadosAvisos(), 422);
    }

    /** Quais avisos de pedido o WhatsApp do restaurante manda para os clientes. */
    public function whatsappAvisos(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $escolhidos = array_values(array_filter((array) ($_POST['avisos'] ?? []), 'is_string'));
        $antes = AvisosWhatsApp::ligados($this->db, (int) $this->restaurante['id']);
        AvisosWhatsApp::salvarLigados($this->db, (int) $this->restaurante['id'], $escolhidos, $this->post('pronto_so_retirada') === '1');
        AvisosWhatsApp::salvarCanal($this->db, (int) $this->restaurante['id'], $this->post('avisos_canal'));
        $depois = AvisosWhatsApp::ligados($this->db, (int) $this->restaurante['id']);
        $nomes = static fn (array $l): string => $l === [] ? 'nenhum' : implode(', ', array_map(static fn (string $e): string => AvisosWhatsApp::EVENTOS[$e][0], $l));
        \Cardapim\Services\Auditoria::registrar($this->usuario, 'WhatsApp: avisos aos clientes', 'Antes: ' . $nomes($antes) . '. Agora: ' . $nomes($depois) . '.');
        return $this->voltar($this->url('integracoes/whatsapp') . '#avisos', 'sucesso', $depois === []
            ? 'Avisos desligados. Os clientes não vão receber mensagens automáticas.'
            : 'Avisos salvos. Os clientes vão receber: ' . mb_strtolower($nomes($depois)) . '.');
    }

    /** Saudacao automatica apenas na primeira mensagem do dia em horario de funcionamento. */
    public function whatsappSaudacao(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $id = (int) $this->restaurante['id'];
        $mensagem = (string) ($_POST['saudacao_mensagem'] ?? '');
        $ativo = isset($_POST['saudacao_ativo']);
        if ($ativo && !$this->oficial() && !WhatsAppProvedores::recebimentoConfigurado()) {
            return $this->voltar($this->url('integracoes/whatsapp') . '#saudacao', 'erro',
                'O recebimento de mensagens ainda não foi configurado no servidor. Avise o suporte.');
        }
        try {
            $antes = SaudacaoWhatsApp::configuracao($this->db, $id);
            SaudacaoWhatsApp::salvar($this->db, $id, $ativo, $mensagem);
            \Cardapim\Services\Auditoria::registrar(
                $this->usuario,
                'WhatsApp: saudacao automatica',
                'Primeira mensagem do dia: ' . ($antes['ativo'] ? 'ligada' : 'desligada')
                    . ' -> ' . ($ativo ? 'ligada' : 'desligada') . '. Modelo atualizado.'
            );
            return $this->voltar($this->url('integracoes/whatsapp') . '#saudacao', 'sucesso',
                $ativo ? 'Boas-vindas ativadas para novos contatos durante o horário de funcionamento.' : 'Boas-vindas desativadas.');
        } catch (\InvalidArgumentException $e) {
            return $this->voltar($this->url('integracoes/whatsapp') . '#saudacao', 'erro', $e->getMessage());
        }
    }

    /** Aponta o recebimento de mensagens da instancia para o sistema (botao do diagnostico das boas-vindas). */
    public function whatsappSaudacaoWebhook(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true, true)) {
            return $r;
        }
        return $this->responder($this->whatsappServico()->corrigirWebhook(), $this->url('integracoes/whatsapp') . '#saudacao-diagnostico');
    }

    /** @return array{avisosLigados:list<string>,avisosRecentes:list<array<string,mixed>>} */
    private function dadosAvisos(): array
    {
        return [
            'qrPermitido' => $this->qrPermitido(),
            'whatsapps' => (new IntegracaoRepository($this->db))->whatsapps((int) $this->restaurante['id']),
            'avisosCanal' => AvisosWhatsApp::canal($this->db, (int) $this->restaurante['id']),
            'prontoSoRetirada' => AvisosWhatsApp::prontoSoRetirada($this->db, (int) $this->restaurante['id']),
            'sairam' => \Cardapim\Services\WhatsApp\SaidaWhatsApp::total($this->db, (int) $this->restaurante['id']),
            'avisosLigados' => AvisosWhatsApp::ligados($this->db, (int) $this->restaurante['id']),
            'avisosRecentes' => AvisosWhatsApp::recentes($this->db, (int) $this->restaurante['id']),
            'saudacao' => SaudacaoWhatsApp::configuracao($this->db, (int) $this->restaurante['id']),
            'webhookConfigurado' => $this->oficial() || WhatsAppProvedores::recebimentoConfigurado(),
            // Diagnostico das boas-vindas: o que aconteceu com as ultimas mensagens e se a instancia recebe mensagens.
            'saudacaoEventos' => \Cardapim\Services\WhatsApp\DiagnosticoSaudacao::ultimos((int) $this->restaurante['id']),
            'saudacaoEnvios' => \Cardapim\Services\WhatsApp\DiagnosticoSaudacao::envios($this->db, (int) $this->restaurante['id']),
            'saudacaoWebhook' => $this->whatsappServico()->situacaoWebhook(),
        ];
    }

    public function whatsappDesconectar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->whatsappServico()->desconectar(), 'integracoes/whatsapp');
    }

    /* ---------- Bot do WhatsApp (vem desativado; a administracao libera e a loja liga) ---------- */

    public function bot(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug)) {
            return $r;
        }
        $id = (int) $this->restaurante['id'];
        $config = BotWhatsApp::config($this->db, $id);
        return $this->tela('gerencia/integracoes/bot', 'integracoes', 'Bot do WhatsApp', [
            'bot' => $config,
            'whatsappConectado' => $this->whatsappConectado(),
            'whatsapps' => (new IntegracaoRepository($this->db))->whatsapps($id),
            'resumo' => $config['liberado'] ? BotWhatsApp::resumo($this->db, $id) : null,
            'pageScripts' => ['js/forms.js'],
        ]);
    }

    public function botAtivar(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $id = (int) $this->restaurante['id'];
        $url = $this->url('integracoes/whatsapp/bot');
        $ativar = $this->post('ativo') === '1';
        if ($ativar) {
            $erro = match (true) {
                !BotWhatsApp::config($this->db, $id)['liberado'] => 'O bot ainda não foi liberado para o seu restaurante. Fale com o suporte.',
                !$this->whatsappConectado() => 'Conecte o WhatsApp da loja antes de ativar o bot.',
                \Cardapim\Modules\Integracoes\IaConversa::contas($this->db) === [] => 'O bot está em manutenção. Avise o suporte.',
                default => null,
            };
            if ($erro !== null) {
                return $this->voltar($url, 'erro', $erro);
            }
        }
        BotWhatsApp::salvar($this->db, $id, ['ativo' => $ativar ? 1 : 0, 'pausado_ate' => null]);
        if ($ativar && isset((new IntegracaoRepository($this->db))->whatsapps($id)['whatsapp'])) {
            // Recebimento com as mensagens da propria loja: e assim que o bot sabe que uma pessoa respondeu.
            $ajuste = $this->whatsappServico()->corrigirWebhook();
            if (!$ajuste->ok) {
                BotWhatsApp::salvar($this->db, $id, ['ativo' => 0]);
                return $this->voltar($url, 'erro', 'O bot não foi ativado. ' . $ajuste->mensagem);
            }
        }
        \Cardapim\Services\Auditoria::registrar($this->usuario, 'Bot do WhatsApp ' . ($ativar ? 'ativado' : 'desativado'), 'Atendimento automático dos clientes pelo WhatsApp da loja.');
        return $this->voltar($url, 'sucesso', $ativar ? 'Bot ativado. Mande um "oi" de outro celular para ver como ele responde.' : 'Bot desativado. O WhatsApp da loja voltou a funcionar como antes.');
    }

    public function botSalvar(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $limpo = static fn (string $v, int $max): ?string => mb_substr(str_replace("\r\n", "\n", $v), 0, $max) ?: null;
        BotWhatsApp::salvar($this->db, (int) $this->restaurante['id'], [
            'nome' => $limpo((string) preg_replace('/\s+/u', ' ', $this->post('nome')), 60),
            'informacoes' => $limpo($this->post('informacoes'), 4000),
            'ignorar' => $limpo($this->post('ignorar'), 4000),
        ] + (\Cardapim\Shared\Esquema::tem($this->db, 'bot_audio') ? ['ouvir_audio' => $this->post('ouvir_audio') === '1' ? 1 : 0] : []) + (isset(BotWhatsApp::ESPERAS[$this->post('espera_max')]) ? ['espera_max' => (int) $this->post('espera_max')] : [])
            + (isset(BotWhatsApp::CANAIS[$this->post('canais')]) ? ['canais' => $this->post('canais')] : []));
        \Cardapim\Services\Auditoria::registrar($this->usuario, 'Bot do WhatsApp: informações salvas', 'Nome, informações da loja e contatos que o bot não atende.');
        return $this->voltar($this->url('integracoes/whatsapp/bot'), 'sucesso', 'Informações salvas. O bot já usa a partir da próxima mensagem.');
    }

    /** A pessoa terminou de atender: o bot volta a responder esta conversa. */
    public function botDevolver(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $this->db->prepare('UPDATE bot_conversas SET pausado_ate = NULL, motivo_pausa = NULL WHERE id = ? AND id_restaurante = ?')
            ->execute([(int) self::id($this->post('id')), (int) $this->restaurante['id']]);
        return $this->voltar($this->url('integracoes/whatsapp/bot'), 'sucesso', 'O bot voltou a atender esta conversa.');
    }

    /** Pergunta que o bot nao soube: com resposta, ela entra nas informacoes da loja; sem resposta, so sai da lista. */
    public function botDuvida(string $slug): Response
    {
        if ($r = $this->entrarWhatsapp($slug, true)) {
            return $r;
        }
        $loja = (int) $this->restaurante['id'];
        $id = (int) self::id($this->post('id'));
        $q = $this->db->prepare('SELECT duvida FROM bot_mensagens WHERE id = ? AND id_restaurante = ? AND duvida IS NOT NULL');
        $q->execute([$id, $loja]);
        $duvida = $q->fetchColumn();
        $resposta = mb_substr((string) preg_replace('/\s+/u', ' ', $this->post('resposta')), 0, 400);
        $url = $this->url('integracoes/whatsapp/bot');
        if (!is_string($duvida)) {
            return $this->voltar($url, 'erro', 'Esta pergunta já saiu da lista.');
        }
        if ($resposta !== '') {
            $novo = trim(((string) BotWhatsApp::config($this->db, $loja)['informacoes']) . "\n" . $duvida . ' Resposta: ' . $resposta);
            if (mb_strlen($novo) > 4000) {
                return $this->voltar($url, 'erro', 'As informações da loja chegaram ao limite. Apague algo antigo e tente de novo.');
            }
            BotWhatsApp::salvar($this->db, $loja, ['informacoes' => $novo]);
        }
        $this->db->prepare('UPDATE bot_mensagens SET duvida = NULL WHERE id_restaurante = ? AND duvida = ?')->execute([$loja, $duvida]);
        return $this->voltar($url, 'sucesso', $resposta !== '' ? 'Pronto, o bot aprendeu essa resposta.' : 'Pergunta retirada da lista.');
    }

    private function qrPermitido(): bool
    {
        return WhatsAppService::permitido($this->db, (int) $this->restaurante['id']);
    }

    /** Entrada das telas de WhatsApp e bot. A administracao pode desligar o QR Code na loja: as telas ficam se ela usa o oficial, as acoes do QR Code ($soQr) nao. */
    private function entrarWhatsapp(string $slug, bool $exigirCsrf = false, bool $soQr = false): ?Response
    {
        if ($r = $this->entrar($slug, $exigirCsrf)) {
            return $r;
        }
        return $this->qrPermitido() || (!$soQr && $this->oficial()) ? null
            : $this->voltar($this->url('integracoes'), 'erro', 'Esta opção não está disponível para o seu restaurante.');
    }

    /** A loja usa o WhatsApp oficial da Meta: avisos, boas-vindas e bot valem mesmo com o QR Code desligado. */
    private function oficial(): bool
    {
        return WhatsAppOficial::emUso($this->db, (int) $this->restaurante['id']);
    }

    private function whatsappConectado(): bool
    {
        return in_array('conectado', array_column((new IntegracaoRepository($this->db))->whatsapps((int) $this->restaurante['id']), 'status'), true);
    }

    /* ---------- iFood ---------- */

    public function ifood(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return Response::redirect($this->url('integracoes/ifood/status'));
    }

    public function ifoodStatus(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'status');
    }

    public function ifoodConfiguracoes(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'configuracoes');
    }

    /** Aba antiga "Loja": conta e horarios agora ficam em Configuracoes. */
    public function ifoodAbaLoja(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return Response::redirect($this->url('integracoes/ifood/configuracoes'));
    }

    public function ifoodAbaCardapio(string $slug): Response
    {
        return $this->abrirAbaIfood($slug, 'cardapio');
    }

    /** Aba antiga "Dados": os dados tecnicos ficam em Configuracoes, em "Detalhes tecnicos". */
    public function ifoodDados(string $slug): Response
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
            $naoImportados = $conta->conectada() ? \Cardapim\Services\Ifood\EventosIfood::pedidosNaoImportados($this->db, (int) $this->restaurante['id']) : 0;
        }
        return $this->tela('gerencia/integracoes/ifood', 'integracoes', 'iFood', [
            'integracao' => (new IntegracaoRepository($this->db))->buscar($this->restaurante['id'], 'ifood'),
            'disponivel' => IfoodApi::disponivel(),
            'regraPreco' => $conta->conectada() ? $conta->regraPreco() : \Cardapim\Services\Ifood\PrecoIfood::regra(null),
            'opcoes' => ['aceitar_automatico' => $conta->opcao('aceitar_automatico'), 'sincronizar_estoque' => $conta->opcao('sincronizar_estoque'), 'chat_widget' => $conta->opcao('chat_widget')],
            'chatWidgetPlataforma' => \Cardapim\Services\Ifood\ChatIfood::widget($this->db)['id'] !== '',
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
            'pageStyles' => ['css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
        ], $status);
    }

    public function ifoodIniciar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->iniciar(), 'integracoes/ifood/status');
    }

    public function ifoodConcluir(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->concluir($this->post('codigo')), 'integracoes/ifood/status');
    }

    public function ifoodLoja(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->escolherLoja($this->post('loja')), 'integracoes/ifood/status');
    }

    public function ifoodTestar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->testar(), 'integracoes/ifood/configuracoes');
    }

    public function ifoodCancelar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->cancelar(), 'integracoes/ifood/status');
    }

    public function ifoodDesconectar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->desconectar(), 'integracoes/ifood/status');
    }

    public function ifoodOpcoes(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarOpcoes(isset($_POST['aceitar_automatico']), isset($_POST['sincronizar_estoque']), isset($_POST['chat_widget'])), 'integracoes/ifood/configuracoes#opcoes');
    }

    /** Cardapio do iFood: cada item ligado a um produto (estoque e disponibilidade). */
    public function ifoodCardapio(string $slug): Response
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
            'pageStyles' => ['css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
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

    public function ifoodPrecos(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarRegraPreco($this->post('preco_tipo'), $this->post('preco_valor'),
            $this->post('preco_arredondar')), 'integracoes/ifood/cardapio#preco-ifood');
    }

    public function ifoodCardapioBuscar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->buscarCardapio(), 'integracoes/ifood/cardapio/vinculos');
    }

    public function ifoodCardapioLigar(string $slug): Response
    {
        $escolhas = is_array($_POST['produto'] ?? null) ? $_POST['produto'] : [];
        $volta = 'integracoes/ifood/cardapio/vinculos' . (in_array($_POST['filtro'] ?? '', ['soltos', 'erros'], true) ? '?filtro=' . $_POST['filtro'] : '');
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarLigacoes($escolhas), $volta);
    }

    public function ifoodSincronizar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->sincronizarAgora(), 'integracoes/ifood/cardapio/vinculos');
    }

    /* ---------- Cardapio publicado no iFood (Catalog) ---------- */

    public function ifoodPublicar(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $conta = new IfoodConta($this->db, (int) $this->restaurante['id']);
        if (!$conta->conectada()) {
            return $this->voltar($this->url('integracoes/ifood/status'), 'erro', 'Conecte o iFood primeiro.');
        }
        $pronto = \Cardapim\Services\Ifood\IfoodPublicacao::disponivel($this->db);
        return $this->tela('gerencia/integracoes/ifood-publicar', 'integracoes', 'Publicar no iFood', [
            'pronto' => $pronto,
            'categorias' => $pronto ? (new \Cardapim\Services\Ifood\IfoodPublicacao($this->db, (int) $this->restaurante['id']))->painel($conta->regraPreco()) : [],
            'precoPorProduto' => \Cardapim\Repositories\Gerencia\IfoodPrecoRepository::disponivel($this->db),
            'pageStyles' => ['css/ifood.css'],
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
        ]);
    }

    public function ifoodPublicarEnviar(string $slug): Response
    {
        $ids = is_array($_POST['produtos'] ?? null) ? array_values($_POST['produtos']) : [];
        // Os precos digitados na mesma tela valem antes de publicar (preco invalido: nada e publicado).
        $precos = is_array($_POST['precos'] ?? null) ? $_POST['precos'] : [];
        return $this->acao($slug, function () use ($ids, $precos): Resultado {
            if ($precos !== [] && \Cardapim\Repositories\Gerencia\IfoodPrecoRepository::disponivel($this->db)) {
                $salvo = $this->ifoodServico()->salvarPrecosProdutos($precos);
                if (!$salvo->ok) {
                    return $salvo;
                }
            }
            return $this->ifoodServico()->publicarCardapio($ids);
        }, 'integracoes/ifood/publicar');
    }

    public function ifoodPrecosProdutos(string $slug): Response
    {
        $precos = is_array($_POST['precos'] ?? null) ? $_POST['precos'] : [];
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->salvarPrecosProdutos($precos), 'integracoes/ifood/publicar');
    }

    public function ifoodPublicarSincronizar(string $slug): Response
    {
        return $this->acao($slug, fn (): Resultado => $this->ifoodServico()->sincronizarPublicacao(), 'integracoes/ifood/publicar');
    }

    /* ---------- Loja no iFood (Merchant): dados, pausas e horarios ---------- */

    public function ifoodMinhaLoja(string $slug): Response
    {
        // Compatibilidade com links antigos: a mesma pagina unica, sem painel duplicado.
        return $this->ifood($slug);
    }

    /** Cria pausa. Pela tela (fetch) devolve o card de pausas pronto, com o aviso dentro dele; sem JS, volta para a pagina. */
    public function ifoodPausaCriar(string $slug): Response
    {
        $porJs = self::pedidoPorJs();
        if ($r = $this->entrar($slug, !$porJs)) {
            return $porJs ? BotaoLojaIfood::semSessao() : $r;
        }
        if ($porJs && !\Cardapim\Core\Session::csrfValido($_POST['_csrf'] ?? null)) {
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
    public function ifoodPausaRapida(string $slug): Response
    {
        $porJs = self::pedidoPorJs();
        if ($r = $this->entrar($slug, !$porJs)) {
            return $porJs ? BotaoLojaIfood::semSessao() : $r;
        }
        if ($porJs && !\Cardapim\Core\Session::csrfValido($_POST['_csrf'] ?? null)) {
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

    public function ifoodPausaRemover(string $slug): Response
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
        if (!\Cardapim\Core\Session::csrfValido($_POST['_csrf'] ?? null)) {
            return Response::json(['ok' => false, 'mensagem' => 'Sua sessão expirou. Recarregue a página.'], 419);
        }
        $servico = $this->ifoodLojaServico();
        $res = $servico->removerPausa($this->post('pausa'));
        BotaoLojaIfood::esquecer($this->restaurante['id']);
        return $this->cardPausas($servico, $res, IfoodLojaService::novaPausa($servico->fusoDaLoja()));
    }

    /** GET de confirmacao: remover depende somente da ausencia do ID em GET /interruptions. */
    public function ifoodPausaEstado(string $slug): Response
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
            \Cardapim\Services\Ifood\EstadoLoja::reconciliar(
                $this->db, (int) $this->restaurante['id'], $operacoes, $lista
            );
        }

        $disponivel = $situacaoConsultada
            ? !\Cardapim\Services\Ifood\EstadoLoja::resumoOperacional($operacoes, $lista)['fechado'] : null;
        $estado['situacao'] = $operacoes;
        $estado['erros'] = $erros;
        $estado['divergencia'] = $listaConsultada && $situacaoConsultada
            && \Cardapim\Services\Ifood\EstadoLoja::resumoOperacional($operacoes, $lista)['divergente'];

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
                $zona = new \DateTimeZone(\Cardapim\Services\Ifood\FusoLojaIfood::PADRAO);
                $formatoInicio = strlen($inicioEsperado) === 19 ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i';
                $formatoFim = strlen($fimEsperado) === 19 ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i';
                $periodoConfirmado = $inicio !== null && $fim !== null
                    && $inicio->setTimezone($zona)->format($formatoInicio) === $inicioEsperado
                    && $fim->setTimezone($zona)->format($formatoFim) === $fimEsperado;
                break;
            }
        }
        $fuso = $servico->fusoDaLoja();
        $htmlPausas = \Cardapim\Core\View::render('gerencia/integracoes/_ifood-pausas', [
            'pausas' => $lista, 'erroLista' => $erros['pausas'] ?? ($erros['geral'] ?? null),
            'eP' => [], 'vP' => IfoodLojaService::novaPausa($fuso),
            'nota' => null, 'fusoLoja' => $fuso,
            'base' => $this->url(), 'csrf' => \Cardapim\Core\Session::tokenCsrf(),
        ], 'layouts/fragmento');
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $aviso = static fn (?string $msg): string => $msg
            ? '<div class="notice notice-warning"><div><p>' . htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></div></div>' : '';
        // Ao confirmar a remocao, renderiza disponibilidade atual obtida do
        // Merchant (ou o erro da consulta); nao reutiliza HTML anterior ao DELETE.
        $htmlStatus = ($acao === 'criar' || $registroConfirmado)
            ? \Cardapim\Core\View::render('gerencia/integracoes/_ifood-situacao', [
                'p' => $estado, 'e' => $escape, 'aviso' => $aviso,
            ], 'layouts/fragmento')
            : null;
        return \Cardapim\Services\Auth\Guard::semCache(Response::json([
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
    public function ifoodHorarios(string $slug): Response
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
    public function ifoodBotaoSituacao(string $slug): Response
    {
        if ($this->entrar($slug)) {
            return BotaoLojaIfood::semSessao();
        }
        return BotaoLojaIfood::situacao($this->db, $this->usuario, $this->restaurante['id']);
    }

    /** Botao "Abrir loja no iFood" do topo: abre a loja (JSON, X-CSRF-Token). */
    public function ifoodBotaoAbrir(string $slug): Response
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
        $html = \Cardapim\Core\View::render('gerencia/integracoes/_ifood-pausas', [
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
            'csrf' => \Cardapim\Core\Session::tokenCsrf(),
        ], 'layouts/fragmento');
        return \Cardapim\Services\Auth\Guard::semCache(Response::json([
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
        if ($r = str_starts_with($voltarPara, 'integracoes/whatsapp') ? $this->entrarWhatsapp($slug, true, true) : $this->entrar($slug, true)) {
            return $r;
        }
        if (!Cripto::disponivel()) {
            return $this->voltar($this->url($voltarPara), 'erro', 'A criptografia do servidor não está disponível. Avise o suporte.');
        }
        return $this->responder($executar(), $this->url($voltarPara));
    }

    /** @param array<string,string> $erros @param array<string,string> $valores */
    private function telaAsaas(array $erros, array $valores, int $status = 200): Response
    {
        $repo = new IntegracaoRepository($this->db);
        $integracao = $repo->buscar($this->restaurante['id'], 'asaas');
        return $this->tela('gerencia/integracoes/asaas', 'integracoes', 'Asaas', [
            'integracao' => $integracao,
            'urlWebhook' => $integracao['webhook_id'] !== null ? BaseIntegracao::urlPublica('/webhooks/asaas/' . $integracao['webhook_id']) : null,
            'eventos' => $repo->ultimosEventos($this->restaurante['id'], 'asaas'),
            'erros' => $erros,
            'valores' => $valores + ['ambiente' => $integracao['ambiente'] ?? 'producao', 'email_avisos' => (string) ($integracao['dados']['email_avisos'] ?? '')],
            'tokenWebhook' => $integracao['status'] !== 'desconectado' && empty($integracao['dados']['webhook_asaas_id'])
                ? (string) ($repo->credenciais($this->restaurante['id'], 'asaas')['token_webhook'] ?? '') : null,
            'pageScripts' => ['js/forms.js', 'js/integracoes.js'],
        ], $status);
    }

    private function asaasServico(): AsaasService
    {
        return new AsaasService($this->db, $this->usuario, $this->restaurante['id']);
    }

    private function whatsappServico(): WhatsAppService
    {
        return new WhatsAppService($this->db, $this->usuario, $this->restaurante['id']);
    }

    private function ifoodServico(): IfoodService
    {
        return new IfoodService($this->db, $this->usuario, $this->restaurante['id']);
    }
}
