<?php

declare(strict_types=1);

namespace Cardapim\Services\Pedidos;

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaOficialApi;
use Cardapim\Modules\Integracoes\ProvedorWhatsApp;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Gerencia\Integracoes\BaseIntegracao;
use Cardapim\Shared\Numero;
use Cardapim\Services\WhatsApp\FilaWhatsApp;
use Cardapim\Services\WhatsApp\WhatsAppOficial;
use PDO;
use PDOException;
use Throwable;

/**
 * Avisos do pedido para o cliente pelo WhatsApp DO RESTAURANTE (o conectado em Gerencia > Integracoes > WhatsApp).
 *
 * Transactional Outbox: enfileirar() grava o aviso na MESMA transacao da mudanca do pedido (nunca derruba a acao).
 * O envio acontece depois da resposta (o caixa nao espera o WhatsApp), com novas tentativas (1, 3, 10, 30 min) e sem
 * repetir (UNIQUE pedido + evento). Aviso de uma etapa que o pedido ja passou nao e enviado (ex.: "pronto" depois de entregue).
 */
final class AvisosWhatsApp
{
    /** evento => [rotulo na tela do gerente, explicacao] */
    public const EVENTOS = [
        'recebido' => ['Pedido recebido', 'Confirma o pedido e manda o link para acompanhar.'],
        'agendado' => ['Agendamento confirmado', 'Informa que a encomenda foi aceita e a data combinada.'],
        'em_preparo' => ['Em preparo', 'Avisa que a cozinha começou a preparar.'],
        'pronto' => ['Pronto', 'Avisa que ficou pronto (na retirada: que pode vir buscar).'],
        'saiu_entrega' => ['Saiu para entrega', 'Avisa quem vai levar, o valor a pagar e o link do mapa com a moto.'],
        'concluido' => ['Entregue ou retirado', 'Agradece depois da entrega.'],
        'cancelado' => ['Cancelado', 'Avisa o cancelamento e o motivo.'],
    ];

    private const ORDEM = ['aguardando_pagamento' => 0, 'recebido' => 1, 'agendado' => 1.5, 'em_preparo' => 2, 'pronto' => 3, 'saiu_entrega' => 4, 'concluido' => 5, 'cancelado' => 5];
    private const ESPERA_MINUTOS = [1, 3, 10, 30];
    private const MAX_TENTATIVAS = 5;
    private const RESERVA_ENVIO = 'Envio em andamento; resultado ainda não confirmado.';

    /** @var array<int,true> restaurantes com envio marcado para o fim desta requisicao */
    private static array $agendados = [];

    /** Eventos ligados no restaurante (sem configuracao = todos). @return list<string> */
    public static function ligados(PDO $db, int $idRestaurante): array
    {
        try {
            $q = $db->prepare('SELECT eventos FROM restaurante_avisos_whatsapp WHERE id_restaurante = ?');
            $q->execute([$idRestaurante]);
            $v = $q->fetchColumn();
        } catch (Throwable) {
            $v = false;
        }
        if ($v === false) {
            return array_keys(self::EVENTOS);
        }
        return array_values(array_intersect(array_keys(self::EVENTOS), explode(',', (string) $v)));
    }

    /** @param list<string> $eventos */
    public static function salvarLigados(PDO $db, int $idRestaurante, array $eventos): void
    {
        $lista = implode(',', array_values(array_intersect(array_keys(self::EVENTOS), $eventos)));
        $agora = date('Y-m-d H:i:s');
        $u = $db->prepare('UPDATE restaurante_avisos_whatsapp SET eventos = ?, atualizado_em = ? WHERE id_restaurante = ?');
        $u->execute([$lista, $agora, $idRestaurante]);
        $existe = $db->prepare('SELECT 1 FROM restaurante_avisos_whatsapp WHERE id_restaurante = ?');
        $existe->execute([$idRestaurante]);
        if ($existe->fetchColumn() === false) {
            $db->prepare('INSERT INTO restaurante_avisos_whatsapp (id_restaurante, eventos, atualizado_em) VALUES (?, ?, ?)')->execute([$idRestaurante, $lista, $agora]);
        }
    }

    /**
     * Grava o aviso na fila (chamar DENTRO da transacao que muda o pedido). Nunca lanca erro.
     * So para pedidos do cardapio com WhatsApp do cliente, evento ligado e WhatsApp do restaurante configurado.
     */
    public static function enfileirar(PDO $db, int $idRestaurante, int $idPedido, string $evento): bool
    {
        if (!isset(self::EVENTOS[$evento])) {
            return false;
        }
        try {
            $nd = \Cardapim\Services\Pedidos\NumeroDoDia::sql($db, 'p');
            $q = $db->prepare("SELECT p.id, $nd AS numero, p.tipo, p.status, p.cliente_nome, p.cliente_whatsapp, p.forma_pagamento, p.pagamento_status,
                    p.total, p.troco_para, p.motivo_cancelamento, " . (\Cardapim\Shared\Esquema::tem($db, 'agendamentos') ? 'p.agendado_para' : 'NULL AS agendado_para') . ", r.nome AS restaurante_nome, r.slug AS restaurante_slug, u.nome AS entregador_nome
                FROM pedidos p JOIN restaurantes r ON r.id = p.id_restaurante LEFT JOIN `user` u ON u.id = p.id_entregador
                WHERE p.id = ? AND p.id_restaurante = ?");
            $q->execute([$idPedido, $idRestaurante]);
            $p = $q->fetch(PDO::FETCH_ASSOC);
            if ($p === false || preg_match('/\A[0-9]{10,11}\z/', (string) $p['cliente_whatsapp']) !== 1) {
                return false;
            }
            if (!in_array($evento, self::ligados($db, $idRestaurante), true)) {
                return false;
            }
            // Cancelamento de pedido que nunca foi confirmado (Pix nao pago): o cliente ja viu na tela.
            if ($evento === 'cancelado') {
                $r = $db->prepare("SELECT 1 FROM pedido_eventos WHERE id_pedido = ? AND id_restaurante = ? AND status IN ('recebido', 'agendado') LIMIT 1");
                $r->execute([$idPedido, $idRestaurante]);
                if ($r->fetchColumn() === false) {
                    return false;
                }
            }
            if ((new IntegracaoRepository($db))->whatsapps($idRestaurante) === []) {
                return false;
            }
            $link = BaseIntegracao::urlPublica('/' . $p['restaurante_slug'] . '/pedido/' . (int) $p['id']);
            $agora = date('Y-m-d H:i:s');
            try {
                $db->prepare('INSERT INTO pedido_avisos (id_restaurante, id_pedido, evento, mensagem, status, tentativas, proxima_tentativa_em, criado_em) VALUES (?, ?, ?, ?, ?, 0, ?, ?)')
                    ->execute([$idRestaurante, $idPedido, $evento, self::mensagem($p, $evento, $link), 'pendente', $agora, $agora]);
            } catch (PDOException) {
                return false; // ja existe (mesmo pedido + evento): nao repete
            }
            self::agendarEnvio($idRestaurante);
            return true;
        } catch (Throwable $erro) {
            error_log('[Cardapim] Aviso de WhatsApp nao enfileirado: ' . get_class($erro));
            return false;
        }
    }

    /**
     * Texto do aviso (sem emoji; *negrito* do WhatsApp).
     * @param array<string,mixed> $p pedido com restaurante_nome, cliente_nome, numero, tipo, forma_pagamento...
     */
    public static function mensagem(array $p, string $evento, string $link): string
    {
        $loja = '*' . trim((string) $p['restaurante_nome']) . '*';
        $n = '*#' . \Cardapim\Services\Pedidos\NumeroDoDia::de($p) . '*';
        $nome = trim(explode(' ', trim((string) ($p['cliente_nome'] ?? '')))[0] ?? '');
        $retirada = ($p['tipo'] ?? '') === 'retirada';
        switch ($evento) {
            case 'recebido':
                if (!empty($p['agendado_para'])) {
                    return $loja . "\nRecebemos sua solicitação de agendamento " . $n . '. Aguarde nosso aceite. Acompanhe: ' . $link;
                }
                return $loja . "\n" . ($nome !== '' ? 'Olá, ' . $nome . '! ' : '') . 'Recebemos seu pedido ' . $n . '. Vamos avisar por aqui a cada etapa.'
                    . "\n\nAcompanhe: " . $link;
            case 'agendado':
                return $loja . "\nSua encomenda " . $n . ' foi confirmada para ' . date('d/m/Y H:i', (int) strtotime((string) $p['agendado_para'])) . '. Acompanhe: ' . $link;
            case 'em_preparo':
                return $loja . "\nSeu pedido " . $n . ' já está sendo preparado.';
            case 'pronto':
                return $loja . "\n" . ($retirada
                    ? 'Seu pedido ' . $n . ' está pronto. Pode vir retirar!'
                    : 'Seu pedido ' . $n . ' está pronto e já vai sair para entrega.');
            case 'saiu_entrega':
                $quem = trim(explode(' ', trim((string) ($p['entregador_nome'] ?? '')))[0] ?? '');
                $texto = $loja . "\nSeu pedido " . $n . ' saiu para entrega' . ($quem !== '' ? ' com ' . $quem : '') . '.';
                if (($p['pagamento_status'] ?? '') !== 'pago' && ($p['forma_pagamento'] ?? '') !== 'pix_online') {
                    $forma = ['dinheiro' => 'dinheiro', 'debito' => 'cartão de débito', 'credito' => 'cartão de crédito', 'pix_entrega' => 'Pix'][(string) $p['forma_pagamento']] ?? '';
                    $troco = ($p['forma_pagamento'] ?? '') === 'dinheiro' && !empty($p['troco_para']) ? ', troco para ' . Numero::reais((string) $p['troco_para']) : '';
                    $texto .= "\nPagamento na entrega: " . Numero::reais((string) $p['total']) . ($forma !== '' ? ' (' . $forma . $troco . ')' : '') . '.';
                }
                return $texto . "\n\nVeja a moto chegando no mapa: " . $link;
            case 'concluido':
                return $loja . "\n" . ($retirada ? 'Pedido ' . $n . ' retirado.' : 'Pedido ' . $n . ' entregue.') . ' Bom apetite e obrigado pela preferência!';
            case 'cancelado':
                $motivo = trim(preg_replace('/\ACancelado pelo restaurante:\s*/u', '', (string) ($p['motivo_cancelamento'] ?? '')) ?? '');
                return $loja . "\nSeu pedido " . $n . ' foi cancelado.' . ($motivo !== '' ? "\nMotivo: " . $motivo : '')
                    . "\n\nSe tiver alguma dúvida, é só responder esta mensagem.";
        }
        return $loja . "\nSeu pedido " . $n . ' foi atualizado: ' . $link;
    }

    /** Por qual numero saem os avisos quando a loja tem os dois (padrao: QR Code, sem custo por mensagem). */
    public static function canal(PDO $db, int $loja): string
    {
        $q = $db->prepare('SELECT canal FROM restaurante_avisos_whatsapp WHERE id_restaurante = ?');
        $q->execute([$loja]);
        $canal = $q->fetchColumn();
        return is_string($canal) && isset(IntegracaoRepository::WHATSAPPS[$canal]) ? $canal : 'whatsapp';
    }

    public static function salvarCanal(PDO $db, int $loja, string $canal): void
    {
        if (isset(IntegracaoRepository::WHATSAPPS[$canal])) {
            $db->prepare('UPDATE restaurante_avisos_whatsapp SET canal = ? WHERE id_restaurante = ?')->execute([$canal, $loja]);
        }
    }

    /** Pedido fechado com o bot: o aviso segue na mesma conversa. @param array<string,mixed> $emUso */
    private static function canalDaConversa(PDO $db, int $loja, string $telefone, array $emUso): ?string
    {
        $q = $db->prepare('SELECT canal FROM bot_conversas WHERE id_restaurante = ? AND telefone IN (?, ?) ORDER BY ultima_em DESC LIMIT 1');
        $q->execute([$loja, '55' . $telefone, (string) WhatsAppOficial::contato('55' . $telefone)]);
        $canal = $q->fetchColumn();
        return is_string($canal) && isset($emUso[$canal]) ? $canal : null;
    }

    /** Envia a fila do restaurante no fim da requisicao, depois de entregar a resposta (nao atrasa a tela). */
    public static function agendarEnvio(int $idRestaurante): void
    {
        if (FilaWhatsApp::vivo($idRestaurante) || isset(self::$agendados[$idRestaurante])) {
            return;
        }
        $primeiro = self::$agendados === [];
        self::$agendados[$idRestaurante] = true;
        if (!$primeiro) {
            return;
        }
        register_shutdown_function(static function (): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // libera a sessao para as proximas telas enquanto o WhatsApp responde
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $db = Database::connect();
                foreach (array_keys(self::$agendados) as $id) {
                    self::enviarPendentes($db, $id);
                }
            } catch (Throwable $erro) {
                error_log('[Cardapim] Envio de avisos de WhatsApp falhou: ' . get_class($erro));
            }
        });
    }

    /** Envia os avisos vencidos do restaurante. @return int quantos foram enviados */
    public static function enviarPendentes(PDO $db, int $idRestaurante, int $limite = 5, ?ProvedorWhatsApp $api = null): int
    {
        if ($api === null && PHP_SAPI !== 'cli' && FilaWhatsApp::vivo($idRestaurante)) {
            return 0;
        }
        return FilaWhatsApp::exclusivo($db, $idRestaurante, static fn (): int => self::enviarLote($db, $idRestaurante, $limite, $api));
    }

    private static function enviarLote(PDO $db, int $idRestaurante, int $limite, ?ProvedorWhatsApp $api): int
    {
        $agora = date('Y-m-d H:i:s');
        $q = $db->prepare("SELECT a.id, a.evento, a.mensagem, a.tentativas, a.ultimo_erro, p.cliente_whatsapp, p.origem, p.status AS pedido_status
            FROM pedido_avisos a JOIN pedidos p ON p.id = a.id_pedido AND p.id_restaurante = a.id_restaurante
            WHERE a.id_restaurante = ? AND a.status = 'pendente' AND a.proxima_tentativa_em <= ? ORDER BY a.id LIMIT " . max(1, min(20, $limite)));
        $q->execute([$idRestaurante, $agora]);
        $fila = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($fila === []) {
            return 0;
        }
        $repo = new IntegracaoRepository($db);
        $emUso = $repo->whatsapps($idRestaurante);
        $padrao = self::canal($db, $idRestaurante);
        $enviados = 0;
        foreach ($fila as $a) {
            if (($a['ultimo_erro'] ?? null) === self::RESERVA_ENVIO) {
                self::fechar($db, (int) $a['id'], 'falhou', 'Envio interrompido; resultado incerto. Não repetido automaticamente.');
                continue;
            }
            $tentativa = (int) $a['tentativas'] + 1;
            $espera = self::ESPERA_MINUTOS[min($tentativa - 1, count(self::ESPERA_MINUTOS) - 1)];
            // Reserva o aviso (duas telas ao mesmo tempo nao mandam duas vezes).
            $reserva = $db->prepare("UPDATE pedido_avisos SET tentativas = ?, proxima_tentativa_em = ? WHERE id = ? AND status = 'pendente' AND tentativas = ? AND proxima_tentativa_em <= ?");
            $reserva->execute([$tentativa, date('Y-m-d H:i:s', time() + $espera * 60), (int) $a['id'], (int) $a['tentativas'], date('Y-m-d H:i:s')]);
            if ($reserva->rowCount() !== 1) {
                continue;
            }
            $evento = (string) $a['evento'];
            $atual = self::ORDEM[(string) $a['pedido_status']] ?? 0;
            // "Recebido" leva o link de acompanhar: vale ate o pedido terminar. As outras etapas, so se ainda forem a atual.
            $passou = $evento === 'recebido' ? $atual >= 5 : ($evento !== 'cancelado' && $evento !== 'concluido' && $atual > self::ORDEM[$evento]);
            if ($passou) {
                self::fechar($db, (int) $a['id'], 'ignorado', 'O pedido já passou desta etapa.');
                continue;
            }
            $canal = ($a['origem'] === 'whatsapp' ? self::canalDaConversa($db, $idRestaurante, (string) $a['cliente_whatsapp'], $emUso) : null)
                ?? (isset($emUso[$padrao]) ? $padrao : (string) array_key_first($emUso));
            $integracao = $emUso[$canal] ?? null;
            $sessao = $integracao['dados']['sessao'] ?? null;
            $token = $integracao === null ? null : ($repo->credenciais($idRestaurante, $canal)['token'] ?? null);
            $envio = $api ?? WhatsAppProvedores::daIntegracao($integracao['dados'] ?? []);
            if ($integracao === null || !$envio->configurado() || $integracao['status'] !== 'conectado' || !is_string($sessao) || !is_string($token) || $token === ''
                || WhatsAppProvedores::legado($integracao['dados'])) {
                self::falhou($db, (int) $a['id'], $tentativa, 'O WhatsApp do restaurante está desconectado.');
                continue;
            }
            // Persiste a intenção antes da chamada externa. Uma queda não deve causar reenvio cego.
            $db->prepare("UPDATE pedido_avisos SET ultimo_erro = ? WHERE id = ?")->execute([self::RESERVA_ENVIO, (int) $a['id']]);
            try {
                if ($envio instanceof MetaOficialApi) {
                    WhatsAppOficial::enviarAviso($db, $idRestaurante, $envio, $sessao, $token, $a);
                } else {
                    $envio->enviarTexto($sessao, $token, '55' . $a['cliente_whatsapp'], (string) $a['mensagem']);
                }
                $db->prepare("UPDATE pedido_avisos SET status = 'enviado', enviado_em = ?, ultimo_erro = NULL WHERE id = ?")->execute([date('Y-m-d H:i:s'), (int) $a['id']]);
                $enviados++;
            } catch (IntegracaoErro $erro) {
                if ($erro->destinoInvalido() || $erro->envioIncerto()) {
                    self::fechar($db, (int) $a['id'], 'falhou', $erro->getMessage());
                } else {
                    self::falhou($db, (int) $a['id'], $tentativa, $erro->getMessage());
                }
            } catch (Throwable $erro) {
                self::fechar($db, (int) $a['id'], 'falhou', 'Falha inesperada; resultado do envio incerto. Não repetido automaticamente.');
                error_log('[Cardapim] Aviso de WhatsApp: ' . get_class($erro));
            }
        }
        return $enviados;
    }

    /** Ultimos avisos do restaurante (tela do gerente). @return list<array<string,mixed>> */
    public static function recentes(PDO $db, int $idRestaurante, int $limite = 10): array
    {
        try {
            $nd = \Cardapim\Services\Pedidos\NumeroDoDia::sql($db, 'p');
            $q = $db->prepare('SELECT a.evento, a.status, a.tentativas, a.ultimo_erro, a.criado_em, a.enviado_em, ' . $nd . ' AS numero
                FROM pedido_avisos a JOIN pedidos p ON p.id = a.id_pedido AND p.id_restaurante = a.id_restaurante
                WHERE a.id_restaurante = ? ORDER BY a.id DESC LIMIT ' . max(1, min(50, $limite)));
            $q->execute([$idRestaurante]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
    }

    private static function falhou(PDO $db, int $id, int $tentativa, string $erro): void
    {
        if ($tentativa >= self::MAX_TENTATIVAS) {
            self::fechar($db, $id, 'falhou', $erro);
            return;
        }
        $db->prepare('UPDATE pedido_avisos SET ultimo_erro = ? WHERE id = ?')->execute([mb_substr($erro, 0, 255), $id]);
    }

    private static function fechar(PDO $db, int $id, string $status, string $motivo): void
    {
        $db->prepare('UPDATE pedido_avisos SET status = ?, ultimo_erro = ? WHERE id = ?')->execute([$status, mb_substr($motivo, 0, 255), $id]);
    }
}
