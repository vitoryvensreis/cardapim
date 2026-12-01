<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Core\Config;
use Cardapim\Realtime\RedisConexao;
use Throwable;

/**
 * Referência temporária à mensagem que originou a saudação.
 * MySQL continua sendo a fonte de verdade do envio; Redis é auxiliar e opcional.
 * Nunca grava conteúdo da conversa nem confirma leitura de todo o chat.
 */
final class AtendimentoSaudacao
{
    public static function digitacao(): bool
    {
        return Config::get('WHATSAPP_SAUDACAO_DIGITACAO', '1') === '1';
    }

    public static function leitura(): bool
    {
        return Config::get('WHATSAPP_SAUDACAO_LEITURA', '1') === '1';
    }

    /** @return array{chat:string,id:string}|null */
    public static function referencia(mixed $chat, mixed $id): ?array
    {
        if (!is_string($chat) || !is_string($id)
            || preg_match('/\A[0-9]{6,24}@(c\.us|lid)\z/D', $chat) !== 1
            || strlen($id) > 180
            || !str_starts_with($id, 'false_' . $chat . '_')
            || preg_match('/\A[A-Za-z0-9_.@-]+\z/D', $id) !== 1
            || strlen($id) <= strlen('false_' . $chat . '_')) {
            return null;
        }
        return ['chat' => $chat, 'id' => $id];
    }

    private static function chave(int $loja, int $fila, string $sessao): string
    {
        return RedisConexao::canal('whatsapp:saudacao:' . $loja . ':' . $fila . ':' . hash('sha256', $sessao));
    }

    public static function guardar(int $loja, int $fila, string $sessao, array $evento): void
    {
        $ref = self::referencia($evento['chatOriginal'] ?? null, $evento['messageId'] ?? null);
        if ($fila <= 0 || $ref === null || !RedisConexao::configurado() || (!self::digitacao() && !self::leitura())) {
            return;
        }
        try {
            $redis = RedisConexao::conectar(0.2);
            try {
                $redis->comando('SET', self::chave($loja, $fila, $sessao), json_encode($ref, JSON_THROW_ON_ERROR), 'EX', '600', 'NX');
            } finally {
                $redis->fechar();
            }
        } catch (Throwable) {
            // Redis indisponível nunca impede o atendimento.
        }
    }

    /** @return array{chat:string,id:string}|null */
    public static function buscar(int $loja, int $fila, string $sessao): ?array
    {
        if (!RedisConexao::configurado() || (!self::digitacao() && !self::leitura())) {
            return null;
        }
        try {
            $redis = RedisConexao::conectar(0.2);
            try {
                $valor = $redis->comando('GET', self::chave($loja, $fila, $sessao));
                $ref = is_string($valor) ? json_decode($valor, true, 8, JSON_THROW_ON_ERROR) : null;
                return is_array($ref) ? self::referencia($ref['chat'] ?? null, $ref['id'] ?? null) : null;
            } finally {
                $redis->fechar();
            }
        } catch (Throwable) {
            return null;
        }
    }

    public static function apagar(int $loja, int $fila, string $sessao): void
    {
        if (!RedisConexao::configurado()) {
            return;
        }
        try {
            $redis = RedisConexao::conectar(0.2);
            try {
                $redis->comando('DEL', self::chave($loja, $fila, $sessao));
            } finally {
                $redis->fechar();
            }
        } catch (Throwable) {
            // A referência expira automaticamente.
        }
    }
}
