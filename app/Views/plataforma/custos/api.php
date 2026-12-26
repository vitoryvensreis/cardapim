<?php
/** Detalhe de uma API no mes. Espera: $api, $mes, $r, $precosMes, $config, $nomes, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;

require __DIR__ . '/_apoio.php';
[$nome, $icone, $faz] = CustosApi::APIS[$api];
$x = $r['apis'][$api];
$itensApi = array_filter($r['itens'], static fn (array $i): bool => $i['api'] === $api);
uasort($itensApi, static fn (array $a, array $b): int => [$b['custo'], $b['chamadas']] <=> [$a['custo'], $a['chamadas']]);
$canalEnvios = ['meta' => 'oficial', 'waha' => 'qr', 'sms' => 'sms'];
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
$linha = static fn (string $titulo, array $i, string $extra = '', bool $valor = true): string => '<li><span><strong>' . $e($titulo) . '</strong><small>' . $e($uso($api, $i)) . '</small>' . ($extra !== '' ? '<small>' . $e($extra) . '</small>' : '') . '</span>' . ($valor ? '<span class="custos-valor"><strong>' . $e($reais($i['custo'])) . '</strong></span>' : '') . '</li>';
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><a class="voltar-link" href="/painel/custos?mes=<?= $e($mes) ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Custos das APIs</a><h1><?= $e($nome) ?></h1><p><?= $e(CustosApi::PORQUES[$api]) ?></p></div></header>
    <form method="get" class="influ-campo custos-mes"><label><span>Mês</span><input type="month" name="mes" value="<?= $e($mes) ?>" max="<?= date('Y-m') ?>"></label><button class="btn btn-outline btn-sm" type="submit">Ver</button></form>
    <ul class="influ-numeros">
        <li class="is-forte"><span>Gasto em <?= $e($nomeMes($mes)) ?></span><strong><?= $e($reais($x['custo'] + $x['fixo'])) ?></strong><small><?= $x['fixo'] > 0 ? $e($reais($x['fixo'])) . ' é custo fixo' : '' ?></small></li>
        <li><span>De onde vem o valor</span><div class="custos-etiquetas"><?= $fonte($api) ?><?= isset(CustosApi::PARAVEIS[$api]) ? $situacao($api) : '' ?></div></li>
        <li><span>Chamadas</span><strong><?= $n($x['chamadas']) ?></strong></li>
        <li><span>Falharam</span><strong><?= $n($x['erros']) ?></strong><small><?= $x['chamadas'] > 0 ? number_format($x['erros'] / $x['chamadas'] * 100, 1, ',', '.') . '% das chamadas' : '' ?></small></li>
    </ul>
    <?php if ($api === 'meta'): $m = $r['meta']; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('badge-check') ?>Valor direto da Meta</h2>
            <form method="post" action="/painel/custos/meta/atualizar"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn btn-outline btn-sm" type="submit" data-submit-label="Consultando..."><?= Icon::svg('refresh-cw', 'icon-sm') ?>Atualizar agora</button></form></div>
            <?php if ($m['erro'] !== null): ?><div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><strong><?= $e($m['erro']) ?></strong><p>Enquanto isso, o painel usa a estimativa. <a href="/painel/integracoes/meta">Abrir a configuração da Meta</a></p></div></div><?php endif; ?>
            <p class="texto-suave"><?php if ($m['certo'] !== null): ?>Última consulta certa em <?= date('d/m/Y \à\s H:i', (int) strtotime($m['certo'])) ?>. <?php endif; ?>O sistema consulta sozinho a cada 6 horas. Os 2 dias mais recentes ficam estimados, porque a Meta ainda pode corrigir.</p>
            <?php if ($m['lojas'] !== []): ?><h3 class="custos-subtitulo">O que as lojas pagam direto à Meta</h3><p class="texto-suave">Não entra no seu gasto.</p>
                <ul class="influ-lista custos-lista"><?php foreach ($m['lojas'] as $id => $l): ?><li><span><strong><?= Icon::svg('store', 'icon-sm') ?><?= $e($nomeLoja($id)) ?></strong><small><?= $e($plural($l['volume'], 'mensagem', 'mensagens')) ?>, <?= $n($l['gratis']) ?> grátis</small></span><span class="custos-valor"><strong><?= $e($reais($l['custo'])) ?></strong></span></li><?php endforeach; ?></ul><?php endif; ?></section>
    <?php endif; ?>
    <?php if ($itensApi === [] && $x['fixo'] <= 0): ?><section class="bloco"><div class="lista-vazia"><?= Icon::svg($icone) ?><strong>Nenhum uso neste mês</strong></div></section><?php else: $conta = $contaAberta($api); ?>
        <?php if ($conta !== ''): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('calculator') ?>A conta</h2><a class="btn btn-outline btn-sm" href="/painel/custos?aba=precos">Mudar preços</a></div><?= $conta ?></section><?php endif; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('list') ?>O que foi usado</h2><?php if (isset($canalEnvios[$api])): ?><a class="btn btn-outline btn-sm" href="/painel/custos?aba=envios&amp;canal=<?= $canalEnvios[$api] ?>&amp;de=<?= $e($mes) ?>-01&amp;ate=<?= $e(date('Y-m-t', (int) strtotime($mes . '-01'))) ?>">Ver quem recebeu</a><?php endif; ?></div>
            <ul class="influ-lista custos-lista"><?php foreach ($itensApi as $item => $i): if ($i['chamadas'] === 0 && str_starts_with($i['recurso'], 'informado_')) { continue; } ?><?= $linha($recurso($item), $i, $i['franquia'] > 0 ? $n(min($i['quantidade'], $i['franquia'])) . ' de ' . $n($i['franquia']) . ' grátis já usadas' : '', false) ?><?php endforeach; ?></ul></section>
        <?php if ($x['custo'] > 0): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('chart-column') ?>Gasto por dia</h2></div><?php $barras = $grafico($dias, $mes); $graficoTitulo = 'Gasto por dia em ' . $nomeMes($mes); $graficoValor = static fn (int $v): string => ''; require dirname(__DIR__, 2) . '/gerencia/visao-geral/_barras.php'; ?></section><?php endif; ?>
        <?php if ($porLoja !== []): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>Quem usou</h2></div>
            <ul class="influ-lista custos-lista"><?php foreach ($porLoja as $id => $i): ?><?= $linha($nomeLoja((int) $id), $i) ?><?php endforeach; ?></ul></section><?php endif; ?>
    <?php endif; ?>
</div>
