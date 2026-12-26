<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Core\RateLimiter;
use Cardapim\Modules\Integracoes\ConversaWhatsApp;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Modules\Restaurante\HorarioFuncionamento;
use Cardapim\Realtime\TempoReal;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\PerfilRepository;
use Cardapim\Services\Pedidos\PixPedido;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Http\MedidorApi;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Bot do WhatsApp das lojas: configuracao, recebimento (webhook) e fila (bin/whatsapp-bot.php).
 * Vem desligado: so responde com liberado (administracao) E ativo (loja). Com ele desligado, ou com qualquer erro ao
 * receber, tudo segue como antes (boas-vindas e avisos). O webhook so grava; quem fala com a IA e o worker.
 */
final class BotWhatsApp
{
    public const SLOTS = 2;
    /** Minutos sem o bot quando alguem da loja responde ou o cliente pede uma pessoa. */
    public const PAUSA_MINUTOS = 30;
    /** Espera minima, para juntar mensagens seguidas do mesmo cliente. */
    private const ESPERA_SEGUNDOS = 3;
    /** Tempo maximo para ver e responder a primeira mensagem (segundos => texto da tela da loja). O tempo varia dentro dele. */
    public const ESPERAS = [0 => 'Na hora', 30 => 'Até 30 segundos', 60 => 'Até 1 minuto', 120 => 'Até 2 minutos', 180 => 'Até 3 minutos'];
    /** Com a conversa em andamento a espera e menor: um pedido leva varias mensagens. */
    private const ESPERA_CONVERSANDO = 25;
    private const CONVERSANDO_MINUTOS = 10;
    private const RESERVA_SEGUNDOS = 150;
    /** Pergunta sem resposta ha mais tempo (servidor parado): responder atrasado atrapalha. */
    private const VALIDADE_MINUTOS = 10;
    /** Silencio que encerra a conversa: a proxima mensagem recebe o link de novo e a sacola recomeca. */
    private const NOVA_CONVERSA_HORAS = 6;
    private const MAX_POR_CONTATO_HORA = 30;
    private const MAX_POR_LOJA_DIA = 1500;
    public const DIAS_GUARDA = 90;
    /** Marca (coluna modelo) do aviso de loja fechada: sai um por periodo fechado. */
    private const FECHADO = 'fechado';
    /** Audio que nao foi (ou ainda nao foi) transcrito. */
    private const AUDIO = '[áudio]';
    private const AUDIO_SEGUNDOS = 120;
    private const AUDIO_BYTES = 3_000_000;
    private const AUDIOS_POR_HORA = 30;

    /** Onde o bot atende, quando a loja tem os dois numeros. */
    public const CANAIS = ['todos' => 'Nos dois números', 'whatsapp' => 'Só no WhatsApp por QR Code', 'whatsapp_oficial' => 'Só no WhatsApp oficial'];

    /** @return array{liberado:bool,ativo:bool,ouvir_audio:bool,canais:string,pausado_ate:?string,espera_max:int,nome:?string,informacoes:?string,ignorar:?string} */
    public static function config(PDO $db, int $loja): array
    {
        $r = false;
        if (Esquema::tem($db, 'bot_whatsapp')) {
            $q = $db->prepare('SELECT liberado, ativo, canais, pausado_ate, espera_max, nome, informacoes, ignorar' . (Esquema::tem($db, 'bot_audio') ? ', ouvir_audio' : ', 0 AS ouvir_audio') . ' FROM restaurante_bot WHERE id_restaurante = ?');
            $q->execute([$loja]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        }
        $r = $r === false ? [] : $r;
        return ['liberado' => (int) ($r['liberado'] ?? 0) === 1, 'ativo' => (int) ($r['ativo'] ?? 0) === 1, 'ouvir_audio' => (int) ($r['ouvir_audio'] ?? 1) === 1, 'canais' => $r['canais'] ?? 'todos', 'pausado_ate' => $r['pausado_ate'] ?? null,
            'espera_max' => (int) ($r['espera_max'] ?? 180),
            'nome' => $r['nome'] ?? null, 'informacoes' => $r['informacoes'] ?? null, 'ignorar' => $r['ignorar'] ?? null];
    }

    public static function ativo(PDO $db, int $loja): bool
    {
        $c = self::config($db, $loja);
        return $c['liberado'] && $c['ativo'];
    }

    /** @param array<string,mixed> $campos liberado, ativo, ouvir_audio, canais, pausado_ate, espera_max, nome, informacoes, ignorar */
    public static function salvar(PDO $db, int $loja, array $campos): void
    {
        $campos = array_intersect_key($campos, array_flip(['liberado', 'ativo', 'ouvir_audio', 'canais', 'pausado_ate', 'espera_max', 'nome', 'informacoes', 'ignorar']));
        $db->prepare('INSERT IGNORE INTO restaurante_bot (id_restaurante) VALUES (?)')->execute([$loja]);
        if ($campos !== []) {
            $db->prepare('UPDATE restaurante_bot SET ' . implode(' = ?, ', array_keys($campos)) . ' = ? WHERE id_restaurante = ?')
                ->execute([...array_values($campos), $loja]);
        }
    }

    /**
     * Mensagem que chegou (ou que a loja enviou pelo celular). true = o bot cuida dela e as boas-vindas nao saem.
     * @param array<string,mixed> $p payload do WAHA, ou da Meta ja convertido por MetaEvento (assinatura ja conferida)
     */
    public static function receber(PDO $db, int $loja, array $p, ?DateTimeImmutable $agora = null, string $canal = 'whatsapp'): bool
    {
        try {
            $agora ??= new DateTimeImmutable('now');
            $c = self::config($db, $loja);
            if (!$c['liberado'] || !$c['ativo'] || !in_array($c['canais'], ['todos', $canal], true) || ($c['pausado_ate'] !== null && $c['pausado_ate'] > $agora->format('Y-m-d H:i:s'))) {
                return false;
            }
            $id = is_string($p['id'] ?? null) ? $p['id'] : '';
            if (strlen($id) > 180 || preg_match('/\A(true|false)_([0-9]{6,24}@(?:c\.us|lid))_[A-Za-z0-9_.@-]+\z/D', $id, $m) !== 1
                || SaudacaoWhatsApp::instanteMensagem(['timestamp' => $p['timestamp'] ?? null], $agora) === null) {
                return false;
            }
            return $m[1] === 'true'
                ? self::daLoja($db, $loja, $canal, $m[2], $id, $p, $agora)
                : self::doCliente($db, $loja, $canal, $m[2], $id, $p, $agora, $c['ignorar'], $c['espera_max']);
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Bot: mensagem nao registrada (' . get_class($e) . ').');
            return false;
        }
    }

    /** @param array<string,mixed> $p */
    private static function doCliente(PDO $db, int $loja, string $canal, string $chat, string $id, array $p, DateTimeImmutable $agora, ?string $ignorar, int $esperaMax): bool
    {
        $telefone = self::telefone($chat, $p);
        if (self::ignorado($ignorar, $telefone) || self::numeroDaLoja($db, $loja, $telefone)) {
            return true;
        }
        $texto = self::texto($p);
        if ($texto === '') {
            return true; // reacao, enquete, mensagem apagada: nada a responder
        }
        $hora = $agora->format('Y-m-d H:i:s');
        $conversa = self::conversa($db, $loja, $canal, $chat, $telefone, $hora);
        $q = $db->prepare("INSERT IGNORE INTO bot_mensagens (id_restaurante, id_conversa, id_externo, autor, texto, criado_em) VALUES (?, ?, ?, 'cliente', ?, ?)");
        $q->execute([$loja, $conversa, $id, $texto, $hora]);
        if ($q->rowCount() === 1) {
            if ($texto === self::AUDIO && Esquema::tem($db, 'bot_audio')) {
                self::guardarAudio($db, (int) $db->lastInsertId(), $id, $p);
            }
            $db->prepare('UPDATE bot_conversas SET ultima_em = ?, processar_em = IF(pausado_ate > ?, NULL, ?) WHERE id = ? AND id_restaurante = ?')
                ->execute([$hora, $hora, self::quando($db, $conversa, $esperaMax, $agora), $conversa, $loja]);
        }
        return true;
    }

    /**
     * Quando ver e responder. Conta da primeira mensagem sem resposta: mensagens seguidas nao esticam a espera.
     * O tempo sai do id dessa mensagem, entao varia a cada conversa mas nao muda enquanto ela espera.
     */
    private static function quando(PDO $db, int $conversa, int $max, DateTimeImmutable $agora): string
    {
        $q = $db->prepare("SELECT id_externo, criado_em FROM bot_mensagens WHERE id_conversa = ? AND autor = 'cliente'
            AND id > (SELECT COALESCE(MAX(r.id), 0) FROM bot_mensagens r WHERE r.id_conversa = ? AND r.autor <> 'cliente') AND criado_em >= ? ORDER BY id LIMIT 1");
        // Mensagens antigas sem resposta (loja fechada) nao contam.
        $q->execute([$conversa, $conversa, $agora->modify('-' . self::VALIDADE_MINUTOS . ' minutes')->format('Y-m-d H:i:s')]);
        $primeira = $q->fetch(PDO::FETCH_ASSOC);
        $minimo = $agora->getTimestamp() + self::ESPERA_SEGUNDOS;
        if ($primeira === false) {
            return date('Y-m-d H:i:s', $minimo);
        }
        $desde = (int) strtotime($primeira['criado_em']);
        $q = $db->prepare("SELECT 1 FROM bot_mensagens WHERE id_conversa = ? AND autor = 'bot' AND criado_em >= ? LIMIT 1");
        $q->execute([$conversa, date('Y-m-d H:i:s', $desde - self::CONVERSANDO_MINUTOS * 60)]);
        return date('Y-m-d H:i:s', max($minimo, $desde + self::espera((string) $primeira['id_externo'], $max, $q->fetchColumn() !== false)));
    }

    /** Segundos de espera para esta mensagem: variavel, do minimo ate o maximo da loja (menor no meio da conversa). */
    public static function espera(string $idMensagem, int $max, bool $conversando): int
    {
        $max = min($max, $conversando ? self::ESPERA_CONVERSANDO : 180);
        $min = max(self::ESPERA_SEGUNDOS, intdiv($max, 6));
        return $max <= $min ? self::ESPERA_SEGUNDOS : $min + crc32($idMensagem) % ($max - $min + 1);
    }

    /**
     * Mensagem enviada pelo numero da loja. "api" = o proprio sistema. "app" = alguem no celular: o bot sai da conversa.
     * Resposta automatica do WhatsApp Business chega colada na do cliente (ate 4 s) e nao conta como pessoa.
     * @param array<string,mixed> $p
     */
    private static function daLoja(PDO $db, int $loja, string $canal, string $chat, string $id, array $p, DateTimeImmutable $agora): bool
    {
        if (($p['source'] ?? null) !== 'app') {
            return true;
        }
        $hora = $agora->format('Y-m-d H:i:s');
        $telefone = str_ends_with($chat, '@c.us') ? substr($chat, 0, -5) : null;
        $conversa = self::conversa($db, $loja, $canal, $chat, $telefone, $hora);
        $q = $db->prepare("SELECT MAX(criado_em) FROM bot_mensagens WHERE id_conversa = ? AND autor = 'cliente'");
        $q->execute([$conversa]);
        $ultima = $q->fetchColumn();
        if (is_string($ultima) && $agora->getTimestamp() - (int) strtotime($ultima) <= 4) {
            return true;
        }
        $db->prepare("INSERT IGNORE INTO bot_mensagens (id_restaurante, id_conversa, id_externo, autor, texto, criado_em) VALUES (?, ?, ?, 'loja', ?, ?)")
            ->execute([$loja, $conversa, $id, self::texto($p) ?: '[mensagem]', $hora]);
        self::pausarConversa($db, $loja, $conversa, 'Alguém da loja respondeu', $agora);
        return true;
    }

    public static function pausarConversa(PDO $db, int $loja, int $conversa, string $motivo, ?DateTimeImmutable $agora = null): void
    {
        $ate = ($agora ?? new DateTimeImmutable('now'))->modify('+' . self::PAUSA_MINUTOS . ' minutes')->format('Y-m-d H:i:s');
        $db->prepare('UPDATE bot_conversas SET pausado_ate = ?, motivo_pausa = ?, processar_em = NULL WHERE id = ? AND id_restaurante = ?')
            ->execute([$ate, mb_substr($motivo, 0, 160), $conversa, $loja]);
    }

    /** Conversa da loja com este contato neste numero da loja (cria na primeira vez). O mesmo numero pode vir como telefone ou como LID. */
    private static function conversa(PDO $db, int $loja, string $canal, string $chat, ?string $telefone, string $hora): int
    {
        $q = $db->prepare('SELECT id, telefone FROM bot_conversas WHERE id_restaurante = ? AND canal = ? AND (chat = ?' . ($telefone !== null ? ' OR telefone = ?' : '') . ') ORDER BY chat = ? DESC, id DESC LIMIT 1');
        $q->execute([$loja, $canal, $chat, ...($telefone !== null ? [$telefone] : []), $chat]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r !== false) {
            if ($r['telefone'] === null && $telefone !== null) {
                $db->prepare('UPDATE bot_conversas SET telefone = ? WHERE id = ?')->execute([$telefone, (int) $r['id']]);
            }
            return (int) $r['id'];
        }
        $db->prepare('INSERT IGNORE INTO bot_conversas (id_restaurante, canal, chat, telefone, ultima_em, criado_em) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$loja, $canal, $chat, $telefone, $hora, $hora]);
        $q = $db->prepare('SELECT id FROM bot_conversas WHERE id_restaurante = ? AND canal = ? AND chat = ?');
        $q->execute([$loja, $canal, $chat]);
        return (int) $q->fetchColumn();
    }

    /** Um numero da loja escrevendo para o outro: sem isto, os dois bots conversariam entre si. */
    private static function numeroDaLoja(PDO $db, int $loja, ?string $telefone): bool
    {
        $contato = $telefone === null ? null : WhatsAppOficial::contato($telefone);
        if ($contato === null) {
            return false;
        }
        foreach ((new IntegracaoRepository($db))->whatsapps($loja) as $i) {
            if (WhatsAppOficial::contato((string) ($i['dados']['numero'] ?? '')) === $contato) {
                return true;
            }
        }
        return false;
    }

    /** Numero real do contato, quando o evento traz (LID nao e telefone). @param array<string,mixed> $p */
    private static function telefone(string $chat, array $p): ?string
    {
        if (str_ends_with($chat, '@c.us')) {
            return substr($chat, 0, -5);
        }
        $e = EventoWaha::paraSaudacao(['event' => 'message', 'session' => 'x', 'payload' => ['from' => $chat] + $p]);
        $de = (string) ($e['from'] ?? '');
        return str_ends_with($de, '@c.us') ? substr($de, 0, -5) : null;
    }

    /** @param array<string,mixed> $p */
    private static function texto(array $p): string
    {
        $texto = trim(mb_substr(is_string($p['body'] ?? null) ? $p['body'] : '', 0, 2000));
        if (($p['hasMedia'] ?? false) !== true) {
            return $texto !== '' || !is_array($p['location'] ?? null) ? $texto : '[localização]';
        }
        $tipo = strtolower((string) ($p['media']['mimetype'] ?? '') . ' ' . implode(' ', array_keys((array) ($p['_data']['Message'] ?? []))));
        $marca = match (true) {
            str_contains($tipo, 'audio') => self::AUDIO,
            str_contains($tipo, 'sticker') => '[figurinha]',
            str_contains($tipo, 'image') => '[imagem]',
            str_contains($tipo, 'video') => '[vídeo]',
            default => '[documento]',
        };
        return trim($marca . ' ' . $texto);
    }

    /** So onde buscar o arquivo; o audio nunca e gravado aqui. Longo demais: nem transcreve. @param array<string,mixed> $p */
    private static function guardarAudio(PDO $db, int $mensagem, string $id, array $p): void
    {
        $m = (array) ($p['_data']['Message'] ?? $p['_data']['message'] ?? []);
        $segundos = (int) (((array) ($m['audioMessage'] ?? []))['seconds'] ?? 0);
        if ($segundos > self::AUDIO_SEGUNDOS) {
            return;
        }
        $ref = json_encode(array_filter(['id' => $id, 'url' => $p['media']['url'] ?? null, 'midia' => $p['media']['midia'] ?? null], 'is_string'), JSON_UNESCAPED_SLASHES);
        if (is_string($ref) && strlen($ref) <= 700) {
            $db->prepare('UPDATE bot_mensagens SET audio = ? WHERE id = ?')->execute([$ref, $mensagem]);
        }
    }

    /**
     * Transcreve assim que chega (o arquivo do WhatsApp por QR Code dura 3 minutos), sem esperar a hora de responder.
     * Uma tentativa por audio: se falhar, a mensagem continua "[áudio]" e o bot pede para escrever.
     */
    private static function transcrever(PDO $db, int $slot, ?IaConversa $ia, ?ConversaWhatsApp $api): void
    {
        if (!Esquema::tem($db, 'bot_audio')) {
            return;
        }
        $q = $db->prepare('SELECT m.id, m.audio, c.id AS conversa, c.id_restaurante, c.canal, c.chat, c.pausado_ate FROM bot_conversas c JOIN bot_mensagens m ON m.id_conversa = c.id AND m.audio IS NOT NULL AND m.criado_em >= ?
            WHERE c.processar_em IS NOT NULL AND MOD(c.id, ' . self::SLOTS . ') = ? ORDER BY m.id LIMIT 5');
        $q->execute([date('Y-m-d H:i:s', time() - self::VALIDADE_MINUTOS * 60), $slot]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $db->prepare('UPDATE bot_mensagens SET audio = NULL WHERE id = ?')->execute([(int) $m['id']]);
            $loja = (int) $m['id_restaurante'];
            $config = self::config($db, $loja);
            $audio = json_decode((string) $m['audio'], true);
            if (!$config['liberado'] || !$config['ativo'] || !$config['ouvir_audio'] || !is_array($audio) || self::pausada($m['pausado_ate'])
                || !RateLimiter::padrao(self::AUDIOS_POR_HORA, 3600)->permitir('bot-audio|' . $m['conversa'])) {
                continue;
            }
            MedidorApi::daLoja($loja);
            $repo = new IntegracaoRepository($db);
            $dados = $repo->buscar($loja, $m['canal'])['dados'];
            $sessao = (string) ($dados['sessao'] ?? '');
            $conexao = null;
            try {
                $conexao = $api ?? WhatsAppProvedores::daIntegracao($dados, (string) ($repo->credenciais($loja, $m['canal'])['token'] ?? ''));
                if (!$conexao instanceof ConversaWhatsApp) {
                    continue;
                }
                if (!CustosApi::liberada($db, 'audio', $loja)) {
                    throw new IntegracaoErro('Transcrição parada no painel de custos.');
                }
                $bytes = $conexao->baixarAudio($sessao, $m['chat'], $audio);
                $r = strlen($bytes) > self::AUDIO_BYTES ? ['texto' => '', 'segundos' => 0.0]
                    : ($ia ?? IaConversa::daPlataforma($db))->transcrever($bytes, self::vocabulario($db, $loja));
                unset($bytes);
                if ($r['texto'] !== '' && $r['segundos'] <= self::AUDIO_SEGUNDOS + 5) {
                    $db->prepare("UPDATE bot_mensagens SET texto = ?, modelo = 'audio' WHERE id = ?")->execute([BotAtendente::semCpf(mb_substr($r['texto'], 0, 2000)), (int) $m['id']]);
                }
            } catch (Throwable $e) {
                // Nunca registra o conteudo, so o motivo.
                error_log('[Deliveryzim] Bot loja ' . $loja . ': audio nao transcrito. ' . ($e instanceof IntegracaoErro ? $e->getMessage() : get_class($e)));
            }
            if ($conexao instanceof ConversaWhatsApp) {
                $conexao->apagarAudio($sessao, $audio);
            }
        }
    }

    /** Nomes do cardapio, para a transcricao acertar "calabresa", "catupiry" e os nomes da casa. */
    private static function vocabulario(PDO $db, int $loja): string
    {
        $q = $db->prepare('SELECT nome FROM produtos WHERE id_restaurante = ? AND ativo = 1 ORDER BY id LIMIT 60');
        $q->execute([$loja]);
        $nomes = '';
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) {
            if (mb_strlen($nomes . $n) > 450) {
                break;
            }
            $nomes .= ($nomes === '' ? '' : ', ') . $n;
        }
        return 'Pedido de delivery: entrega, retirada, troco, Pix, cartão, meia, borda. Cardápio: ' . $nomes . '.';
    }

    /** Contatos que o bot nao atende: compara os 8 ultimos digitos (com ou sem DDI e 9 extra). */
    public static function ignorado(?string $lista, ?string $telefone): bool
    {
        if ($lista === null || $telefone === null) {
            return false;
        }
        foreach (preg_split('/[\n,;]+/', $lista) ?: [] as $item) {
            $d = preg_replace('/\D+/', '', $item) ?? '';
            if (strlen($d) >= 8 && substr($d, -8) === substr($telefone, -8)) {
                return true;
            }
        }
        return false;
    }

    /* ---------- Fila ---------- */

    /** Conversas esperando resposta neste slot. Retorna quantas tratou. */
    public static function processarFila(PDO $db, int $slot, ?IaConversa $ia = null, ?ConversaWhatsApp $api = null, ?PixPedido $pix = null): int
    {
        if (!Esquema::tem($db, 'bot_whatsapp')) {
            return 0;
        }
        self::transcrever($db, $slot, $ia, $api);
        $q = $db->prepare('SELECT id, id_restaurante, processar_em FROM bot_conversas WHERE processar_em <= ? AND MOD(id, ' . self::SLOTS . ') = ? ORDER BY processar_em LIMIT 5');
        $q->execute([date('Y-m-d H:i:s'), $slot]);
        $total = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            // Reserva: se este processo cair, outra rodada tenta de novo depois do prazo.
            $reserva = date('Y-m-d H:i:s', time() + self::RESERVA_SEGUNDOS);
            $claim = $db->prepare('UPDATE bot_conversas SET processar_em = ? WHERE id = ? AND processar_em = ?');
            $claim->execute([$reserva, (int) $c['id'], $c['processar_em']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $total++;
            try {
                self::atender($db, (int) $c['id_restaurante'], (int) $c['id'], $ia, $api, $pix);
            } catch (Throwable $e) {
                error_log('[Deliveryzim] Bot loja ' . $c['id_restaurante'] . ': ' . get_class($e) . ' em ' . basename($e->getFile()) . ':' . $e->getLine());
            }
            // Chegou mensagem nova enquanto respondia: processar_em mudou e a conversa continua na fila.
            $db->prepare('UPDATE bot_conversas SET processar_em = NULL WHERE id = ? AND processar_em = ?')->execute([(int) $c['id'], $reserva]);
        }
        return $total;
    }

    private static function atender(PDO $db, int $loja, int $id, ?IaConversa $ia, ?ConversaWhatsApp $api, ?PixPedido $pix): void
    {
        MedidorApi::daLoja($loja);
        $config = self::config($db, $loja);
        $conversa = self::buscarConversa($db, $loja, $id);
        $perfil = (new PerfilRepository($db))->buscar($loja);
        if (!$config['liberado'] || !$config['ativo'] || $conversa === null || !in_array($config['canais'], ['todos', $conversa['canal']], true) || self::pausada($conversa['pausado_ate']) || self::pausada($config['pausado_ate'])
            || ($perfil['status_rest'] ?? '') !== 'ativo') {
            return;
        }
        $q = $db->prepare('SELECT id, id_externo, autor, texto, modelo, criado_em FROM bot_mensagens WHERE id_conversa = ? AND id_restaurante = ? AND criado_em >= ? ORDER BY id DESC LIMIT 20');
        // So a conversa do dia. Logo depois da meia-noite entram as ultimas 2 horas, para nao cortar um pedido no meio.
        $q->execute([$id, $loja, min(date('Y-m-d 00:00:00'), date('Y-m-d H:i:s', time() - 2 * 3600))]);
        $historico = array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
        $ultima = end($historico);
        if ($ultima === false || $ultima['autor'] !== 'cliente' || time() - (int) strtotime($ultima['criado_em']) > self::VALIDADE_MINUTOS * 60
            || !self::dentroDoLimite($db, $loja, $id)) {
            return;
        }
        $repo = new IntegracaoRepository($db);
        $integracao = $repo->buscar($loja, $conversa['canal']);
        $sessao = $integracao['dados']['sessao'] ?? null;
        $token = $repo->credenciais($loja, $conversa['canal'])['token'] ?? null;
        if (!in_array($integracao['status'], ['conectado', 'erro'], true) || !is_string($sessao) || !is_string($token) || WhatsAppProvedores::legado($integracao['dados'])) {
            return;
        }
        $api ??= WhatsAppProvedores::daIntegracao($integracao['dados'], $token);
        if (!$api instanceof ConversaWhatsApp) {
            return;
        }
        $telefone = $conversa['telefone'];
        if ($telefone === null && ($telefone = $api->numeroDoLid($sessao, $conversa['chat'])) !== null) {
            $db->prepare('UPDATE bot_conversas SET telefone = ? WHERE id = ?')->execute([$telefone, $id]);
            if (self::ignorado($config['ignorar'], $telefone)) {
                return;
            }
        }

        // So a conversa atual: depois de um silencio longo ou do aviso de loja fechada, comeca outra (com o link e a sacola vazia).
        $atual = [];
        foreach ($historico as $i => $m) {
            if ($i > 0 && ($historico[$i - 1]['modelo'] === self::FECHADO || strtotime($m['criado_em']) - strtotime($historico[$i - 1]['criado_em']) > self::NOVA_CONVERSA_HORAS * 3600)) {
                $atual = [];
            }
            $atual[] = $m;
        }
        $primeira = array_diff(array_column($atual, 'autor'), ['cliente']) === [];
        $sacola = $primeira ? [] : (json_decode((string) $conversa['sacola'], true) ?: []);
        $fechamento = $primeira ? null : json_decode((string) $conversa['fechamento'], true);
        $bot = new BotAtendente($db, $perfil, $config, $telefone, $ia, $pix);
        // Loja fechada: um aviso so e silencio ate abrir (a mensagem fica sem visualizar para a equipe).
        $fechada = self::avisoFechada($db, $loja, $id, $perfil, $bot);
        if ($fechada === '') {
            return;
        }
        // Visualiza agora, depois da espera, so o que ainda nao foi respondido.
        $novas = [];
        foreach (array_reverse($atual) as $m) {
            if ($m['autor'] !== 'cliente') {
                break;
            }
            $novas[] = $m['id_externo'];
        }
        $semOuvir = array_filter(array_slice($atual, -count($novas)), static fn (array $m): bool => $m['texto'] !== self::AUDIO) === [];
        $api->visto($sessao, $conversa['chat'], $novas);
        $destino = $conversa['chat'];
        $destino = str_ends_with($destino, '@lid') ? $destino : substr($destino, 0, -5);

        if ($fechada !== null) {
            $r = ['texto' => $fechada, 'sacola' => [], 'fechamento' => null, 'pedido' => null, 'pausar' => null, 'duvida' => null, 'modelo' => self::FECHADO, 'entrada' => 0, 'saida' => 0];
        } elseif ($semOuvir) {
            $r = ['texto' => 'Não consegui entender o seu áudio. Pode escrever para mim, por favor?' . ($primeira ? "\n\nSe preferir, peça pelo cardápio:\n" . $bot->linkCardapio() : ''),
                'sacola' => $sacola, 'fechamento' => $fechamento, 'pedido' => null, 'pausar' => null, 'duvida' => null, 'modelo' => null, 'entrada' => 0, 'saida' => 0];
        } elseif ($primeira && array_filter($atual, static fn (array $m): bool => !BotAtendente::cumprimento($m['texto'])) === []) {
            $r = ['texto' => $bot->saudacao(), 'sacola' => [], 'fechamento' => null, 'pedido' => null, 'pausar' => null, 'duvida' => null, 'modelo' => null, 'entrada' => 0, 'saida' => 0];
        } else {
            $api->digitando($sessao, $conversa['chat'], true);
            try {
                $r = $bot->responder($atual, $sacola, $fechamento);
                if ($primeira && $r['fechamento'] === null && !str_contains($r['texto'], $bot->linkCardapio())) {
                    $r['texto'] .= "\n\nSe preferir ver tudo com fotos, o cardápio está aqui:\n" . $bot->linkCardapio();
                }
            } catch (IntegracaoErro) {
                // IA fora do ar: o cliente nunca fica sem caminho.
                $r = ['texto' => ($sacola === [] ? "Não consegui responder agora, mas você pode fazer o pedido pelo nosso cardápio:\n" . $bot->linkCardapio()
                        : "Não consegui responder agora, mas sua sacola já está pronta neste link, é só conferir e finalizar:\n" . $bot->linkSacola($sacola)) . "\n\nJá avisei a equipe, que continua por aqui assim que puder.",
                    'sacola' => $sacola, 'fechamento' => null, 'pedido' => null, 'pausar' => 'A IA não respondeu', 'duvida' => null, 'modelo' => null, 'entrada' => 0, 'saida' => 0];
            }
        }
        // CPF informado para o Pix ja foi usado: nao fica guardado na conversa.
        foreach ($atual as $m) {
            if ($m['autor'] === 'cliente' && ($limpo = BotAtendente::semCpf($m['texto'])) !== $m['texto']) {
                $db->prepare('UPDATE bot_mensagens SET texto = ? WHERE id = ? AND id_restaurante = ?')->execute([$limpo, (int) $m['id'], $loja]);
            }
        }
        // Enquanto a IA pensava, alguem da loja pode ter respondido ou desligado o bot.
        $agora = self::buscarConversa($db, $loja, $id);
        // Pedido criado: a confirmacao sai de qualquer jeito.
        if ($r['pedido'] === null && ($agora === null || self::pausada($agora['pausado_ate']) || !self::ativo($db, $loja))) {
            $api->digitando($sessao, $conversa['chat'], false);
            return;
        }
        // Grava antes de enviar: se o envio ficar incerto, a mesma resposta nao sai duas vezes.
        $db->prepare("INSERT INTO bot_mensagens (id_restaurante, id_conversa, id_externo, autor, texto, duvida, modelo, tokens_entrada, tokens_saida, criado_em)
            VALUES (?, ?, ?, 'bot', ?, ?, ?, ?, ?, ?)")
            ->execute([$loja, $id, 'bot_' . bin2hex(random_bytes(12)), $r['texto'], $r['duvida'], $r['modelo'], $r['entrada'], $r['saida'], date('Y-m-d H:i:s')]);
        $db->prepare('UPDATE bot_conversas SET sacola = ?, fechamento = ? WHERE id = ?')->execute([$r['sacola'] === [] ? null : json_encode($r['sacola'], JSON_UNESCAPED_UNICODE),
            $r['fechamento'] === null ? null : json_encode($r['fechamento'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $id]);
        \Cardapim\Shared\Http\RegistroEnvios::motivo('bot', null, $telefone);
        try {
            $api->enviarTexto($sessao, $token, $destino, $r['texto']);
        } catch (IntegracaoErro $e) {
            error_log('[Deliveryzim] Bot loja ' . $loja . ': envio nao confirmado.');
            $r['pausar'] ??= 'Uma resposta do bot pode não ter chegado';
        }
        // QR Code e codigo Pix, cada um na sua mensagem. Sem a imagem o codigo resolve; sem o codigo, a equipe assume.
        foreach ($r['anexos'] ?? [] as $anexo) {
            try {
                $anexo['tipo'] === 'imagem' ? $api->enviarImagem($sessao, $token, $destino, $anexo['dados'], $anexo['texto']) : $api->enviarTexto($sessao, $token, $destino, $anexo['texto']);
            } catch (IntegracaoErro $e) {
                error_log('[Deliveryzim] Bot loja ' . $loja . ': ' . $anexo['tipo'] . ' do Pix nao confirmado.');
                if ($anexo['tipo'] === 'texto') {
                    $r['pausar'] ??= 'O código Pix pode não ter chegado ao cliente';
                }
            }
        }
        $api->digitando($sessao, $conversa['chat'], false);
        if ($r['pausar'] !== null) {
            self::pausarConversa($db, $loja, $id, $r['pausar']);
            TempoReal::publicar($loja, 'pedidos', 'whatsapp.atendente');
        }
    }

    /** null = loja aberta (ou sem horario cadastrado); '' = fechada e ja avisada neste periodo; texto = aviso a enviar. @param array<string,mixed> $perfil */
    private static function avisoFechada(PDO $db, int $loja, int $conversa, array $perfil, BotAtendente $bot): ?string
    {
        $repo = new PerfilRepository($db);
        $sempre = (int) $perfil['sempre_aberto'] === 1;
        $turnos = $repo->horarios($loja);
        $fechamentos = $repo->fechamentos($loja);
        $agora = new DateTimeImmutable('now');
        // Mesma regra do cardapio online (CardapioPublico::informacoes).
        if ((!$sempre && $turnos === [] && !in_array($agora->format('Y-m-d'), $fechamentos, true))
            || HorarioFuncionamento::abertoEm($sempre, $turnos, $agora, $fechamentos)) {
            return null;
        }
        $q = $db->prepare('SELECT MAX(criado_em) FROM bot_mensagens WHERE id_conversa = ? AND id_restaurante = ? AND modelo = ?');
        $q->execute([$conversa, $loja, self::FECHADO]);
        $ultimo = $q->fetchColumn();
        if (is_string($ultimo)) {
            // Se a loja nao abriu desde o ultimo aviso, ainda e o mesmo periodo.
            $abriu = HorarioFuncionamento::proximaAbertura($sempre, $turnos, new DateTimeImmutable($ultimo), $fechamentos);
            if ($abriu === null || $abriu > $agora) {
                return '';
            }
        }
        return $bot->foraDoHorario(HorarioFuncionamento::proximaAbertura($sempre, $turnos, $agora, $fechamentos), $agora);
    }

    /** Trava contra conversa entre dois robos e uso fora do normal. */
    private static function dentroDoLimite(PDO $db, int $loja, int $conversa): bool
    {
        $q = $db->prepare("SELECT COUNT(*) FROM bot_mensagens WHERE id_conversa = ? AND autor = 'bot' AND criado_em >= ?");
        $q->execute([$conversa, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $q->fetchColumn() >= self::MAX_POR_CONTATO_HORA) {
            self::pausarConversa($db, $loja, $conversa, 'Mensagens demais em pouco tempo');
            return false;
        }
        $q = $db->prepare("SELECT COUNT(*) FROM bot_mensagens WHERE id_restaurante = ? AND autor = 'bot' AND criado_em >= ?");
        $q->execute([$loja, date('Y-m-d 00:00:00')]);
        return (int) $q->fetchColumn() < self::MAX_POR_LOJA_DIA;
    }

    private static function pausada(?string $ate): bool
    {
        return $ate !== null && $ate > date('Y-m-d H:i:s');
    }

    /** @return array{canal:string,chat:string,telefone:?string,sacola:?string,fechamento:?string,pausado_ate:?string}|null */
    private static function buscarConversa(PDO $db, int $loja, int $id): ?array
    {
        $q = $db->prepare('SELECT canal, chat, telefone, sacola, fechamento, pausado_ate FROM bot_conversas WHERE id = ? AND id_restaurante = ?');
        $q->execute([$id, $loja]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Conversas ficam 90 dias (Politica de Privacidade). As mensagens saem junto (ON DELETE CASCADE). */
    public static function limparAntigas(PDO $db): void
    {
        if (Esquema::tem($db, 'bot_whatsapp')) {
            $limite = date('Y-m-d H:i:s', time() - self::DIAS_GUARDA * 86400);
            $db->prepare('DELETE FROM bot_mensagens WHERE criado_em < ? LIMIT 5000')->execute([$limite]);
            $db->prepare('DELETE FROM bot_conversas WHERE ultima_em < ? LIMIT 1000')->execute([$limite]);
        }
    }

    /* ---------- Telas ---------- */

    /** @return array{esperando:list<array<string,mixed>>, duvidas:list<array<string,mixed>>, conversas:int, respostas:int} */
    public static function resumo(PDO $db, int $loja): array
    {
        $q = $db->prepare("SELECT id, canal, telefone, motivo_pausa, ultima_em FROM bot_conversas
            WHERE id_restaurante = ? AND pausado_ate > ? AND motivo_pausa <> 'Alguém da loja respondeu' ORDER BY ultima_em DESC LIMIT 20");
        $q->execute([$loja, date('Y-m-d H:i:s')]);
        $esperando = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $db->prepare('SELECT id, duvida, criado_em FROM bot_mensagens WHERE id_restaurante = ? AND duvida IS NOT NULL ORDER BY id DESC LIMIT 20');
        $q->execute([$loja]);
        $duvidas = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $db->prepare("SELECT COUNT(DISTINCT id_conversa) AS conversas, COUNT(*) AS respostas FROM bot_mensagens WHERE id_restaurante = ? AND autor = 'bot' AND criado_em >= ?");
        $q->execute([$loja, date('Y-m-d H:i:s', time() - 7 * 86400)]);
        $n = $q->fetch(PDO::FETCH_ASSOC);
        return ['esperando' => $esperando, 'duvidas' => $duvidas, 'conversas' => (int) $n['conversas'], 'respostas' => (int) $n['respostas']];
    }

    /** Lojas com WhatsApp conectado ou ja liberadas, com o uso do mes (painel da plataforma). @return list<array<string,mixed>> */
    public static function lojas(PDO $db): array
    {
        $q = $db->prepare("SELECT r.id, r.nome, r.slug, COALESCE(b.liberado, 0) AS liberado, COALESCE(b.ativo, 0) AS ativo, IF(i.conectado = 1, 'conectado', IF(i.conectado = 0, 'erro', 'desconectado')) AS whatsapp,
                COALESCE(m.respostas, 0) AS respostas, COALESCE(m.entrada, 0) AS entrada, COALESCE(m.saida, 0) AS saida
            FROM restaurantes r
            LEFT JOIN restaurante_bot b ON b.id_restaurante = r.id
            LEFT JOIN (SELECT id_restaurante, MAX(status = 'conectado') AS conectado FROM integracoes
                WHERE provedor IN ('whatsapp', 'whatsapp_oficial') AND status IN ('conectado', 'erro') GROUP BY id_restaurante) i ON i.id_restaurante = r.id
            LEFT JOIN (SELECT id_restaurante, COUNT(*) AS respostas, SUM(tokens_entrada) AS entrada, SUM(tokens_saida) AS saida
                FROM bot_mensagens WHERE autor = 'bot' AND criado_em >= ? GROUP BY id_restaurante) m ON m.id_restaurante = r.id
            WHERE r.status_rest = 'ativo' AND (b.liberado = 1 OR i.conectado IS NOT NULL)
            ORDER BY COALESCE(b.liberado, 0) DESC, r.nome LIMIT 500");
        $q->execute([date('Y-m-01 00:00:00')]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
