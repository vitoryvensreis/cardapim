<?php

declare(strict_types=1);

// Preco no iFood (sem banco): regra da loja, porcentagem, valor em reais, arredondamento e regra invalida.
// php tests/unit/ifood-preco.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\PrecoIfood as P;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};

$igual = P::regra(null);
$ok($igual === ['tipo' => 'igual', 'valor' => 0.0, 'arredondar' => 'nao'], 'sem regra salva: igual');
$ok(P::item(40.0, $igual) === 40.0 && P::complemento(8.0, $igual) === 8.0, 'igual nao muda nada');

$pct = P::regra(['tipo' => 'percentual', 'valor' => 15, 'arredondar' => 'nao']);
$ok(P::item(40.0, $pct) === 46.0, '40 + 15% = 46');
$ok(P::item(39.9, $pct) === 45.89, '39,90 + 15% = 45,885 -> 45,89');
$ok(P::complemento(8.0, $pct) === 9.2, 'complemento tambem sobe 15%');

$pct90 = P::regra(['tipo' => 'percentual', 'valor' => 15, 'arredondar' => '90']);
$ok(P::item(40.0, $pct90) === 46.9, '46,00 com final ,90 = 46,90');
$ok(P::item(41.65, $pct90) === 47.9, '47,90 exato fica 47,90');
$ok(P::item(42.0, $pct90) === 48.9, '48,30 sobe para 48,90');
$ok(P::item(43.42, $pct90) === 50.9, '49,93 passa do ,90: sobe para 50,90 (nunca desce)');
$pct99 = P::regra(['tipo' => 'percentual', 'valor' => 10, 'arredondar' => '99']);
$ok(P::item(10.0, $pct99) === 11.99, '11,00 com final ,99 = 11,99');

$valor = P::regra(['tipo' => 'valor', 'valor' => 3, 'arredondar' => 'nao']);
$ok(P::item(40.0, $valor) === 43.0, '+ R$ 3 no produto');
$ok(P::complemento(8.0, $valor) === 8.0, '+ R$ nao vale para complemento');

$ok(P::item(0.0, $pct90) === 0.0, 'preco zero continua zero (borda gratis)');
$ok(P::regra(['tipo' => 'percentual', 'valor' => 150]) === $igual, 'porcentagem acima de 100 vira igual');
$ok(P::regra(['tipo' => 'xyz', 'valor' => 10]) === $igual, 'tipo desconhecido vira igual');
$ok(P::regra(['tipo' => 'percentual', 'valor' => 10, 'arredondar' => '50'])['arredondar'] === 'nao', 'arredondamento desconhecido vira nao');
$ok(P::item(40.0, $pct90, 41.5) === 41.5, 'preco proprio vale mais que a regra e nao arredonda');
$ok(P::item(40.0, $pct90, null) === 46.9 && P::item(40.0, $pct90, 0.0) === 46.9, 'sem preco proprio segue a regra');
$ok(P::texto($pct90) === 'Mais 15%, final ,90' && P::texto($valor) === 'Mais R$ 3,00 por produto' && P::texto($igual) === 'Igual ao preço daqui', 'textos da regra');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
