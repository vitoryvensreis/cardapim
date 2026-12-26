<?php
/** Custos das APIs (adm). Espera: $aba, $mes, $r, $config, $desde, $nomes, $alertas, $precos, $precosMes, $itens, $anterior, $envios, $erros, $erroGeral, $enviado, $csrf. */
use Cardapim\Controllers\Plataforma\CustosController;
use Cardapim\Core\Icon;

require __DIR__ . '/_apoio.php';
$u = '/painel/custos';
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$atual = $mes === date('Y-m');
$passado = date('Y-m', (int) strtotime($mes . '-01 -1 month'));
$proximo = date('Y-m', (int) strtotime($mes . '-01 +1 month'));
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><h1>Custos das APIs</h1><p>O que gastou, por que gastou e com o quê.</p></div></header>
    <nav class="influ-abas" aria-label="Áreas dos custos"><?php foreach (CustosController::ABAS as $k => $rotulo): ?><a href="<?= $u ?>?aba=<?= $k ?><?= $atual || $k === 'envios' ? '' : '&amp;mes=' . $e($mes) ?>"<?= $aba === $k ? ' aria-current="page"' : '' ?>><?= $rotulo ?></a><?php endforeach; ?></nav>
    <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
    <?php if ($aba !== 'envios'): foreach ($alertas as $a): ?><div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><strong><?= $a['nivel'] === 100 ? 'Limite atingido' : 'Perto do limite' ?></strong><p><?= $e($a['texto']) ?></p></div></div><?php endforeach; endif; ?>
    <?php if ($r['sem_preco'] !== [] && !in_array($aba, ['precos', 'envios'], true)): ?><div class="notice notice-warning"><?= Icon::svg('tag') ?><div><strong>Falta o preço de <?= $e(implode(', ', array_map($recurso, $r['sem_preco']))) ?></strong><p>Esse uso está contando como zero. <a href="<?= $u ?>?aba=precos">Informar o preço</a></p></div></div><?php endif; ?>
    <?php if ($aba === 'resumo' || $aba === 'lojas'): ?>
        <div class="custos-barra-mes">
            <nav class="custos-meses" aria-label="Mês">
                <a href="<?= $u ?>?aba=<?= $aba ?>&amp;mes=<?= $e($passado) ?>" rel="prev"><?= Icon::svg('arrow-left', 'icon-sm') ?><span class="sr-only">Ver <?= $e($nomeMes($passado)) ?></span></a>
                <strong aria-current="true"><?= $e(ucfirst($nomeMes($mes))) ?></strong>
                <?php if (!$atual): ?><a href="<?= $u ?>?aba=<?= $aba ?>&amp;mes=<?= $e($proximo) ?>" rel="next"><?= Icon::svg('arrow-right', 'icon-sm') ?><span class="sr-only">Ver <?= $e($nomeMes($proximo)) ?></span></a><?php endif; ?>
            </nav>
            <a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar?mes=<?= $e($mes) ?>"><?= Icon::svg('download', 'icon-sm') ?>Baixar planilha</a>
        </div>
    <?php endif; ?>
    <?php require __DIR__ . '/_' . $aba . '.php'; ?>
</div>
