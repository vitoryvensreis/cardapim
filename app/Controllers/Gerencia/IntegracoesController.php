<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Core\Session;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Services\Pedidos\AvisosWhatsApp;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Gerencia\Integracoes\AsaasService;
use Cardapim\Services\Gerencia\Integracoes\BaseIntegracao;
use Cardapim\Services\Gerencia\Integracoes\WhatsAppService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Services\WhatsApp\WhatsAppOficial;
use Cardapim\Shared\Seguranca\Cripto;

/** Aba Integracoes: WhatsApp (WAHA), Asaas e o inicio. O iFood fica em IfoodController. Rotas em /{slug}/gerencia/integracoes/... */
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
            // null = Assistente de IA desligado nesta instalacao
            'assistentes' => \Cardapim\Modules\Mcp\Conexoes::disponivel($this->db) ? (new \Cardapim\Modules\Mcp\Conexoes($this->db))->ativas((int) $this->restaurante['id']) : null,
            'agentConectado' => $this->agentConectado(),
            'agentDownload' => self::agentDownload(),
            'pageStyles' => ['css/integracoes.css'],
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
            'pageStyles' => ['css/integracoes.css'],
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
            'pageStyles' => ['css/integracoes.css'],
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
            'linkCardapio' => BaseIntegracao::urlPublica('/' . $this->restaurante['slug']),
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
            'pageStyles' => ['css/integracoes.css'],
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

    /* ---------- Internos ---------- */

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
            'pageStyles' => ['css/integracoes.css'],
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
}
