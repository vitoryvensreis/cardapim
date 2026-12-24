<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;

/**
 * WhatsApp oficial da loja (Cloud API da Meta) no mesmo contrato do WAHA: bot, avisos e boas-vindas nao sabem a diferenca.
 * A "sessao" e so o nome interno da conexao (integracoes.dados.sessao); quem identifica a loja na Meta e o phone_id.
 * Texto livre so vale ate 24 horas depois da ultima mensagem do cliente; fora disso, enviarModelo().
 */
final class MetaOficialApi implements ConversaWhatsApp
{
    private const BASE = 'https://graph.facebook.com/' . MetaRestauranteApi::VERSAO . '/';
    private const TOKEN_INVALIDO = 190;
    /** Numero invalido, sem WhatsApp ou que nao pode receber: nao adianta repetir. */
    private const DESTINO = [131026, 131030, 131021, 130472, 131050];

    /** Ultima mensagem vista em cada conversa: o "digitando" da Meta e ligado por ela. @var array<string,string> */
    private array $ultima = [];

    public function __construct(private readonly string $phoneId, private readonly string $token = '', private readonly ClienteHttp $http = new ClienteHttp(15),
        private readonly ClienteHttp $sinais = new ClienteHttp(3))
    {
    }

    public function id(): string
    {
        return WhatsAppProvedores::META;
    }

    public function configurado(): bool
    {
        return MetaRestauranteApi::idValido($this->phoneId);
    }

    public function criarSessao(string $sessao): string
    {
        throw new IntegracaoErro('Conecte pela tela do WhatsApp oficial.');
    }

    public function iniciar(string $sessao, string $token): void
    {
        throw new IntegracaoErro('Conecte pela tela do WhatsApp oficial.');
    }

    public function estado(string $sessao, string $token): array
    {
        return ['status' => 'CONNECTED', 'qrcode' => null];
    }

    public function numero(string $sessao, string $token): ?string
    {
        return null;
    }

    public function sair(string $sessao, string $token): bool
    {
        return true;
    }

    public function sessoesNoServidor(): array
    {
        return [];
    }

    public function encerrar(string $sessao): bool
    {
        return false;
    }

    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        $this->enviar($token, self::destino($telefone) + ['type' => 'text', 'text' => ['preview_url' => true, 'body' => mb_substr($mensagem, 0, 4096)]]);
    }

    /** A imagem sobe primeiro para a Meta e a mensagem leva so o codigo dela: nada fica num endereco publico. */
    public function enviarImagem(string $sessao, string $token, string $telefone, string $imagem, string $legenda): void
    {
        $destino = self::destino($telefone);
        if (!$this->configurado() || $token === '') {
            throw new IntegracaoErro('O WhatsApp oficial da loja não está conectado.');
        }
        $tipo = str_starts_with($imagem, "\x89PNG") ? 'image/png' : 'image/jpeg';
        try {
            $r = $this->http->arquivo(self::BASE . $this->phoneId . '/media', ['messaging_product' => 'whatsapp', 'type' => $tipo],
                ['campo' => 'file', 'nome' => $tipo === 'image/png' ? 'pix.png' : 'pix.jpg', 'tipo' => $tipo, 'dados' => $imagem], ['Authorization' => 'Bearer ' . $token]);
        } catch (ErroHttp $e) {
            throw new IntegracaoErro('A Meta não recebeu a imagem.', 0, $e);
        }
        $id = $r->json()['id'] ?? null;
        if (!$r->ok() || !is_string($id) || $id === '') {
            throw new IntegracaoErro('A Meta não aceitou a imagem (código ' . $r->status . ').');
        }
        $this->enviar($token, $destino + ['type' => 'image', 'image' => ['id' => $id, 'caption' => mb_substr($legenda, 0, 1024)]]);
    }

    public function baixarAudio(string $sessao, string $chat, array $audio): string
    {
        $id = self::midia($audio);
        try {
            $url = $this->http->enviar('GET', self::BASE . $id . '?phone_number_id=' . $this->phoneId, ['Authorization' => 'Bearer ' . $this->token])->json()['url'] ?? null;
            // O token so vai para o endereco de arquivos da propria Meta.
            if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || preg_match('/\A([a-z0-9-]+\.)*fbsbx\.com\z/', strtolower((string) parse_url($url, PHP_URL_HOST))) !== 1) {
                throw new IntegracaoErro('A Meta não informou onde está o áudio.');
            }
            $r = $this->http->enviar('GET', $url, ['Authorization' => 'Bearer ' . $this->token, 'Accept' => '*/*']);
        } catch (ErroHttp $e) {
            throw new IntegracaoErro('A Meta não entregou o áudio.', 0, $e);
        }
        if (!$r->ok() || $r->corpo === '') {
            throw new IntegracaoErro('A Meta não entregou o áudio (código ' . $r->status . ').');
        }
        return $r->corpo;
    }

    public function apagarAudio(string $sessao, array $audio): void
    {
        try {
            $r = $this->http->enviar('DELETE', self::BASE . self::midia($audio) . '?phone_number_id=' . $this->phoneId, ['Authorization' => 'Bearer ' . $this->token]);
            if (!$r->ok()) {
                error_log('[Deliveryzim] Audio nao apagado na Meta (codigo ' . $r->status . '); ela apaga sozinha em 7 dias.');
            }
        } catch (ErroHttp|IntegracaoErro) {
            error_log('[Deliveryzim] Audio nao apagado na Meta; ela apaga sozinha em 7 dias.');
        }
    }

    /** @param array<string,mixed> $audio */
    private static function midia(array $audio): string
    {
        $id = (string) ($audio['midia'] ?? '');
        return preg_match('/\A[0-9]{5,40}\z/', $id) === 1 ? $id : throw new IntegracaoErro('Áudio sem código da Meta.');
    }

    /** Modelo aprovado (unico jeito de falar fora das 24 horas). @param list<string> $valores na ordem de {{1}}, {{2}}... */
    public function enviarModelo(string $token, string $telefone, string $modelo, array $valores, string $referencia): void
    {
        $this->enviar($token, self::destino($telefone) + [
            'type' => 'template',
            'biz_opaque_callback_data' => $referencia,
            'template' => ['name' => $modelo, 'language' => ['code' => 'pt_BR'], 'components' => [[
                'type' => 'body',
                'parameters' => array_map(static fn (string $v): array => ['type' => 'text', 'text' => $v], $valores),
            ]]],
        ]);
    }

    public function visto(string $sessao, string $chat, array $ids): void
    {
        // Ler a mais recente marca a conversa toda ($ids vem da mais nova para a mais antiga).
        $id = MetaEvento::idOriginal((string) ($ids[0] ?? ''));
        if ($id !== null) {
            $this->ultima[$chat] = $id;
            $this->sinal($id, false);
        }
    }

    /** So liga: some sozinho quando a resposta chega ou em 25 segundos. */
    public function digitando(string $sessao, string $chat, bool $ligar): void
    {
        if ($ligar && isset($this->ultima[$chat])) {
            $this->sinal($this->ultima[$chat], true);
        }
    }

    private function sinal(string $id, bool $digitando): void
    {
        if ($this->token === '' || !$this->configurado()) {
            return;
        }
        try {
            $this->sinais->enviar('POST', self::BASE . $this->phoneId . '/messages', ['Authorization' => 'Bearer ' . $this->token],
                ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $id] + ($digitando ? ['typing_indicator' => ['type' => 'text']] : []));
        } catch (\Throwable) {
            // Opcional: nao repete nem impede a resposta.
        }
    }

    public function numeroDoLid(string $sessao, string $lid): ?string
    {
        return null;
    }

    /** @return array<string,string> */
    private static function destino(string $telefone): array
    {
        $usuario = MetaEvento::usuario($telefone);
        if ($usuario !== null) {
            return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'recipient' => $usuario];
        }
        if (preg_match('/\A[0-9]{10,15}\z/', $telefone) !== 1) {
            throw new IntegracaoErro('Número de WhatsApp inválido.', IntegracaoErro::DESTINO_INVALIDO);
        }
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $telefone];
    }

    /** @param array<string,mixed> $corpo */
    private function enviar(string $token, array $corpo): void
    {
        if (!$this->configurado() || $token === '') {
            throw new IntegracaoErro('O WhatsApp oficial da loja não está conectado.');
        }
        try {
            $r = $this->http->enviar('POST', self::BASE . $this->phoneId . '/messages', ['Authorization' => 'Bearer ' . $token], $corpo);
        } catch (ErroHttp $e) {
            throw new IntegracaoErro('A Meta não confirmou o resultado do envio. Não repetir automaticamente.', IntegracaoErro::ENVIO_INCERTO, $e);
        }
        $d = $r->json();
        if ($r->ok() && is_string($d['messages'][0]['id'] ?? null)) {
            return;
        }
        $codigo = (int) ($d['error']['code'] ?? 0);
        if ($codigo === 0) {
            throw new IntegracaoErro('A Meta não confirmou o resultado do envio (código ' . $r->status . ').', IntegracaoErro::ENVIO_INCERTO);
        }
        if (in_array($codigo, self::DESTINO, true)) {
            throw new IntegracaoErro('Este número não pode receber mensagens pelo WhatsApp.', IntegracaoErro::DESTINO_INVALIDO);
        }
        if ($codigo === 131047) {
            throw new IntegracaoErro('O cliente não escreve há mais de 24 horas: só um modelo aprovado pode ser enviado.', IntegracaoErro::FORA_DA_JANELA);
        }
        throw new IntegracaoErro(match ($codigo) {
            self::TOKEN_INVALIDO => 'A autorização da Meta venceu ou foi retirada. Conecte de novo em Integrações > WhatsApp oficial.',
            131042 => 'Falta forma de pagamento na conta da Meta. Cadastre o cartão no Gerenciador do WhatsApp.',
            132000, 132001, 132007, 132015, 132016 => 'O modelo deste aviso ainda não foi aprovado pela Meta.',
            default => 'A Meta não aceitou a mensagem (código ' . $codigo . ').',
        });
    }
}
