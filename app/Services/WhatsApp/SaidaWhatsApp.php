<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\ConversaWhatsApp;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\PerfilRepository;
use PDO;
use Throwable;

/**
 * Cliente que escreveu PARAR: nao recebe mais mensagem automatica desta loja (avisos, boas-vindas e bot), em nenhum
 * dos numeros dela. VOLTAR desfaz. A equipe continua podendo conversar com ele normalmente.
 */
final class SaidaWhatsApp
{
    private const PARAR = ['parar', 'pare', 'stop', 'sair', 'descadastrar', 'parar mensagens', 'parar avisos', 'parar de receber',
        'nao quero receber', 'nao quero receber mensagens', 'nao quero receber mais mensagens', 'nao quero mais receber mensagens'];
    private const VOLTAR = ['voltar', 'voltar a receber', 'voltar avisos'];

    /** So a mensagem inteira conta: "pode parar no portao" nao e pedido de saida. @return 'parar'|'voltar'|null */
    public static function comando(string $texto): ?string
    {
        $t = strtr(mb_strtolower($texto), ['ã' => 'a', 'á' => 'a', 'à' => 'a', 'é' => 'e', 'ê' => 'e']);
        $t = trim((string) preg_replace('/[^a-z]+/', ' ', $t));
        return in_array($t, self::PARAR, true) ? 'parar' : (in_array($t, self::VOLTAR, true) ? 'voltar' : null);
    }

    /**
     * Mensagem que chegou. true = tratada aqui: o cliente pediu para parar (ou ja tinha pedido) e nada automatico responde.
     * @param array<string,mixed> $p payload no formato do WAHA (assinatura ja conferida)
     */
    public static function receber(PDO $db, int $loja, array $p): bool
    {
        try {
            $e = EventoWaha::paraSaudacao(['event' => 'message', 'session' => 'x', 'payload' => $p]);
            $chat = is_string($p['from'] ?? null) ? $p['from'] : '';
            if ($e === null || ($p['fromMe'] ?? null) !== false || preg_match('/\A[0-9]{6,24}@(c\.us|lid)\z/', (string) $e['from']) !== 1) {
                return false;
            }
            $chaves = array_values(array_unique(array_filter([self::chave((string) $e['from']), self::chave($chat), self::telefoneDaConversa($db, $loja, $chat)])));
            $comando = self::comando(is_string($p['body'] ?? null) ? $p['body'] : '');
            $saiu = self::saiu($db, $loja, $chaves);
            if ($comando === 'parar') {
                $q = $db->prepare('INSERT IGNORE INTO whatsapp_saidas (id_restaurante, contato, criado_em) VALUES (?, ?, ?)');
                foreach ($chaves as $c) {
                    $q->execute([$loja, $c, date('Y-m-d H:i:s')]);
                }
                $db->prepare('UPDATE bot_conversas SET processar_em = NULL WHERE id_restaurante = ? AND chat = ?')->execute([$loja, $chat]);
                if (!$saiu) {
                    self::confirmar($loja, $chat, (string) ($p['sessao'] ?? ''), false);
                }
                return true;
            }
            if ($comando === 'voltar' && $saiu) {
                $db->prepare('DELETE FROM whatsapp_saidas WHERE id_restaurante = ? AND contato IN (' . implode(',', array_fill(0, count($chaves), '?')) . ')')->execute([$loja, ...$chaves]);
                self::confirmar($loja, $chat, (string) ($p['sessao'] ?? ''), true);
                return true;
            }
            return $saiu;
        } catch (Throwable $erro) {
            error_log('[Deliveryzim] WhatsApp, pedido de saida: ' . get_class($erro));
            return false;
        }
    }

    /** O cliente deste telefone (DDD + numero) pediu para nao receber? */
    public static function telefoneSaiu(PDO $db, int $loja, string $telefone): bool
    {
        return self::saiu($db, $loja, [(string) self::chave('55' . $telefone)]);
    }

    public static function total(PDO $db, int $loja): int
    {
        // Contato sem numero visivel pode ter duas linhas (o codigo e o telefone): conta o telefone.
        $q = $db->prepare("SELECT COUNT(*) FROM whatsapp_saidas WHERE id_restaurante = ? AND contato NOT LIKE '%@lid'");
        $q->execute([$loja]);
        return (int) $q->fetchColumn();
    }

    /** @param list<string> $chaves */
    private static function saiu(PDO $db, int $loja, array $chaves): bool
    {
        if ($chaves === []) {
            return false;
        }
        $q = $db->prepare('SELECT 1 FROM whatsapp_saidas WHERE id_restaurante = ? AND contato IN (' . implode(',', array_fill(0, count($chaves), '?')) . ') LIMIT 1');
        $q->execute([$loja, ...$chaves]);
        return $q->fetchColumn() !== false;
    }

    /** Telefone brasileiro vira a mesma chave com ou sem o nono digito; contato sem telefone fica com o proprio codigo. */
    private static function chave(string $chat): ?string
    {
        return str_ends_with($chat, '@lid') ? $chat : (WhatsAppOficial::contato($chat) ?? (preg_replace('/\D+/', '', $chat) ?: null));
    }

    private static function telefoneDaConversa(PDO $db, int $loja, string $chat): ?string
    {
        if (!str_ends_with($chat, '@lid')) {
            return null;
        }
        $q = $db->prepare('SELECT telefone FROM bot_conversas WHERE id_restaurante = ? AND chat = ? AND telefone IS NOT NULL LIMIT 1');
        $q->execute([$loja, $chat]);
        $telefone = $q->fetchColumn();
        return is_string($telefone) ? self::chave($telefone) : null;
    }

    /** Uma unica confirmacao, depois de responder ao webhook. */
    private static function confirmar(int $loja, string $chat, string $sessao, bool $voltou): void
    {
        if ($sessao === '' || PHP_SAPI === 'cli') {
            return;
        }
        register_shutdown_function(static function () use ($loja, $chat, $sessao, $voltou): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                self::enviarConfirmacao(Database::connect(), $loja, $chat, $sessao, $voltou);
            } catch (Throwable $e) {
                error_log('[Deliveryzim] WhatsApp, confirmacao de saida: ' . get_class($e));
            }
        });
    }

    public static function enviarConfirmacao(PDO $db, int $loja, string $chat, string $sessao, bool $voltou, ?ConversaWhatsApp $api = null): void
    {
        $repo = new IntegracaoRepository($db);
        $dono = $repo->donoDaSessaoWhatsApp($sessao);
        if ($dono === null || $dono['id'] !== $loja) {
            return;
        }
        $token = (string) ($repo->credenciais($loja, $dono['canal'])['token'] ?? '');
        $api ??= WhatsAppProvedores::daIntegracao($repo->buscar($loja, $dono['canal'])['dados'], $token);
        if (str_ends_with($chat, '@lid') && $api instanceof ConversaWhatsApp && ($numero = $api->numeroDoLid($sessao, $chat)) !== null) {
            // Os avisos do pedido saem pelo telefone: a saida precisa valer para ele tambem.
            $db->prepare($voltou ? 'DELETE FROM whatsapp_saidas WHERE id_restaurante = ? AND contato = ?'
                : 'INSERT IGNORE INTO whatsapp_saidas (id_restaurante, contato, criado_em) VALUES (?, ?, NOW())')->execute([$loja, (string) self::chave($numero)]);
        }
        $nome = (string) ((new PerfilRepository($db))->buscar($loja)['nome'] ?? 'loja');
        \Cardapim\Shared\Http\RegistroEnvios::motivo('saida', null, $numero ?? null);
        $api->enviarTexto($sessao, $token, str_ends_with($chat, '@lid') ? $chat : substr($chat, 0, -5), $voltou
            ? 'Pronto! Você voltou a receber as mensagens de *' . $nome . '*.'
            : 'Pronto! Você não vai mais receber mensagens automáticas de *' . $nome . '*. Se mudar de ideia, escreva VOLTAR.');
    }
}
