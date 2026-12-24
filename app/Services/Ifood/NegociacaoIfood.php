<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\PedidoRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Pedido do cliente no iFood depois da compra (plataforma de negociacao do iFood):
 * cancelar o pedido, cancelar parte dele ou pedir reembolso. O iFood manda HANDSHAKE_DISPUTE com prazo;
 * a loja aceita ou recusa (com motivo) na tela do pedido; o iFood confirma com HANDSHAKE_SETTLEMENT.
 * Se a loja nao responder no prazo, vale o que o iFood definiu (timeoutAction).
 *
 * Fica em pedidos.ifood_dados['negociacao']. So pedidos do iFood passam por aqui.
 */
final class NegociacaoIfood
{
    private const ACOES = [
        'CANCELLATION' => 'cancelar o pedido',
        'PARTIAL_CANCELLATION' => 'cancelar parte do pedido',
        'PROPOSED_AMOUNT_REFUND' => 'reembolso de parte do valor',
    ];

    private const RESULTADOS = ['ACCEPTED' => 'aceita', 'REJECTED' => 'recusada', 'EXPIRED' => 'expirada', 'ALTERNATIVE_REPLIED' => 'respondida'];

    /**
     * Le o evento do iFood. @param array<string,mixed> $m metadata do evento
     * @return array<string,mixed>|null
     */
    public static function doEvento(string $codigo, array $m): ?array
    {
        $id = is_scalar($m['disputeId'] ?? null) ? trim((string) $m['disputeId']) : '';
        if (preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $id) !== 1) {
            return null;
        }
        if ($codigo === 'HANDSHAKE_SETTLEMENT') {
            $status = strtoupper(trim((string) ($m['status'] ?? '')));
            return ['id' => $id, 'status' => self::RESULTADOS[$status] ?? 'encerrada'];
        }
        $reembolso = null;
        foreach (is_array($m['alternatives'] ?? null) ? $m['alternatives'] : [] as $alt) {
            $valor = is_array($alt) ? ($alt['metadata']['maxAmount']['value'] ?? null) : null;
            if (is_numeric($valor)) {
                $reembolso = max((int) $reembolso, (int) $valor); // centavos
            }
        }
        $acao = strtoupper(trim((string) ($m['action'] ?? '')));
        return [
            'id' => $id,
            'status' => 'aberta',
            'acao' => preg_match('/\A[A-Z_]{1,40}\z/', $acao) === 1 ? $acao : 'OUTRO',
            'mensagem' => mb_substr(trim((string) ($m['message'] ?? '')), 0, 300),
            'expira' => self::hora($m['expiresAt'] ?? null),
            'se_nao_responder' => strtoupper(trim((string) ($m['timeoutAction'] ?? ''))) === 'ACCEPT_CANCELLATION' ? 'aceita' : 'recusada',
            'reembolso_max' => $reembolso,
            'recebida_em' => date('Y-m-d H:i:s'),
        ];
    }

    /** Junta o evento aos dados do pedido. @param array<string,mixed> $d @param array<string,mixed> $neg @return array<string,mixed> */
    public static function aplicar(array $d, array $neg): array
    {
        if ($neg['status'] === 'aberta') {
            $d['negociacao'] = $neg;
            $d['avisos'][] = 'O cliente pediu para ' . self::titulo($neg) . ' no iFood. Responda no pedido até ' . self::prazo($neg) . '.';
            return $d;
        }
        $atual = is_array($d['negociacao'] ?? null) ? $d['negociacao'] : null;
        if ($atual !== null && ($atual['id'] ?? null) === $neg['id']) {
            $atual['status'] = $neg['status'];
            $atual['encerrada_em'] = date('Y-m-d H:i:s');
            $d['negociacao'] = $atual;
        }
        return $d;
    }

    /** @param array<string,mixed> $neg */
    public static function titulo(array $neg): string
    {
        return self::ACOES[(string) ($neg['acao'] ?? '')] ?? 'ajuda com o pedido';
    }

    /** "19:42" ou "-" @param array<string,mixed> $neg */
    public static function prazo(array $neg): string
    {
        return is_string($neg['expira'] ?? null) ? date('H:i', (int) strtotime($neg['expira'])) : '-';
    }

    /** Ainda da para responder? @param array<string,mixed>|null $neg */
    public static function aberta(?array $neg): bool
    {
        return is_array($neg) && ($neg['status'] ?? null) === 'aberta'
            && (!is_string($neg['expira'] ?? null) || strtotime($neg['expira']) > time());
    }

    /**
     * Aceita ou recusa no iFood e guarda a resposta. O iFood confirma depois (HANDSHAKE_SETTLEMENT);
     * aceitar o cancelamento faz o iFood mandar o CANCELLED, que devolve o estoque como sempre.
     * @return array{ok:bool, mensagem:string}
     */
    public static function responder(PDO $db, IfoodConta $conta, int $idPedido, bool $aceitar, string $motivo): array
    {
        $q = $db->prepare("SELECT id, status, ifood_dados FROM pedidos WHERE id = ? AND id_restaurante = ? AND origem = 'ifood'");
        $q->execute([$idPedido, $conta->idRestaurante]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if ($p === false) {
            return ['ok' => false, 'mensagem' => 'Pedido não encontrado.'];
        }
        $neg = DadosPedidoIfood::ler($p['ifood_dados'])['negociacao'] ?? null;
        if (!self::aberta(is_array($neg) ? $neg : null)) {
            return ['ok' => false, 'mensagem' => 'Este pedido do cliente já foi respondido ou o prazo acabou.'];
        }
        $motivo = trim((string) preg_replace('/\s+/u', ' ', $motivo));
        if (!$aceitar && mb_strlen($motivo) < 5) {
            return ['ok' => false, 'mensagem' => 'Escreva o motivo da recusa. O iFood mostra para o cliente.'];
        }
        try {
            $token = $conta->token();
            $aceitar ? $conta->api()->aceitarNegociacao($token, (string) $neg['id'])
                : $conta->api()->recusarNegociacao($token, (string) $neg['id'], $motivo);
        } catch (IntegracaoErro $erro) {
            return ['ok' => false, 'mensagem' => $erro->getMessage()];
        } catch (Throwable $erro) {
            error_log('[Cardapim] Negociacao iFood nao respondida: ' . get_class($erro));
            return ['ok' => false, 'mensagem' => 'Não foi possível falar com o iFood agora. Tente de novo ou responda pelo Gestor de Pedidos.'];
        }
        DadosPedidoIfood::alterar($db, $conta->idRestaurante, $idPedido, static function (array $d) use ($aceitar, $motivo): array {
            if (is_array($d['negociacao'] ?? null)) {
                $d['negociacao']['status'] = $aceitar ? 'aceita' : 'recusada';
                $d['negociacao']['motivo'] = $aceitar ? null : mb_substr($motivo, 0, 250);
                $d['negociacao']['respondida_em'] = date('Y-m-d H:i:s');
            }
            return $d;
        });
        (new PedidoRepository($db))->registrarEvento($conta->idRestaurante, $idPedido, (string) $p['status'],
            $aceitar ? 'A loja aceitou o pedido do cliente no iFood.' : 'A loja recusou o pedido do cliente no iFood: ' . mb_substr($motivo, 0, 200));
        return ['ok' => true, 'mensagem' => $aceitar ? 'Pronto: o iFood foi avisado que a loja aceitou.' : 'Pronto: o iFood foi avisado da recusa.'];
    }

    private static function hora(mixed $iso): ?string
    {
        if (!is_string($iso) || trim($iso) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
