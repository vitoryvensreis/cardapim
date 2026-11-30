<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

/** Validação e extração de status sem conservar o payload original. */
final class MetaWebhook
{
    public const PREFIXO = 'deliveryzim-otp:';

    private const STATUS = ['sent' => 2, 'failed' => 3, 'delivered' => 4, 'read' => 5];

    public static function desafio(array $query, string $token): ?string
    {
        $modo = $query['hub_mode'] ?? $query['hub.mode'] ?? null;
        $recebido = $query['hub_verify_token'] ?? $query['hub.verify_token'] ?? null;
        $challenge = $query['hub_challenge'] ?? $query['hub.challenge'] ?? null;
        if ($token === '' || $modo !== 'subscribe' || !is_string($recebido)
            || !hash_equals($token, $recebido) || !is_string($challenge)
            || preg_match('/\A[0-9]{1,128}\z/', $challenge) !== 1) {
            return null;
        }
        return $challenge;
    }

    public static function assinaturaValida(string $corpo, string $assinatura, string $secret): bool
    {
        return $secret !== '' && preg_match('/\Asha256=[a-f0-9]{64}\z/', $assinatura) === 1
            && hash_equals('sha256=' . hash_hmac('sha256', $corpo, $secret), $assinatura);
    }

    /** @return list<array{id:?string, message_id:string, situacao:int}> */
    public static function extrair(array $dados, string $wabaId, string $phoneId, string $prefixo = self::PREFIXO): array
    {
        if ($wabaId === '' || $phoneId === '' || ($dados['object'] ?? null) !== 'whatsapp_business_account') {
            return [];
        }
        $eventos = [];
        foreach (self::lista($dados['entry'] ?? null) as $entry) {
            if (($entry['id'] ?? null) !== $wabaId) {
                continue;
            }
            foreach (self::lista($entry['changes'] ?? null) as $change) {
                $v = $change['value'] ?? null;
                if (($change['field'] ?? null) !== 'messages' || !is_array($v)
                    || ($v['metadata']['phone_number_id'] ?? null) !== $phoneId) {
                    continue;
                }
                foreach (self::lista($v['statuses'] ?? null) as $status) {
                    $messageId = $status['id'] ?? null;
                    $situacao = $status['status'] ?? null;
                    if (!is_string($messageId) || preg_match('/\A[\x21-\x7e]{1,512}\z/', $messageId) !== 1
                        || !is_string($situacao) || !isset(self::STATUS[$situacao])) {
                        continue;
                    }
                    $opaque = $status['biz_opaque_callback_data'] ?? null;
                    $id = null;
                    if (is_string($opaque) && preg_match('/\A' . preg_quote($prefixo, '/') . '([a-f0-9]{32})\z/', $opaque, $m) === 1) {
                        $id = $m[1];
                    }
                    $eventos[] = ['id' => $id, 'message_id' => $messageId, 'situacao' => self::STATUS[$situacao]];
                }
            }
        }
        return $eventos;
    }

    private static function lista(mixed $valor): array
    {
        return is_array($valor) ? array_filter($valor, 'is_array') : [];
    }
}
