<?php
/** Parceria no painel do adm: a mesma tela do gerente, mais o ajuste de valor. Espera: o mesmo de gerencia/influenciadores/parceria.php. */
use Cardapim\Core\Icon;

$base = '/painel';
$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$adm = '/painel/influenciadores/parcerias/' . (int) $p['id'];
require dirname(__DIR__, 2) . '/gerencia/influenciadores/parceria.php';
?>
<div class="painel-page"><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('scale') ?>Ajustar valor</h2><p>Entra na próxima fatura de <?= $e((string) $p['restaurante']) ?> e no saldo de <?= $e((string) $p['influenciador']) ?>. Fica no extrato dos dois.</p></div>
    <form class="influ-campo" method="post" action="<?= $adm ?>/ajuste"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><label><span>Ajuste</span><select name="sinal"><option value="mais">Somar</option><option value="menos">Descontar</option></select></label><label><span>Valor (R$)</span><input name="valor" inputmode="numeric" data-mask="money" required></label><label><span>Motivo</span><input name="motivo" maxlength="150" required></label><label><span>Sua senha</span><input type="password" name="senha_adm" autocomplete="current-password" required></label><button class="btn btn-outline btn-sm" type="submit">Registrar</button></form></section></div>
