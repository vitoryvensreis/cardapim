<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaEvento;
use Cardapim\Modules\Integracoes\MetaOficialApi;
use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\MetaRestauranteRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Gerencia\Integracoes\BaseIntegracao;
use Cardapim\Services\Pedidos\NumeroDoDia;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Services\Plataforma\MetaRestaurantesConfig;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use Throwable;

/**
 * WhatsApp oficial (Meta) como canal da loja: liga nos avisos e no bot, recebe as mensagens, cuida da regra das
 * 24 horas e renova a autorizacao (docs/architecture/whatsapp-oficial.md).
 * Fica em integracoes (provedor whatsapp_oficial), separado do WhatsApp por QR Code (provedor whatsapp): a loja pode
 * usar os dois juntos, em numeros diferentes.
 */
final class WhatsAppOficial
{
    public const CANAL = 'whatsapp_oficial';

    /** Modelos dos avisos: evento => [texto, exemplos]. {{1}} loja, {{2}} numero do pedido, {{3}} link. Mudou o texto? Mude o PREFIXO. */
    public const MODELOS = [
        'recebido' => ['Olá! Aqui é da loja {{1}}. Recebemos o seu pedido {{2}}. Acompanhe cada etapa por este link: {{3}} . Para não receber avisos, responda PARAR.', []],
        'agendado' => ['Olá! Aqui é da loja {{1}}. Sua encomenda {{2}} foi confirmada para {{4}}. Acompanhe por este link: {{3}} . Se precisar, responda esta mensagem.', ['24/12/2026 19:00']],
        'em_preparo' => ['Olá! Aqui é da loja {{1}}. Seu pedido {{2}} já está sendo preparado. Acompanhe por este link: {{3}} . Se precisar, responda esta mensagem.', []],
        'pronto' => ['Olá! Aqui é da loja {{1}}. Seu pedido {{2}} está pronto. Veja os detalhes por este link: {{3}} . Se precisar, responda esta mensagem.', []],
        'saiu_entrega' => ['Olá! Aqui é da loja {{1}}. Seu pedido {{2}} saiu para entrega. Acompanhe no mapa por este link: {{3}} . Se precisar, responda esta mensagem.', []],
        'concluido' => ['Olá! Aqui é da loja {{1}}. Seu pedido {{2}} foi concluído. Veja os detalhes por este link: {{3}} . Se precisar, responda esta mensagem.', []],
        'cancelado' => ['Olá! Aqui é da loja {{1}}. Seu pedido {{2}} foi cancelado. Veja os detalhes por este link: {{3}} . Se tiver dúvida, responda esta mensagem.', []],
    ];
    private const PREFIXO = 'deliveryzim_v1_';

    /** Folga de 10 minutos para a mensagem nao chegar a Meta com a janela ja fechada. */
    private const JANELA_SEGUNDOS = 24 * 3600 - 600;
    private const RENOVAR_DIAS = 15;
    private const AVISAR_DIAS = 7;

    public const ALERTA_TOKEN = 'A autorização da Meta venceu ou foi retirada. Abra WhatsApp oficial e toque em "Conectar com a Meta" de novo.';
    public const ALERTA_REMOVIDO = 'O número foi desconectado na Meta ou no aplicativo WhatsApp Business. Abra WhatsApp oficial e conecte de novo.';

    /** A loja usa o canal oficial nos avisos e no bot? */
    public static function emUso(PDO $db, int $loja): bool
    {
        return (new IntegracaoRepository($db))->buscar($loja, self::CANAL)['status'] !== 'desconectado';
    }

    /** Liga o numero oficial ao bot, as boas-vindas e aos avisos. O WhatsApp por QR Code nao muda. @param array<string,mixed> $conta meta_restaurantes */
    public static function ligar(PDO $db, int $loja, array $conta, string $token): void
    {
        $agora = date('Y-m-d H:i:s');
        (new IntegracaoRepository($db))->salvar($loja, self::CANAL, [
            'status' => 'conectado',
            'credenciais' => ['token' => $token],
            'dados' => ['provedor' => WhatsAppProvedores::META, 'sessao' => WhatsAppProvedores::novaSessao($loja), 'phone_id' => (string) $conta['phone_id'],
                'numero' => preg_replace('/\D+/', '', (string) $conta['numero'])],
            'ultimo_erro' => null, 'conectado_em' => $agora, 'verificado_em' => $agora,
        ]);
    }

    public static function desligar(PDO $db, int $loja): bool
    {
        $usa = self::emUso($db, $loja);
        if ($usa) {
            (new IntegracaoRepository($db))->limpar($loja, self::CANAL);
        }
        return $usa;
    }

    /* ---------- Recebimento (webhook com assinatura ja conferida) ---------- */

    /** @param array<string,mixed> $entry item de "entry" */
    public static function receber(PDO $db, array $entry): void
    {
        if (!Esquema::tem($db, 'meta_oficial')) {
            return;
        }
        $contas = new MetaRestauranteRepository($db);
        foreach (MetaEvento::conta($entry) as $e) {
            $caiu = in_array($e['evento'], ['PARTNER_REMOVED', 'ACCOUNT_OFFBOARDED', 'ACCOUNT_DELETED'], true);
            if ($caiu || $e['evento'] === 'ACCOUNT_RECONNECTED') {
                foreach ($contas->conectadasNaWaba($e['waba']) as $loja) {
                    self::alertar($db, $loja, $caiu ? self::ALERTA_REMOVIDO : null);
                }
            }
        }
        $repo = new IntegracaoRepository($db);
        foreach ($contas->contasPorWaba((string) ($entry['id'] ?? '')) as $conta) {
            $loja = (int) $conta['id_restaurante'];
            $phone = (string) $conta['phone_id'];
            $dados = $repo->buscar($loja, self::CANAL)['dados'];
            if (!WhatsAppProvedores::oficial($dados) || ($dados['phone_id'] ?? null) !== $phone) {
                continue;
            }
            foreach (MetaEvento::avisosFalhos($entry, $phone) as $aviso) {
                $db->prepare("UPDATE pedido_avisos SET status = 'falhou', ultimo_erro = 'A Meta não conseguiu entregar esta mensagem.' WHERE id = ? AND id_restaurante = ? AND status = 'enviado'")
                    ->execute([$aviso, $loja]);
            }
            foreach (MetaEvento::mensagens($entry, $phone, (string) ($dados['sessao'] ?? '')) as $m) {
                if (!$m['payload']['fromMe']) {
                    self::abrirJanela($db, $loja, (string) $m['payload']['from'], $m['payload']['timestamp']);
                }
                if (SaidaWhatsApp::receber($db, $loja, ['sessao' => $m['session']] + $m['payload']) || BotWhatsApp::receber($db, $loja, $m['payload'], null, self::CANAL)) {
                    continue;
                }
                $evento = EventoWaha::paraSaudacao($m);
                if ($evento !== null) {
                    SaudacaoWhatsApp::receber($db, $evento);
                }
            }
        }
    }

    /* ---------- Regra das 24 horas ---------- */

    /** Mesmo contato com ou sem o nono digito: 55 + DDD + 8 ultimos. null = numero de fora do Brasil ou sem telefone. */
    public static function contato(string $telefone): ?string
    {
        $d = preg_replace('/\D+/', '', explode('@', $telefone)[0]) ?? '';
        return preg_match('/\A55([1-9][0-9])9?([0-9]{8})\z/', $d, $m) === 1 && !str_ends_with($telefone, '@lid') ? '55' . $m[1] . $m[2] : null;
    }

    public static function abrirJanela(PDO $db, int $loja, string $telefone, ?int $em): void
    {
        $contato = self::contato($telefone);
        if ($contato !== null) {
            $db->prepare('INSERT INTO meta_janelas (id_restaurante, contato, ultima_em) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ultima_em = GREATEST(ultima_em, VALUES(ultima_em))')
                ->execute([$loja, $contato, date('Y-m-d H:i:s', min($em ?? time(), time()))]);
        }
    }

    public static function janelaAberta(PDO $db, int $loja, string $telefone): bool
    {
        $q = $db->prepare('SELECT 1 FROM meta_janelas WHERE id_restaurante = ? AND contato = ? AND ultima_em > ?');
        $q->execute([$loja, (string) self::contato($telefone), date('Y-m-d H:i:s', time() - self::JANELA_SEGUNDOS)]);
        return $q->fetchColumn() !== false;
    }

    /** Aviso do pedido: texto da loja dentro das 24 horas; fora delas, o modelo aprovado. @param array<string,mixed> $aviso linha de pedido_avisos com cliente_whatsapp */
    public static function enviarAviso(PDO $db, int $loja, MetaOficialApi $api, string $sessao, string $token, array $aviso): void
    {
        $telefone = '55' . $aviso['cliente_whatsapp'];
        if (self::janelaAberta($db, $loja, $telefone)) {
            try {
                $api->enviarTexto($sessao, $token, $telefone, (string) $aviso['mensagem']);
                return;
            } catch (IntegracaoErro $e) {
                if ($e->getCode() !== IntegracaoErro::FORA_DA_JANELA) {
                    throw $e;
                }
            }
        }
        $evento = (string) $aviso['evento'];
        $q = $db->prepare('SELECT p.id, ' . NumeroDoDia::sql($db, 'p') . ' AS numero, ' . (Esquema::tem($db, 'agendamentos') ? 'p.agendado_para' : 'NULL AS agendado_para') . ', r.nome, r.slug
            FROM pedido_avisos a JOIN pedidos p ON p.id = a.id_pedido AND p.id_restaurante = a.id_restaurante JOIN restaurantes r ON r.id = p.id_restaurante
            WHERE a.id = ? AND a.id_restaurante = ?');
        $q->execute([(int) $aviso['id'], $loja]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if ($p === false || !isset(self::MODELOS[$evento])) {
            throw new IntegracaoErro('Pedido do aviso não encontrado.', IntegracaoErro::DESTINO_INVALIDO);
        }
        $valores = [trim(preg_replace('/\s+/u', ' ', (string) $p['nome']) ?? ''), '#' . NumeroDoDia::de($p), BaseIntegracao::urlPublica('/' . $p['slug'] . '/pedido/' . (int) $p['id'])];
        if ($evento === 'agendado') {
            $valores[] = date('d/m/Y H:i', (int) strtotime((string) $p['agendado_para']));
        }
        $api->enviarModelo($token, $telefone, self::PREFIXO . $evento, $valores, 'deliveryzim-aviso:' . (int) $aviso['id']);
    }

    /* ---------- Modelos dos avisos ---------- */

    /** Situacao de cada modelo na conta da loja (null = ainda nao criado). @return array<string,?string> evento => APPROVED, PENDING, REJECTED... */
    public static function modelos(MetaRestauranteApi $api, string $waba, string $token): array
    {
        $existentes = $api->situacaoModelos($waba, $token, self::PREFIXO);
        $r = [];
        foreach (array_keys(self::MODELOS) as $evento) {
            $r[$evento] = $existentes[self::PREFIXO . $evento] ?? null;
        }
        return $r;
    }

    /** Envia para a analise da Meta os modelos que faltam. Retorna quantos foram criados. */
    public static function criarModelos(MetaRestauranteApi $api, string $waba, string $token): int
    {
        $criados = 0;
        foreach (self::modelos($api, $waba, $token) as $evento => $situacao) {
            if ($situacao === null) {
                [$texto, $extras] = self::MODELOS[$evento];
                $api->criarModelo($waba, $token, self::PREFIXO . $evento, $texto, ['Pizzaria Modelo', '#25', BaseIntegracao::urlPublica('/pizzaria-modelo/pedido/25'), ...$extras]);
                $criados++;
            }
        }
        return $criados;
    }

    /* ---------- Autorizacao (chamado pelo vigia, a cada minuto) ---------- */

    /** Confere cada autorizacao uma vez por dia e renova 15 dias antes de vencer. Retorna quantas contas conferiu. */
    public static function manter(PDO $db, ?MetaRestauranteApi $api = null): int
    {
        if (!Esquema::tem($db, 'meta_oficial')) {
            return 0;
        }
        $db->prepare('DELETE FROM meta_janelas WHERE ultima_em < ? LIMIT 1000')->execute([date('Y-m-d H:i:s', time() - 2 * 86400)]);
        $contas = new MetaRestauranteRepository($db);
        $vencidas = $contas->paraConferir(3);
        if ($vencidas === []) {
            return 0;
        }
        $app = (new MetaRestaurantesConfig($db))->estado()['app_id'];
        $secret = (string) ((new MetaWebhookRepository($db))->buscar()['app_secret'] ?? '');
        $api ??= new MetaRestauranteApi();
        foreach ($vencidas as $conta) {
            $loja = (int) $conta['id_restaurante'];
            // Marca antes: sem resposta da Meta, tenta na proxima conferencia em vez de insistir a cada minuto.
            $contas->conferida($loja);
            try {
                self::conferir($db, $contas, $api, $conta, $app, $secret);
            } catch (IntegracaoErro) {
                // A Meta nao respondeu: a autorizacao atual continua valendo.
            } catch (Throwable $e) {
                error_log('[Deliveryzim] WhatsApp oficial, autorização da loja ' . $loja . ': ' . get_class($e));
            }
        }
        return count($vencidas);
    }

    /** @param array<string,mixed> $conta */
    private static function conferir(PDO $db, MetaRestauranteRepository $contas, MetaRestauranteApi $api, array $conta, string $app, string $secret): void
    {
        $loja = (int) $conta['id_restaurante'];
        $token = Cripto::decifrar((string) $conta['credenciais']);
        $s = $api->situacaoToken($app, $secret, $token);
        if (!$s['valido']) {
            self::alertar($db, $loja, self::ALERTA_TOKEN);
            return;
        }
        $expira = $s['expira'];
        if ($expira !== null && $expira < time() + self::RENOVAR_DIAS * 86400) {
            try {
                $novo = $api->renovar($app, $secret, $token);
                $s = $api->situacaoToken($app, $secret, $novo);
                // So troca quando a Meta deu mesmo mais prazo.
                if ($s['valido'] && ($s['expira'] === null || $s['expira'] > $expira + 86400) && $contas->trocarToken($conta, $novo)) {
                    $expira = $s['expira'];
                    if (self::emUso($db, $loja)) {
                        (new IntegracaoRepository($db))->salvar($loja, self::CANAL, ['credenciais' => ['token' => $novo]]);
                    }
                }
            } catch (IntegracaoErro) {
                // tenta de novo na proxima conferencia; perto do fim, a loja e avisada abaixo
            }
        }
        $contas->validade($loja, $expira);
        if ($expira !== null && $expira < time() + self::AVISAR_DIAS * 86400) {
            // Ainda funciona: avisa na tela sem parar o canal.
            $contas->alerta($loja, 'A autorização da Meta vence em ' . date('d/m/Y', $expira) . '. Toque em "Conectar com a Meta" para renovar.');
        } elseif ($conta['alerta'] !== self::ALERTA_REMOVIDO) {
            // Autorizacao valida nao prova que o numero voltou: esse alerta sai com o aviso da Meta ou ao conectar de novo.
            self::alertar($db, $loja, null);
        }
    }

    /** null = tudo certo de novo. O status "erro" para os avisos e mostra o alerta na visao geral da loja. */
    private static function alertar(PDO $db, int $loja, ?string $alerta): void
    {
        (new MetaRestauranteRepository($db))->alerta($loja, $alerta);
        if (self::emUso($db, $loja)) {
            (new IntegracaoRepository($db))->salvar($loja, self::CANAL, ['status' => $alerta === null ? 'conectado' : 'erro', 'ultimo_erro' => $alerta]);
        }
    }
}
