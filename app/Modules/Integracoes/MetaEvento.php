<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

/**
 * Le os avisos de mensagem da Meta e devolve no formato que o bot e as boas-vindas ja usam (o do WAHA).
 * Cliente com nome de usuario pode vir sem telefone, so com o id da Meta ("BR.1349..."): vira "66821349...@lid"
 * (as duas letras do pais em numeros), que cabe nas mesmas colunas e volta ao original em usuario().
 */
final class MetaEvento
{
    /**
     * @param array<string,mixed> $entry item de "entry" (assinatura ja conferida)
     * @return list<array{event:string, session:string, payload:array<string,mixed>}>
     */
    public static function mensagens(array $entry, string $phoneId, string $sessao): array
    {
        $saida = [];
        foreach (self::lista($entry['changes'] ?? null) as $c) {
            $v = $c['value'] ?? null;
            if (!is_array($v) || ($v['metadata']['phone_number_id'] ?? null) !== $phoneId) {
                continue;
            }
            $daLoja = ($c['field'] ?? null) === 'smb_message_echoes';
            if (!$daLoja && ($c['field'] ?? null) !== 'messages') {
                continue;
            }
            foreach (self::lista($v[$daLoja ? 'message_echoes' : 'messages'] ?? null) as $m) {
                $chat = $daLoja ? self::chat($m['to'] ?? null, $m['to_user_id'] ?? null) : self::chat($m['from'] ?? null, $m['from_user_id'] ?? null);
                $id = $m['id'] ?? null;
                if ($chat === null || isset($m['group_id']) || !is_string($id) || preg_match('~\A[A-Za-z0-9+/=._-]{5,400}\z~', $id) !== 1) {
                    continue;
                }
                $saida[] = [
                    'event' => $daLoja ? 'message.any' : 'message',
                    'session' => $sessao,
                    'payload' => [
                        'id' => self::idInterno($daLoja, $chat, $id),
                        'from' => $chat,
                        'fromMe' => $daLoja,
                        'source' => $daLoja ? 'app' : 'cliente',
                        'timestamp' => ctype_digit((string) ($m['timestamp'] ?? '')) ? (int) $m['timestamp'] : null,
                    ] + self::conteudo($m),
                ];
            }
        }
        return $saida;
    }

    /** Avisos de pedido que a Meta aceitou e depois nao entregou. @param array<string,mixed> $entry @return list<int> ids de pedido_avisos */
    public static function avisosFalhos(array $entry, string $phoneId): array
    {
        $ids = [];
        foreach (self::lista($entry['changes'] ?? null) as $c) {
            if (($c['field'] ?? null) !== 'messages' || ($c['value']['metadata']['phone_number_id'] ?? null) !== $phoneId) {
                continue;
            }
            foreach (self::lista($c['value']['statuses'] ?? null) as $s) {
                if (($s['status'] ?? null) === 'failed' && preg_match('/\Adeliveryzim-aviso:([1-9][0-9]{0,17})\z/', (string) ($s['biz_opaque_callback_data'] ?? ''), $m) === 1) {
                    $ids[] = (int) $m[1];
                }
            }
        }
        return $ids;
    }

    /** Mudancas da conta. @param array<string,mixed> $entry @return list<array{evento:string, waba:string}> */
    public static function conta(array $entry): array
    {
        $saida = [];
        foreach (self::lista($entry['changes'] ?? null) as $c) {
            if (($c['field'] ?? null) === 'account_update' && is_string($c['value']['event'] ?? null)) {
                $saida[] = ['evento' => $c['value']['event'], 'waba' => (string) ($c['value']['waba_info']['waba_id'] ?? $entry['id'] ?? '')];
            }
        }
        return $saida;
    }

    /** Id original da Meta de um id gravado pelo bot; null = nao guardado. */
    public static function idOriginal(string $interno): ?string
    {
        return preg_match('/\Afalse_[0-9]{6,24}@(?:c\.us|lid)_(wamid\.[A-Za-z0-9_@-]+)\z/', $interno, $m) === 1 ? strtr($m[1], '-_@', '+/=') : null;
    }

    /** "66821349...@lid" -> "BR.1349..."; null = e um telefone. */
    public static function usuario(string $destino): ?string
    {
        if (preg_match('/\A([0-9]{2})([0-9]{2})([0-9]{2,20})@lid\z/', $destino, $m) !== 1) {
            return null;
        }
        $pais = chr((int) $m[1]) . chr((int) $m[2]);
        return preg_match('/\A[A-Z]{2}\z/', $pais) === 1 ? $pais . '.' . $m[3] : null;
    }

    private static function chat(mixed $telefone, mixed $usuario): ?string
    {
        if (is_string($telefone) && preg_match('/\A[0-9]{10,15}\z/', $telefone) === 1) {
            return $telefone . '@c.us';
        }
        return is_string($usuario) && preg_match('/\A([A-Z])([A-Z])\.([0-9]{2,20})\z/', $usuario, $m) === 1
            ? ord($m[1]) . ord($m[2]) . $m[3] . '@lid' : null;
    }

    private static function idInterno(bool $daLoja, string $chat, string $id): string
    {
        $prefixo = ($daLoja ? 'true_' : 'false_') . $chat . '_';
        $limpo = strtr($id, '+/=', '-_@');
        // Cabe em bot_mensagens.id_externo (180). Id grande demais vira resumo: so perde a confirmacao de leitura.
        return $prefixo . (strlen($prefixo . $limpo) <= 180 ? $limpo : 'h' . hash('sha256', $id));
    }

    /** @param array<string,mixed> $m @return array<string,mixed> */
    private static function conteudo(array $m): array
    {
        $tipo = (string) ($m['type'] ?? '');
        $c = is_array($m[$tipo] ?? null) ? $m[$tipo] : [];
        $texto = match ($tipo) {
            'text' => $c['body'] ?? '',
            'button' => $c['text'] ?? '',
            'interactive' => $c['button_reply']['title'] ?? $c['list_reply']['title'] ?? '',
            default => $c['caption'] ?? '',
        };
        $midia = ['audio' => 'audio/ogg', 'image' => 'image/jpeg', 'video' => 'video/mp4', 'document' => 'application/pdf', 'sticker' => 'sticker'][$tipo] ?? null;
        return ['body' => is_string($texto) ? $texto : '', 'hasMedia' => $midia !== null]
            + ($midia !== null ? ['media' => ['mimetype' => $midia] + ($tipo === 'audio' && is_string($c['id'] ?? null) ? ['midia' => $c['id']] : [])] : [])
            + ($tipo === 'location' ? ['location' => $c] : []);
    }

    /** @return list<array<string,mixed>> */
    private static function lista(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }
}
