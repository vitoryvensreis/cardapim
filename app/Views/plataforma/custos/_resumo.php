<?php
/** Resumo do mes: o total, para que foi usado, cada API com a conta aberta, os dias e as lojas. Incluida por inicio.php. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;

$total = (float) $r['total'];
$limiteTotal = (float) ($config['limites']['total'] ?? 0);
$gastoDe = static fn (string $api): float => $r['apis'][$api]['custo'] + $r['apis'][$api]['fixo'];
$ordem = array_keys(CustosApi::APIS);
usort($ordem, static fn (string $a, string $b): int => [$gastoDe($b), $r['apis'][$b]['chamadas']] <=> [$gastoDe($a), $r['apis'][$a]['chamadas']]);
$comGasto = array_values(array_filter($ordem, static fn (string $a): bool => $gastoDe($a) > 0));
$semGasto = array_values(array_filter($ordem, static fn (string $a): bool => $gastoDe($a) <= 0 && ($r['apis'][$a]['chamadas'] + $r['apis'][$a]['quantidade'] > 0 || in_array($a, $config['desligadas'], true))));
$usos = [];
foreach (CustosApi::FINALIDADES as [$texto, $icone, $apis]) {
    $v = array_sum(array_map($gastoDe, $apis));
    if ($v > 0) {
        $usos[] = [$texto, $icone, $v, implode(', ', array_map(static fn (string $a): string => CustosApi::APIS[$a][0], array_values(array_filter($apis, static fn (string $a): bool => $gastoDe($a) > 0))))];
    }
}
usort($usos, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
$quemUsou = [];
foreach ($r['linhas'] as $l) {
    if ($l['custo'] > 0) {
        $quemUsou[$l['api']][(int) $l['loja']] = ($quemUsou[$l['api']][(int) $l['loja']] ?? 0.0) + $l['custo'];
    }
}
$lojasTopo = array_slice(array_filter($r['lojas'], static fn (array $l): bool => $l['custo'] > 0), 0, 5, true);
$verEnvios = ['meta' => 'oficial', 'waha' => 'qr', 'sms' => 'sms'];
$enviosDoMes = $u . '?aba=envios&amp;de=' . $e($mes) . '-01&amp;ate=' . $e(date('Y-m-t', (int) strtotime($mes . '-01')));
?>
<section class="custos-topo">
    <div class="custos-total">
        <h2><?= $atual ? 'Gasto até agora' : 'Gasto do mês' ?></h2>
        <strong class="custos-total-valor"><?= $e($reais($total)) ?></strong>
        <?php if ($comGasto !== []): $maior = $comGasto[0]; ?><p>O maior gasto foi <strong><?= $e(CustosApi::APIS[$maior][0]) ?></strong>: <?= $e($reais($gastoDe($maior))) ?>, ou <?= $porcento($gastoDe($maior), $total) ?>% do total.</p>
        <?php else: ?><p>Nenhuma API cobrou neste mês.</p><?php endif; ?>
        <dl>
            <?php if ($atual): ?><div><dt>Previsão para o mês</dt><dd><?= $e($reais($r['previsao'])) ?></dd></div><?php endif; ?>
            <div><dt><?= $e(ucfirst($nomeMes($passado))) ?></dt><dd><?= $e($reais($anterior)) ?></dd></div>
            <div><dt>Limite do mês</dt><dd><?= $limiteTotal > 0 ? $e($reais($limiteTotal)) : '<a href="' . $u . '?aba=limites">Definir limite</a>' ?></dd></div>
        </dl>
        <?php if ($limiteTotal > 0): $p = $porcento($total, $limiteTotal); ?><progress class="custos-barra<?= $p >= 80 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, $p) ?>" aria-label="Uso do limite do mês"><?= $p ?>%</progress><small><?= $p ?>% do limite usado</small><?php endif; ?>
    </div>
    <div class="bloco custos-para-que">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('hand-coins') ?>Para que o dinheiro foi usado</h2></div>
        <?php if ($usos === []): ?><div class="lista-vazia"><?= Icon::svg('piggy-bank') ?><strong>Sem gastos em <?= $e($nomeMes($mes)) ?></strong><p>Quando uma API cobrar, o motivo aparece aqui.</p></div>
        <?php else: ?><ul class="custos-usos"><?php foreach ($usos as [$texto, $icone, $v, $com]): ?>
            <li><?= Icon::svg($icone) ?><span><strong><?= $e($texto) ?></strong><small>Com <?= $e($com) ?></small></span><b><?= $e($reais($v)) ?><small><?= $porcento($v, $total) ?>%</small></b>
                <progress class="custos-barra" max="100" value="<?= max(1, $porcento($v, $total)) ?>" aria-hidden="true"></progress></li>
        <?php endforeach; ?></ul><?php endif; ?>
    </div>
</section>

<?php if ($comGasto !== []): ?>
<section aria-labelledby="custos-cada"><h2 class="custos-titulo" id="custos-cada">Cada gasto explicado</h2>
    <div class="custos-cartoes"><?php foreach ($comGasto as $api): [$nome, $icone] = CustosApi::APIS[$api]; $x = $r['apis'][$api]; $lim = (float) ($config['limites'][$api] ?? 0);
        $quem = $quemUsou[$api] ?? []; arsort($quem); ?>
        <article class="custos-cartao">
            <header><?= Icon::svg($icone) ?><div><h3><?= $e($nome) ?></h3><?= $fonte($api) ?><?= isset(CustosApi::PARAVEIS[$api]) ? $situacao($api) : '' ?></div><strong><?= str_replace('R$ ', 'R$&nbsp;', $e($reais($gastoDe($api)))) ?></strong></header>
            <h4>Por que gastou</h4><p><?= $e($x['custo'] > 0 ? CustosApi::PORQUES[$api] : 'Você cadastrou um custo fixo por mês para este serviço.') ?></p>
            <h4>Com o quê</h4><?= $contaAberta($api) ?>
            <?php if ($x['erros'] > 0): ?><p class="custos-nota"><?= $e($plural($x['erros'], 'chamada falhou', 'chamadas falharam')) ?>, de <?= $n($x['chamadas']) ?>.</p><?php endif; ?>
            <?php if ($quem !== []): ?><h4>Quem usou</h4><p><?= $e(implode(' · ', array_map(static fn (int $id, float $v): string => $nomeLoja($id) . ' ' . $reais($v), array_keys(array_slice($quem, 0, 3, true)), array_slice($quem, 0, 3)))) ?><?= count($quem) > 3 ? ' e mais ' . $e($plural(count($quem) - 3, 'loja', 'lojas')) : '' ?></p><?php endif; ?>
            <?php if ($lim > 0): $p = $porcento($x['custo'], $lim); ?><progress class="custos-barra<?= $p >= 80 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, $p) ?>" aria-label="Uso do limite de <?= $e($nome) ?>"><?= $p ?>%</progress><p class="custos-nota"><?= $p ?>% do limite de <?= $e($reais($lim)) ?></p><?php endif; ?>
            <footer><a class="btn btn-outline btn-sm" href="<?= $u ?>/api/<?= $api ?>?mes=<?= $e($mes) ?>">Ver detalhes<span class="sr-only"> de <?= $e($nome) ?></span></a><?php if (isset($verEnvios[$api])): ?><a class="btn btn-outline btn-sm" href="<?= $enviosDoMes ?>&amp;canal=<?= $verEnvios[$api] ?>">Ver quem recebeu</a><?php endif; ?></footer>
        </article>
    <?php endforeach; ?></div></section>
<?php endif; ?>

<section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('chart-column') ?>Gasto por dia</h2></div>
    <?php if ($r['variavel'] <= 0): ?><div class="lista-vazia"><?= Icon::svg('chart-column') ?><strong>Nenhum gasto em <?= $e($nomeMes($mes)) ?></strong></div>
    <?php else: arsort($r['dias']); $pico = (string) array_key_first($r['dias']); ?><p class="texto-suave">O dia de maior gasto foi <?= $dataCurta($pico) ?>, com <?= $e($reais($r['dias'][$pico])) ?>.</p>
    <?php $barras = $grafico($r['dias'], $mes); $graficoTitulo = 'Gasto por dia em ' . $nomeMes($mes); $graficoValor = static fn (int $v): string => ''; require dirname(__DIR__, 2) . '/gerencia/visao-geral/_barras.php'; endif; ?></section>

<div class="custos-colunas">
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>Quem mais gastou</h2><a class="btn btn-outline btn-sm" href="<?= $u ?>?aba=lojas&amp;mes=<?= $e($mes) ?>">Ver todas</a></div>
        <?php if ($lojasTopo === []): ?><div class="lista-vazia"><?= Icon::svg('store') ?><strong>Nenhum gasto neste mês</strong></div>
        <?php else: ?><ul class="custos-usos"><?php foreach ($lojasTopo as $id => $l): ?><li><?= Icon::svg($id === 0 ? 'shield-check' : 'store') ?><span><strong><?= $e($nomeLoja($id)) ?></strong></span><b><?= $e($reais($l['custo'])) ?><small><?= $porcento($l['custo'], $r['variavel']) ?>%</small></b><progress class="custos-barra" max="100" value="<?= max(1, $porcento($l['custo'], $r['variavel'])) ?>" aria-hidden="true"></progress></li><?php endforeach; ?></ul><?php endif; ?></section>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('circle-check') ?>Usadas sem custo</h2></div>
        <?php if ($semGasto === []): ?><div class="lista-vazia"><?= Icon::svg('circle-check') ?><strong>Nenhuma neste mês</strong></div>
        <?php else: ?><ul class="custos-gratis"><?php foreach ($semGasto as $api): [$nome, $icone] = CustosApi::APIS[$api]; ?>
            <li><a href="<?= $u ?>/api/<?= $api ?>?mes=<?= $e($mes) ?>"><?= Icon::svg($icone) ?><span><strong><?= $e($nome) ?><?= in_array($api, $config['desligadas'], true) ? ' ' . $situacao($api) : '' ?></strong><small><?= $e(CustosApi::PORQUES[$api]) ?></small><small><?= $e($uso($api, $r['apis'][$api])) ?></small></span><?= Icon::svg('chevron-right') ?></a></li><?php endforeach; ?></ul><?php endif; ?></section>
</div>
<p class="texto-suave">Os valores são estimados pelo uso, menos onde aparece "Informado pela Meta". A cobrança certa é a fatura de cada provedor. A contagem começou em <?= date('d/m/Y', (int) strtotime($desde)) ?>; as respostas em texto do bot incluem o histórico guardado.</p>
