<?php

declare(strict_types=1);

// Rotina do programa de influenciadores (a cada 5 minutos): conta as vendas, fecha o mes, cria e confere as faturas e envia lembretes.
// Cada passo pode repetir sem duplicar nada. Um passo com erro nao impede os outros.
// Uso (usuario do site): php8.4 /home/<usuario>/apps/cardapim/current/bin/influenciadores.php
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Services\Influenciadores\Comissoes;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Shared\Esquema;

$db = Database::connect();
if (!Esquema::tem($db, 'influenciadores') || (int) $db->query("SELECT GET_LOCK('cardapim-influenciadores', 0)")->fetchColumn() !== 1) {
    exit(0);
}
$faturas = new Faturas($db);
$falhas = 0;
$feito = [];
foreach (['vendas' => fn (): int => (new Comissoes($db))->contabilizar(), 'fechadas' => fn (): int => $faturas->fechar(), 'emitidas' => fn (): int => $faturas->emitir(),
    'conferidas' => function () use ($faturas): int { $faturas->sincronizar(); return 0; }, 'lembretes' => function () use ($faturas): int { $faturas->lembrar(); return 0; }] as $nome => $passo) {
    try {
        $feito[$nome] = $passo();
    } catch (Throwable $erro) {
        $falhas++;
        fwrite(STDERR, date('Y-m-d H:i:s') . " Influenciadores ($nome) falhou: " . get_class($erro) . ': ' . $erro->getMessage() . "\n");
    }
}
$db->query("SELECT RELEASE_LOCK('cardapim-influenciadores')");
if (array_sum($feito) > 0) {
    echo date('Y-m-d H:i:s') . ' Influenciadores: ' . implode(', ', array_map(static fn (string $k, int $v): string => "$k $v", array_keys($feito), $feito)) . ".\n";
}
exit($falhas > 0 ? 1 : 0);
