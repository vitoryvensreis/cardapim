<?php
/** Gasto de cada loja e limite da IA. Incluida por inicio.php. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Numero;

$ids = array_unique([...array_keys($r['lojas']), ...array_keys($r['meta']['lojas'])]);
?>
<section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>O que cada loja gastou</h2><p>O limite vale para a IA do bot (textos e áudios). Em branco, vale o limite geral<?= (float) $config['loja'] > 0 ? ' de ' . $e(Numero::reais($config['loja'])) : ', que hoje é sem limite' ?>. Zero deixa esta loja sem limite.</p></div>
    <?php if ($ids === []): ?><div class="lista-vazia"><?= Icon::svg('store') ?><strong>Nenhum uso neste mês</strong></div><?php else: ?>
    <ul class="influ-lista custos-lista"><?php foreach ($ids as $id): $l = $r['lojas'][$id] ?? ['custo' => 0.0, 'ia' => 0.0, 'chamadas' => 0, 'apis' => []]; arsort($l['apis']); $lim = (float) ($config['lojas'][$id] ?? $config['loja']); $direto = $r['meta']['lojas'][$id] ?? null; ?>
        <li><span><strong><?= Icon::svg($id === 0 ? 'shield-check' : 'store', 'icon-sm') ?><?= $e($nomeLoja($id)) ?></strong><small><?= $e(implode(' · ', array_map(static fn (string $a, float $v): string => CustosApi::APIS[$a][0] . ' ' . CustosApi::reais($v), array_keys(array_filter($l['apis'])), array_filter($l['apis']))) ?: 'Só chamadas sem custo') ?></small><small><?= $n($l['chamadas']) ?> chamadas</small>
                <?php if ($direto !== null): ?><small>Esta loja paga direto à Meta: <?= $e($reais($direto['custo'])) ?>, por <?= $e($plural($direto['volume'], 'mensagem', 'mensagens')) ?></small><?php endif; ?></span>
            <span class="custos-valor"><strong><?= $e($reais($l['custo'])) ?></strong><?php if ($id > 0 && $lim > 0): ?><progress class="custos-barra<?= $l['ia'] >= $lim * .8 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, $porcento($l['ia'], $lim)) ?>"><?= $porcento($l['ia'], $lim) ?>%</progress><small>IA: <?= $e($reais($l['ia'])) ?> de <?= $e($reais($lim)) ?></small><?php endif; ?></span>
            <?php if ($id > 0 && isset($nomes[$id])): ?><form class="influ-campo" method="post" action="<?= $u ?>/lojas/<?= $id ?>"><?= $token ?><label><span>Limite por mês<span class="sr-only"> de <?= $e($nomeLoja($id)) ?></span></span><input name="limite" inputmode="decimal" maxlength="12" placeholder="Geral" value="<?= isset($config['lojas'][$id]) ? $e(Numero::dinheiroCampo($config['lojas'][$id])) : '' ?>"></label><button class="btn btn-outline btn-sm" type="submit">Salvar</button></form><?php endif; ?></li>
    <?php endforeach; ?></ul><?php endif; ?></section>
