<?php

declare(strict_types=1);

// Rotina do iFood com muitas lojas (sem banco): divisao em processos e revezamento da consulta de situacao.
// php tests/unit/ifood-rotina.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\RotinaIfood as R;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};
$ok(R::dividir([]) === [[]] && R::dividir([7]) === [[7]] && R::dividir(range(1, 10)) === [range(1, 10)], 'ate 10 lojas: um processo, na mesma ordem de sempre');
foreach ([11, 30, 200, 501] as $n) {
    $p = R::dividir(range(1, $n));
    $todas = array_merge(...$p);
    sort($todas);
    $ok($todas === range(1, $n) && count($p) > 1 && count($p) <= R::MAX_PROCESSOS && max(array_map('count', $p)) - min(array_map('count', $p)) <= 1, "$n lojas: nenhuma fora ou repetida, partes iguais");
}
foreach ([1, 40, 41, 100, 200, 500] as $n) {
    $maior = 0;
    $vezes = array_fill(0, $n, 0);
    for ($r = 1000; $r < 1040; $r++) {
        $naRodada = 0;
        for ($i = 0; $i < $n; $i++) {
            if (R::consultaSituacao($i, $n, $r)) {
                $naRodada++;
                $vezes[$i]++;
            }
        }
        $maior = max($maior, $naRodada);
    }
    $ok($maior * 2 <= 100 && min($vezes) > 0, "$n lojas: no maximo " . $maior * 2 . ' consultas por minuto e todas sao consultadas');
}
$ok(R::consultaSituacao(0, 40, 1) && R::consultaSituacao(39, 40, 2), 'ate 40 lojas: consulta em toda rodada, como hoje');
echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
