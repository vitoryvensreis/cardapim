<?php
/** Uma parceria: aprovar, mudar valores, pausar ou encerrar. Espera: $p, $config, $vendas, $erros, $erroGeral, $enviado, $base, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Numero;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = Programa::valores($p, $enviado);
$url = $base . '/influenciadores';
$desta = $adm ?? $url . '/' . (int) $p['id'];
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$novo = $p['status'] === 'pedido';
$editavel = !in_array($p['status'], ['encerrada', 'recusada'], true);
$acoes = ['pedido' => ['recusar' => 'Recusar pedido'], 'ativa' => ['pausar' => 'Pausar', 'encerrar' => 'Encerrar'], 'pausada' => ['retomar' => 'Retomar', 'encerrar' => 'Encerrar'], 'proposta' => ['encerrar' => 'Cancelar proposta']][$p['status']] ?? [];
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><h1><?= $e((string) $p['influenciador']) ?></h1><p><?= $e((string) $p['rede']) ?></p></div><span class="etiqueta <?= $p['status'] === 'ativa' ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $e(Parcerias::STATUS[$p['status']]) ?></span></header>
    <?php if ($p['alerta'] !== null): ?><div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><strong><?= $e((string) $p['alerta']) ?></strong><p>Confira antes de aprovar: comissão para alguém da equipe pode ser venda que já viria de qualquer jeito.</p></div></div><?php endif; ?>
    <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
    <?php if (!$novo): ?><ul class="influ-numeros"><li><span>Vendas</span><strong><?= (int) $p['vendas'] ?></strong></li><li><span>Valor vendido</span><strong><?= $e(Numero::reais((string) $p['vendido'])) ?></strong></li><li><span>Comissão</span><strong><?= $e(Numero::reais((string) $p['comissao'])) ?></strong></li><li><span>Pedidos cancelados</span><strong><?= (int) $p['cancelados'] ?></strong></li></ul><?php endif; ?>
    <?php if ($editavel): ?>
        <form class="bloco" method="post" action="<?= $e($desta) ?>" novalidate><?= $token ?>
            <div class="bloco-cabecalho"><h2><?= Icon::svg('ticket-percent') ?><?= $novo ? 'Condições da parceria' : 'Mudar valores' ?></h2><p><?= $novo ? 'Vem com a sua oferta. Se diminuir a comissão, o influenciador precisa aceitar antes.' : 'Vale para as próximas vendas. Diminuir a comissão pausa o cupom até o influenciador aceitar.' ?></p></div>
            <?= Campo::texto(['nome' => 'codigo', 'rotulo' => 'Código do cupom', 'valor' => $v('codigo'), 'icone' => 'ticket-percent', 'erro' => $erros['codigo'] ?? null, 'dica' => $p['id_cupom'] !== null ? 'O código não muda depois de divulgado.' : 'O influenciador pediu este código.', 'attrs' => ['maxlength' => 20, 'autocomplete' => 'off'] + ($p['id_cupom'] !== null ? ['readonly' => true] : [])]) ?>
            <?php require __DIR__ . '/_oferta.php'; ?>
            <div class="bloco-rodape"><a class="btn btn-outline" href="<?= $e($url) ?>">Voltar</a><button class="btn btn-primary" type="submit"><?= $novo ? 'Aprovar parceria' : 'Salvar valores' ?></button></div>
        </form>
    <?php endif; ?>
    <?php if ($acoes !== []): ?><section class="bloco"><div class="influ-acoes-parceria"><?php foreach ($acoes as $acao => $rotulo): ?>
        <form method="post" action="<?= $e($desta . '/' . $acao) ?>"><?= $token ?><?php if ($acao !== 'retomar'): ?><label><span>Motivo <small>(opcional, o influenciador vê)</small></span><input name="motivo" maxlength="200"></label><?php endif; ?><button class="btn btn-outline btn-sm" type="submit"><?= $rotulo ?></button></form><?php endforeach; ?></div></section><?php endif; ?>
    <?php if (!$novo): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('receipt-text') ?>Vendas</h2></div><?php $contestavel = !isset($adm); require __DIR__ . '/_vendas.php'; ?></section><?php endif; ?>
</div>
