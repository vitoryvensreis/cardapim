<?php

declare(strict_types=1);

// Pedido do cliente no iFood (sem banco): leitura do HANDSHAKE_DISPUTE e do HANDSHAKE_SETTLEMENT, prazo e textos.
// php tests/unit/ifood-negociacao.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\NegociacaoIfood as N;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};

$daqui10 = gmdate('Y-m-d\TH:i:s.000000\Z', time() + 600);
$disputa = ['action' => 'CANCELLATION', 'disputeId' => '0a2d440f-98f3-4919-ac0b-aa5afe8f4135', 'expiresAt' => $daqui10,
    'message' => 'Veio frio', 'timeoutAction' => 'REJECT_CANCELLATION', 'handshakeType' => 'AFTER_DELIVERY',
    'alternatives' => [['id' => 'alt-1', 'type' => 'REFUND', 'metadata' => ['maxAmount' => ['currency' => 'BRL', 'value' => '800']]]]];
$n = N::doEvento('HANDSHAKE_DISPUTE', $disputa);
$ok($n !== null && $n['status'] === 'aberta' && $n['acao'] === 'CANCELLATION', 'disputa lida');
$ok($n['reembolso_max'] === 800 && $n['se_nao_responder'] === 'recusada' && $n['mensagem'] === 'Veio frio', 'reembolso, prazo vencido e mensagem');
$ok(N::aberta($n), 'dentro do prazo: aberta');
$ok(N::titulo($n) === 'cancelar o pedido' && N::titulo(['acao' => 'X']) === 'ajuda com o pedido', 'titulos');
$ok(N::prazo($n) === date('H:i', time() + 600), 'prazo no horario da loja');

$d = N::aplicar(['avisos' => []], $n);
$ok(($d['negociacao']['id'] ?? '') === $disputa['disputeId'] && count($d['avisos']) === 1, 'pedido guarda a negociacao e ganha aviso');
$fim = N::doEvento('HANDSHAKE_SETTLEMENT', ['disputeId' => $disputa['disputeId'], 'status' => 'ACCEPTED']);
$d = N::aplicar($d, $fim);
$ok($d['negociacao']['status'] === 'aceita' && !N::aberta($d['negociacao']), 'iFood confirmou: encerrada como aceita');
$d2 = N::aplicar(['avisos' => [], 'negociacao' => $n], N::doEvento('HANDSHAKE_SETTLEMENT', ['disputeId' => 'outra', 'status' => 'REJECTED']));
$ok($d2['negociacao']['status'] === 'aberta', 'confirmacao de outra negociacao nao mexe nesta');

$vencida = N::doEvento('HANDSHAKE_DISPUTE', ['disputeId' => 'abc-1', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'timeoutAction' => 'ACCEPT_CANCELLATION']);
$ok(!N::aberta($vencida) && $vencida['se_nao_responder'] === 'aceita', 'prazo vencido: nao da mais para responder');
$ok(N::doEvento('HANDSHAKE_DISPUTE', ['disputeId' => '../x']) === null && N::doEvento('HANDSHAKE_DISPUTE', []) === null, 'id invalido ignorado');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
