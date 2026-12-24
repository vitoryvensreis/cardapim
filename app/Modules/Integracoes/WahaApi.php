<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Core\Config;
use Cardapim\Services\Gerencia\Integracoes\BaseIntegracao;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;
use Cardapim\Shared\Http\RespostaHttp;
use Cardapim\Services\WhatsApp\AtendimentoSaudacao;

/**
 * WAHA (WhatsApp HTTP API, motor GOWS/whatsmeow) na VPS de mensageria do Deliveryzim (docs/deploy/waha.md).
 * Uma sessao por restaurante, com o mesmo nome do padrao (deliveryzim_r{id}_...).
 *
 * Chaves:
 * - WAHA_API_KEY (so no .env do servidor): todas as chamadas, no cabecalho X-Api-Key.
 * - token da sessao (gerado aqui ao criar, guardado cifrado no banco): chave HMAC do webhook daquela loja.
 *   O webhook confere a assinatura (X-Webhook-Hmac, HMAC-SHA512 do corpo) com o token guardado da loja.
 * O webhook de cada sessao de loja aponta para /webhooks/waha/{WAHA_WEBHOOK_TOKEN} (evento "message":
 * so mensagens recebidas). A sessao da plataforma (codigos de acesso) nao tem webhook.
 */
class WahaApi implements ConversaWhatsApp, WebhookDeMensagens, RecuperacaoDeSessao
{
    /** Status do WAHA -> status unico dos servicos. PASSKEY_*: o WhatsApp pediu uma confirmacao no celular. */
    private const STATUS = [
        'WORKING' => 'CONNECTED',
        'SCAN_QR_CODE' => 'QRCODE',
        'STARTING' => 'INITIALIZING',
        'PASSKEY_REQUIRED' => 'PASSKEY',
        'PASSKEY_CONFIRMATION_REQUIRED' => 'PASSKEY',
    ];

    /** Cache apenas no processo atual, segregado pela sessão; nunca persiste telefone em disco. */
    private array $conversas = [];

    public function __construct(private readonly ClienteHttp $http = new ClienteHttp(20), private readonly ClienteHttp $sinais = new ClienteHttp(2))
    {
    }

    public function id(): string
    {
        return WhatsAppProvedores::WAHA;
    }

    public function configurado(): bool
    {
        return self::urlBase() !== '' && Config::get('WAHA_API_KEY') !== '';
    }

    public static function urlBase(): string
    {
        return rtrim(Config::get('WAHA_URL'), '/');
    }

    /** Endereco que o WAHA chama quando chega mensagem (vazio = webhook desligado). */
    public static function urlWebhook(): string
    {
        $segredo = Config::get('WAHA_WEBHOOK_TOKEN');
        return strlen($segredo) >= 32 ? BaseIntegracao::urlPublica('/webhooks/waha/' . rawurlencode($segredo)) : '';
    }

    public function webhookConfigurado(): bool
    {
        return self::urlWebhook() !== '';
    }

    public function criarSessao(string $sessao): string
    {
        $token = bin2hex(random_bytes(32));
        $r = $this->chamar('POST', '/api/sessions', [
            'name' => WhatsAppProvedores::sessao($sessao),
            'start' => false,
            'config' => self::configuracao($sessao, $token),
        ]);
        if (!$r->ok()) {
            throw new IntegracaoErro($r->status === 401 || $r->status === 403
                ? 'O servidor do WhatsApp recusou a conexão. Avise o suporte do ' . marca() . ' (chave do servidor incorreta).'
                : 'Não foi possível preparar o WhatsApp agora (código ' . $r->status . '). Tente de novo em instantes.');
        }
        return $token;
    }

    public function iniciar(string $sessao, string $token): void
    {
        $nome = WhatsAppProvedores::sessao($sessao);
        $r = $this->chamar('POST', '/api/sessions/' . $nome . '/start');
        if (!$r->ok() && $r->status === 422) { // ja iniciada (ex.: aguardando QR Code ha tempo): reinicia para gerar um novo
            $r = $this->chamar('POST', '/api/sessions/' . $nome . '/restart');
        }
        if (!$r->ok()) {
            throw new IntegracaoErro('Não foi possível iniciar o WhatsApp agora (código ' . $r->status . '). Tente de novo em instantes.');
        }
    }

    public function estado(string $sessao, string $token): array
    {
        $nome = WhatsAppProvedores::sessao($sessao);
        $r = $this->chamar('GET', '/api/sessions/' . $nome);
        if ($r->status === 404) {
            return ['status' => 'CLOSED', 'qrcode' => null];
        }
        if (!$r->ok()) {
            throw new IntegracaoErro('Não foi possível conferir a conexão do WhatsApp agora (código ' . $r->status . ').');
        }
        $bruto = strtoupper((string) ($r->json()['status'] ?? ''));
        if (in_array($bruto, ['STOPPED', 'FAILED'], true)) {
            return ['status' => 'CLOSED', 'qrcode' => null];
        }
        $status = self::STATUS[$bruto] ?? null;
        if ($status === null) {
            throw new IntegracaoErro('O servidor do WhatsApp retornou um estado de sessão desconhecido.');
        }
        if ($status !== 'QRCODE') {
            return ['status' => $status, 'qrcode' => null];
        }
        // Aguardando leitura: QR atual em base64 (Accept: application/json).
        $qr = $this->chamar('GET', '/api/' . $nome . '/auth/qr')->json();
        $dados = $qr['data'] ?? null;
        return is_string($dados) && $dados !== '' && preg_match('~\A[A-Za-z0-9+/=]+\z~', $dados) === 1
            ? ['status' => 'QRCODE', 'qrcode' => 'data:' . (is_string($qr['mimetype'] ?? null) ? $qr['mimetype'] : 'image/png') . ';base64,' . $dados]
            : ['status' => 'INITIALIZING', 'qrcode' => null];
    }

    public function reiniciar(string $sessao, string $token): void
    {
        $r = $this->chamar('POST', '/api/sessions/' . WhatsAppProvedores::sessao($sessao) . '/restart');
        if (!$r->ok()) {
            throw new IntegracaoErro('O servidor do WhatsApp não reiniciou a conexão (código ' . $r->status . ').');
        }
    }

    public function pedirCodigo(string $sessao, string $token, string $telefone): string
    {
        $digitos = preg_replace('/\D+/', '', $telefone) ?? '';
        if (strlen($digitos) < 10 || strlen($digitos) > 15) {
            throw new IntegracaoErro('Número de WhatsApp inválido.');
        }
        $r = $this->chamar('POST', '/api/' . WhatsAppProvedores::sessao($sessao) . '/auth/request-code', ['phoneNumber' => $digitos]);
        $codigo = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) ($r->json()['code'] ?? '')) ?? '');
        if (!$r->ok() || preg_match('/\A[A-Z0-9]{8}\z/', $codigo) !== 1) {
            throw new IntegracaoErro($r->status === 422 || $r->status === 400
                ? 'O WhatsApp não está aguardando conexão agora. Clique em "Gerar novo QR Code" e tente de novo.'
                : 'Não foi possível gerar o código agora (código ' . $r->status . '). Tente de novo em instantes.');
        }
        return substr($codigo, 0, 4) . '-' . substr($codigo, 4);
    }

    public function numero(string $sessao, string $token): ?string
    {
        try {
            $me = $this->chamar('GET', '/api/sessions/' . WhatsAppProvedores::sessao($sessao))->json()['me'] ?? null;
        } catch (IntegracaoErro) {
            return null;
        }
        $id = is_array($me) ? ($me['id'] ?? null) : null;
        $digitos = is_string($id) ? (preg_replace('/\D+/', '', explode('@', $id)[0]) ?? '') : '';
        return strlen($digitos) >= 10 && strlen($digitos) <= 15 ? $digitos : null;
    }

    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        $this->mandar('/api/sendText', $sessao, $telefone, ['text' => $mensagem]);
    }

    public function enviarImagem(string $sessao, string $token, string $telefone, string $imagem, string $legenda): void
    {
        $png = str_starts_with($imagem, "\x89PNG");
        $this->mandar('/api/sendImage', $sessao, $telefone, ['caption' => $legenda,
            'file' => ['mimetype' => $png ? 'image/png' : 'image/jpeg', 'filename' => $png ? 'pix.png' : 'pix.jpg', 'data' => base64_encode($imagem)]]);
    }

    public function baixarAudio(string $sessao, string $chat, array $audio): string
    {
        $caminho = self::caminhoArquivo($audio['url'] ?? null);
        $r = $caminho !== null ? $this->chamar('GET', $caminho) : null;
        if ($r === null || !$r->ok() || $r->corpo === '') {
            // O arquivo e temporario: se ja saiu, pede para o WAHA baixar esta mensagem de novo.
            $m = $this->chamar('GET', '/api/' . rawurlencode(WhatsAppProvedores::sessao($sessao)) . '/chats/' . rawurlencode($chat) . '/messages/' . rawurlencode((string) ($audio['id'] ?? '')) . '?downloadMedia=true');
            $caminho = self::caminhoArquivo($m->json()['media']['url'] ?? null);
            $r = $caminho !== null ? $this->chamar('GET', $caminho) : null;
        }
        if ($r === null || !$r->ok() || $r->corpo === '') {
            throw new IntegracaoErro('O servidor do WhatsApp não entregou o áudio.');
        }
        return $r->corpo;
    }

    /** O WAHA nao tem comando para apagar um arquivo: ele e temporario e o proprio servidor apaga (WHATSAPP_FILES_LIFETIME, 180 segundos). */
    public function apagarAudio(string $sessao, array $audio): void
    {
    }

    /** So o caminho do arquivo: a chave da API nunca vai para um endereco que veio de fora. */
    private static function caminhoArquivo(mixed $url): ?string
    {
        $caminho = is_string($url) ? (string) parse_url($url, PHP_URL_PATH) : '';
        return preg_match('~\A/api/files/[A-Za-z0-9_./@%=-]{1,500}\z~', $caminho) === 1 && !str_contains(rawurldecode($caminho), '..') ? $caminho : null;
    }

    /** @param array<string,mixed> $corpo */
    private function mandar(string $rota, string $sessao, string $telefone, array $corpo): void
    {
        $nome = WhatsAppProvedores::sessao($sessao);
        $chat = preg_match('/\A[0-9]{6,24}@lid\z/D', $telefone) === 1 ? $telefone : $this->conversa($nome, $telefone);
        try {
            $r = $this->chamar('POST', $rota, ['session' => $nome, 'chatId' => $chat] + $corpo);
        } catch (IntegracaoErro $e) {
            throw new IntegracaoErro('O servidor não confirmou o resultado do envio. Não repetir automaticamente.', IntegracaoErro::ENVIO_INCERTO, $e);
        }
        if ($r->status >= 500 || $r->status === 408) {
            throw new IntegracaoErro('O servidor não confirmou o resultado do envio (código ' . $r->status . ').', IntegracaoErro::ENVIO_INCERTO);
        }
        if (!$r->ok()) {
            throw new IntegracaoErro('O WhatsApp não conseguiu enviar a mensagem (código ' . $r->status . '). Confira se o número tem WhatsApp e se o celular está conectado.');
        }
    }

    /**
     * Indicador de processamento enquanto a resposta é realmente enviada.
     * Confirma leitura somente da mensagem atendida, após o envio bem-sucedido.
     * Sinais auxiliares têm timeout curto e nunca alteram o resultado do envio.
     */
    public function enviarSaudacao(string $sessao, string $token, string $telefone, string $mensagem, array $referencia): void
    {
        $ref = AtendimentoSaudacao::referencia($referencia['chat'] ?? null, $referencia['id'] ?? null);
        if ($ref === null || WhatsAppProvedores::restauranteDaSessao($sessao) === null) {
            $this->enviarTexto($sessao, $token, $telefone, $mensagem);
            return;
        }
        $corpo = ['session' => $sessao, 'chatId' => $ref['chat']];
        $digitacao = AtendimentoSaudacao::digitacao();
        if ($digitacao) {
            $this->sinal('/api/startTyping', $corpo);
        }
        try {
            $this->enviarTexto($sessao, $token, $telefone, $mensagem);
        } finally {
            if ($digitacao) {
                $this->sinal('/api/stopTyping', $corpo);
            }
        }
        if (AtendimentoSaudacao::leitura()) {
            $this->sinal('/api/sendSeen', $corpo + ['messageIds' => [$ref['id']]]);
        }
    }

    /** Marca as mensagens do cliente como vistas. @param list<string> $ids ids do WAHA (false_CHAT_ID) */
    public function visto(string $sessao, string $chat, array $ids): void
    {
        if ($ids !== [] && AtendimentoSaudacao::leitura()) {
            $this->sinal('/api/sendSeen', ['session' => $sessao, 'chatId' => $chat, 'messageIds' => $ids]);
        }
    }

    /** Mostra ou tira o "digitando..." da conversa enquanto o bot prepara a resposta. */
    public function digitando(string $sessao, string $chat, bool $ligar): void
    {
        $this->sinal($ligar ? '/api/startTyping' : '/api/stopTyping', ['session' => $sessao, 'chatId' => $chat]);
    }

    /** Numero (so digitos, com DDI) de um contato que o WhatsApp mostra como LID; null = o servidor nao sabe. */
    public function numeroDoLid(string $sessao, string $lid): ?string
    {
        if (preg_match('/\A[0-9]{6,24}@lid\z/D', $lid) !== 1) {
            return null;
        }
        try {
            $pn = $this->chamar('GET', '/api/' . WhatsAppProvedores::sessao($sessao) . '/lids/' . rawurlencode($lid))->json()['pn'] ?? null;
        } catch (IntegracaoErro) {
            return null;
        }
        return is_string($pn) && preg_match('/\A([0-9]{10,15})@(?:c\.us|s\.whatsapp\.net)\z/', $pn, $m) === 1 ? $m[1] : null;
    }

    private function sinal(string $caminho, array $corpo): void
    {
        if (!$this->configurado()) {
            return;
        }
        try {
            $this->sinais->enviar('POST', self::urlBase() . $caminho, ['X-Api-Key' => Config::get('WAHA_API_KEY')], $corpo);
        } catch (\Throwable) {
            // Presença e confirmação de leitura são opcionais; não repetir nem bloquear o texto.
        }
    }

    /**
     * Conversa certa do numero (no Brasil o WhatsApp pode guardar o numero sem o 9 extra). Sem resposta do servidor,
     * usa o numero como veio.
     */
    private function conversa(string $sessao, string $telefone): string
    {
        $digitos = preg_replace('/\D+/', '', $telefone) ?? '';
        if (strlen($digitos) < 10 || strlen($digitos) > 15) {
            throw new IntegracaoErro('Número de WhatsApp inválido.', IntegracaoErro::DESTINO_INVALIDO);
        }
        $chave = $sessao . ':' . $digitos;
        if (isset($this->conversas[$chave]) && $this->conversas[$chave]['ate'] > time()) {
            return $this->conversas[$chave]['chat'];
        }
        try {
            $r = $this->chamar('GET', '/api/contacts/check-exists?' . http_build_query(['phone' => $digitos, 'session' => $sessao]));
        } catch (IntegracaoErro) {
            return $digitos . '@c.us';
        }
        $d = $r->json();
        if ($r->ok() && ($d['numberExists'] ?? null) === false) {
            throw new IntegracaoErro('Este número não tem WhatsApp.', IntegracaoErro::DESTINO_INVALIDO);
        }
        $chat = $d['chatId'] ?? null;
        if ($r->ok() && ($d['numberExists'] ?? null) === true && is_string($chat) && preg_match('/\A[0-9]{6,24}@(c\.us|lid)\z/D', $chat) === 1) {
            if (count($this->conversas) >= 100) {
                $this->conversas = [];
            }
            $this->conversas[$chave] = ['chat' => $chat, 'ate' => time() + 60];
            return $chat;
        }
        return $digitos . '@c.us';
    }

    /**
     * Webhook gravado na sessao: 'ok' (aponta para o Deliveryzim, evento de mensagem e assinatura), 'errado' ou
     * 'desconhecido' (servidor nao respondeu).
     */
    public function situacaoWebhook(string $sessao, string $token): string
    {
        $esperado = self::urlWebhook();
        try {
            $r = $this->chamar('GET', '/api/sessions/' . WhatsAppProvedores::sessao($sessao));
        } catch (IntegracaoErro) {
            return 'desconhecido';
        }
        if (!$r->ok()) {
            return $r->status === 404 ? 'errado' : 'desconhecido';
        }
        $webhooks = $r->json()['config']['webhooks'] ?? null;
        foreach (is_array($webhooks) ? $webhooks : [] as $w) {
            $eventos = is_array($w) && is_array($w['events'] ?? null) ? $w['events'] : [];
            if ($esperado !== '' && ($w['url'] ?? null) === $esperado && (in_array('message', $eventos, true) || in_array('*', $eventos, true))) {
                return 'ok';
            }
        }
        return 'errado';
    }

    /**
     * Grava de novo o webhook da sessao (o WAHA reinicia a sessao para aplicar; o aparelho continua conectado).
     * $comBot: loja com o bot ligado tambem avisa as mensagens enviadas pela propria loja (para o bot parar quando alguem responde).
     */
    public function configurarWebhook(string $sessao, string $token, bool $comBot = false): void
    {
        if (self::urlWebhook() === '') {
            throw new IntegracaoErro('O recebimento de mensagens ainda não foi configurado no servidor. Avise o suporte.');
        }
        $nome = WhatsAppProvedores::sessao($sessao);
        $r = $this->chamar('PUT', '/api/sessions/' . $nome, ['name' => $nome, 'config' => self::configuracao($nome, $token, $comBot)]);
        if (!$r->ok()) {
            throw new IntegracaoErro('O servidor do WhatsApp não aceitou o ajuste agora (código ' . $r->status . '). Tente de novo em instantes.');
        }
    }

    /** Desconecta o aparelho e apaga a sessao. Erros sao ignorados (a limpeza automatica fecha o que sobrar). */
    public function sair(string $sessao, string $token): bool
    {
        $nome = WhatsAppProvedores::sessao($sessao);
        $confirmou = false;
        try {
            $confirmou = $this->chamar('POST', '/api/sessions/' . $nome . '/logout')->ok();
        } catch (IntegracaoErro) {
            // segue para apagar
        }
        return $this->apagar($nome) || $confirmou;
    }

    public function sessoesNoServidor(): array
    {
        $r = $this->chamar('GET', '/api/sessions?all=true');
        $lista = $r->json();
        if (!$r->ok() || !array_is_list($lista)) {
            throw new IntegracaoErro('O servidor do WhatsApp não listou as sessões (código ' . $r->status . ').');
        }
        $nomes = [];
        foreach ($lista as $item) {
            $nome = is_array($item) ? ($item['name'] ?? null) : null;
            if (is_string($nome) && preg_match('/\A[a-zA-Z0-9_-]{3,60}\z/', $nome) === 1) {
                $nomes[] = $nome;
            }
        }
        return $nomes;
    }

    public function encerrar(string $sessao): bool
    {
        return $this->apagar(WhatsAppProvedores::sessao($sessao));
    }

    /**
     * Configuracao da sessao: webhook so para lojas (a da plataforma so envia codigos), assinado com o token da loja.
     * @return array<string,mixed>
     */
    public static function configuracao(string $sessao, string $token, bool $comBot = false): array
    {
        $url = self::urlWebhook();
        if ($url === '' || WhatsAppProvedores::restauranteDaSessao($sessao) === null) {
            return ['webhooks' => []];
        }
        return ['webhooks' => [[
            'url' => $url,
            'events' => $comBot ? ['message', 'message.any'] : ['message'],
            'hmac' => ['key' => $token],
            // Deliveryzim fora do ar por instantes: tenta de novo (2 s, 4 s, 8 s...). Mensagem antiga e ignorada pela saudacao.
            'retries' => ['policy' => 'exponential', 'delaySeconds' => 2, 'attempts' => 4],
        ]]];
    }

    /** Assinatura do webhook: HMAC-SHA512 do corpo exatamente como chegou, com o token da sessao. */
    public static function assinaturaValida(string $corpo, string $token, ?string $recebida): bool
    {
        if ($token === '' || !is_string($recebida) || $recebida === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha512', $corpo, $token), strtolower(trim($recebida)));
    }

    private function apagar(string $nome): bool
    {
        try {
            $r = $this->chamar('DELETE', '/api/sessions/' . $nome);
        } catch (IntegracaoErro) {
            return false;
        }
        return $r->ok() || $r->status === 404;
    }

    /** @param array<mixed>|null $corpo */
    private function chamar(string $metodo, string $caminho, ?array $corpo = null): RespostaHttp
    {
        if (!$this->configurado()) {
            throw new IntegracaoErro('O WhatsApp ainda não está disponível neste servidor. Avise o suporte do ' . marca() . '.');
        }
        try {
            return $this->http->enviar($metodo, self::urlBase() . $caminho, ['X-Api-Key' => Config::get('WAHA_API_KEY')], $corpo);
        } catch (ErroHttp $erro) {
            throw new IntegracaoErro('O servidor do WhatsApp não respondeu: ' . $erro->getMessage());
        }
    }
}
