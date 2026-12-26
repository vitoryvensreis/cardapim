<?php

declare(strict_types=1);

namespace Cardapim\Shared\Http;

use Cardapim\Core\Config;
use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Plataforma\EnvioMensagemRepository;
use Cardapim\Shared\Esquema;
use PDO;
use Throwable;

/**
 * Anota cada mensagem que sai (WhatsApp oficial, QR Code e SMS) para o relatorio do adm > Custos > Envios.
 * Chamado pelo ClienteHttp, caminho unico das chamadas externas: canal novo de envio entra em identificar().
 * Guarda para quem, quando e por que. Nunca o texto, o codigo de acesso ou uma chave. Um erro aqui nunca atrapalha o envio.
 */
final class RegistroEnvios
{
    private static ?string $motivo = null;
    private static ?int $pedido = null;
    private static ?string $telefone = null;
    private static ?PDO $conexao = null;
    /** @var array<string,int> */
    private static array $lojas = [];

    /** Por que sao as proximas mensagens. $telefone: numero real quando o WhatsApp so mostra um codigo do contato. */
    public static function motivo(string $motivo, ?int $pedido = null, ?string $telefone = null): void
    {
        [self::$motivo, self::$pedido, self::$telefone] = [$motivo, $pedido, $telefone];
    }

    /** @param array<mixed>|string|null $corpo $r null = nao respondeu */
    public static function registrar(string $url, array|string|null $corpo, ?RespostaHttp $r): void
    {
        try {
            $e = is_array($corpo) ? self::identificar($url, $corpo) : null;
            if ($e === null) {
                return;
            }
            self::gravar($e, $r);
        } catch (Throwable $erro) {
            self::$conexao = null;
            error_log('[Deliveryzim] Registro de envios: ' . get_class($erro));
        }
    }

    /** @param array<string,mixed> $e */
    private static function gravar(array $e, ?RespostaHttp $r): void
    {
        $db = self::conexao();
        if (!Esquema::tem($db, 'envios')) {
            return;
        }
        $json = $r?->json() ?? [];
        // Sem resposta ou erro do servidor: pode ter saido. Recusa clara (4xx): nao saiu.
        $situacao = match (true) {
            $r !== null && $r->ok() => EnvioMensagemRepository::ENVIADA,
            $r === null || $r->status >= 500 || $r->status === 408 => EnvioMensagemRepository::INCERTA,
            default => EnvioMensagemRepository::FALHOU,
        };
        $id = $e['canal'] === 'oficial' ? ($json['messages'][0]['id'] ?? null) : null;
        if (isset($e['phone'])) {
            $e['loja'] = self::$lojas[$e['phone']] ??= self::lojaDoNumero($db, $e['phone']);
        }
        (new EnvioMensagemRepository($db))->saiu($e['loja'], $e['canal'], $e['motivo'], self::$motivo === $e['motivo'] ? self::$pedido : null, $e['destino'], $situacao,
            $situacao === EnvioMensagemRepository::FALHOU ? (string) ($e['canal'] === 'oficial' ? ($json['error']['code'] ?? $r?->status) : $r?->status) : null,
            is_string($id) && $id !== '' ? $id : null);
    }

    /** null = nao e envio de mensagem. @param array<mixed> $corpo @return array{canal:string, motivo:string, destino:?string, loja:int, phone?:string}|null */
    private static function identificar(string $url, array $corpo): ?array
    {
        $caminho = (string) parse_url($url, PHP_URL_PATH);
        $waha = rtrim(Config::get('WAHA_URL'), '/');
        if ($waha !== '' && str_starts_with($url, $waha . '/api/send') && in_array(basename($caminho), ['sendText', 'sendImage'], true)) {
            $loja = WhatsAppProvedores::restauranteDaSessao((string) ($corpo['session'] ?? '')) ?? 0;
            return ['canal' => 'qr', 'motivo' => self::$motivo ?? ($loja === 0 ? 'codigo' : 'outro'), 'destino' => self::destino((string) ($corpo['chatId'] ?? '')), 'loja' => $loja];
        }
        // "status" = confirmacao de leitura, que usa o mesmo endereco.
        if (str_starts_with($url, 'https://graph.facebook.com/') && preg_match('~/([0-9]{5,32})/messages\z~', $caminho, $m) === 1 && isset($corpo['type'])) {
            $modelo = (string) ($corpo['template']['name'] ?? '');
            return ['canal' => 'oficial', 'motivo' => self::$motivo ?? (preg_match('/\Adeliveryzim_v\d+_([a-z_]{3,20})\z/', $modelo, $n) === 1 ? 'aviso_' . $n[1] : 'outro'),
                'destino' => self::destino((string) ($corpo['to'] ?? $corpo['recipient'] ?? '')), 'loja' => 0, 'phone' => $m[1]];
        }
        if (isset($corpo['textMessage'], $corpo['phoneNumbers'][0]) && str_ends_with($caminho, '/messages')) {
            return ['canal' => 'sms', 'motivo' => self::$motivo ?? 'codigo', 'destino' => self::destino((string) $corpo['phoneNumbers'][0]), 'loja' => 0];
        }
        return null;
    }

    private static function destino(string $para): ?string
    {
        if (preg_match('/\A\+?([0-9]{10,15})(?:@c\.us|@s\.whatsapp\.net)?\z/', $para, $m) === 1) {
            return $m[1];
        }
        $telefone = preg_replace('/\D+/', '', (string) self::$telefone);
        return strlen((string) $telefone) >= 10 && strlen((string) $telefone) <= 15 ? $telefone : null;
    }

    private static function lojaDoNumero(PDO $db, string $phone): int
    {
        if (!Esquema::tem($db, 'meta_restaurantes')) {
            return 0;
        }
        $q = $db->prepare('SELECT id_restaurante FROM meta_restaurantes WHERE phone_id = ?');
        $q->execute([$phone]);
        return (int) $q->fetchColumn();
    }

    /** Rotinas e paginas em transacao usam conexao propria: se a transacao for desfeita, a mensagem ja saiu mesmo assim. */
    private static function conexao(): PDO
    {
        if (PHP_SAPI !== 'cli' && !Database::connect()->inTransaction()) {
            return Database::connect();
        }
        if (self::$conexao !== null) {
            try {
                self::$conexao->query('SELECT 1');
            } catch (Throwable) {
                self::$conexao = null; // ficou parada tempo demais e o banco fechou
            }
        }
        return self::$conexao ??= Database::novaConexao();
    }
}
