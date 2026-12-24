<?php
/** Cartao do programa de influenciadores no topo do menu do gerente. Espera: $painel['destaque'] (Programa::destaque + url + atual), $e. */
use Cardapim\Core\Icon;

$d = $painel['destaque'];
$tag = $d['alerta'] ?? ($d['pedidos'] > 0 ? ($d['pedidos'] === 1 ? '1 pedido novo' : $d['pedidos'] . ' pedidos novos') : null);
?>
<a class="influ-destaque<?= $d['ativo'] ? ' is-ativo' : '' ?>" href="<?= $e($d['url']) ?>"<?= $d['atual'] ? ' aria-current="page"' : '' ?>>
    <span class="influ-destaque-icone" aria-hidden="true"><?= Icon::svg('trending-up') ?></span>
    <span class="influ-destaque-texto">
        <strong><?= $d['ativo'] ? 'Influenciadores' : 'Venda muito mais' ?></strong>
        <?php if ($d['ativo']): ?><small><?= $e($tag ?? 'Divulgando você') ?></small>
        <?php else: ?><small class="influ-frases"><span>Seu cupom nas redes</span><span aria-hidden="true">Só paga se vender</span><span aria-hidden="true">Ligue em 1 minuto</span></small><?php endif; ?>
    </span>
    <span class="influ-barras" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
</a>
