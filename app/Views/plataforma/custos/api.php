<?php
/** Detalhe de uma API no mes. Espera: $api, $mes, $r, $config, $nomes. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;

require __DIR__ . '/_apoio.php';
[$nome, $icone, $faz] = CustosApi::APIS[$api];
$x = $r['apis'][$api];
$itensApi = array_filter($r['itens'], static fn (array $i): bool => $i['api'] === $api);
uasort($itensApi, static fn (array $a, array $b): int => [$b['custo'], $b['chamadas']] <=> [$a['custo'], $a['chamadas']]);
$porLoja = [];
$dias = [];
foreach ($r['linhas'] as $l) {
    if ($l['api'] === $api) {
        $porLoja[$l['loja']] ??= ['chamadas' => 0, 'erros' => 0, 'entrada' => 0, 'saida' => 0, 'segundos' => 0, 'quantidade' => 0, 'custo' => 0.0];
        foreach ($porLoja[$l['loja']] as $k => $v) {
            $porLoja[$l['loja']][$k] = $v + $l[$k];
        }
        $dias[$l['dia']] = ($dias[$l['dia']] ?? 0.0) + $l['custo'];
    }
}
uasort($porLoja, static fn (array $a, array $b): int => [$b['custo'], $b['chamadas']] <=> [$a['custo'], $a['chamadas']]);
$linha = static fn (string $titulo, array $i, string $extra = ''): string => '<li><span><strong>' . $e($titulo) . '</strong><small>' . $e($uso($api, $i)) . '</small>' . ($extra !== '' ? '<small>' . $e($extra) . '</small>' : '') . '</span><span class="custos-valor"><strong>' . $e($reais($i['custo'])) . '</strong></span></li>';
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><a class="voltar-link" href="/painel/custos?mes=<?= $e($mes) ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Custos das APIs</a><h1><?= $e($nome) ?></h1><p><?= $e($faz) ?>. Valores de <?= $e($nomeMes($mes)) ?>, estimados pelo uso.</p></div><?= isset(CustosApi::PARAVEIS[$api]) ? $situacao($api) : '' ?></header>
    <form method="get" class="influ-campo custos-mes"><label><span>Mês</span><input type="month" name="mes" value="<?= $e($mes) ?>" max="<?= date('Y-m') ?>"></label><button class="btn btn-outline btn-sm" type="submit">Ver</button></form>
    <ul class="influ-numeros">
        <li class="is-forte"><span>Custo do uso</span><strong><?= $e($reais($x['custo'])) ?></strong></li>
        <li><span>Custo fixo</span><strong><?= $e($reais($x['fixo'])) ?></strong></li>
        <li><span>Chamadas</span><strong><?= $n($x['chamadas']) ?></strong></li>
        <li><span>Com erro</span><strong><?= $n($x['erros']) ?></strong><small><?= $x['chamadas'] > 0 ? number_format($x['erros'] / $x['chamadas'] * 100, 1, ',', '.') . '% das chamadas' : '' ?></small></li>
    </ul>
    <?php if ($itensApi === []): ?><section class="bloco"><div class="lista-vazia"><?= Icon::svg($icone) ?><strong>Nenhum uso neste mês</strong></div></section><?php else: ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('list') ?>O que foi usado</h2><a class="btn btn-outline btn-sm" href="/painel/custos?aba=precos">Mudar preços</a></div>
            <ul class="influ-lista custos-lista"><?php foreach ($itensApi as $item => $i): ?><?= $linha($recurso($item), $i, $i['franquia'] > 0 ? $n(min($i['quantidade'], $i['franquia'])) . ' de ' . $n($i['franquia']) . ' grátis já usadas' : '') ?><?php endforeach; ?></ul></section>
        <?php if ($x['custo'] > 0): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('chart-column') ?>Gasto por dia</h2></div><?php $barras = $grafico($dias, $mes); $graficoTitulo = 'Gasto por dia em ' . $nomeMes($mes); $graficoValor = static fn (int $v): string => ''; require dirname(__DIR__, 2) . '/gerencia/visao-geral/_barras.php'; ?></section><?php endif; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>Quem usou</h2></div>
            <ul class="influ-lista custos-lista"><?php foreach ($porLoja as $id => $i): ?><?= $linha($nomeLoja((int) $id), $i) ?><?php endforeach; ?></ul></section>
    <?php endif; ?>
</div>
