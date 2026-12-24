<?php
/** Fila de Pix a fazer e historico. A chave completa so aparece depois de "Ver chave" (fica no log). Espera: $lista, $aba, $csrf; opcional $aberta e $chave. */
use Cardapim\Core\Icon;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Saques;
use Cardapim\Shared\Numero;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$u = '/painel/influenciadores';
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$fila = array_filter($lista, static fn (array $s): bool => $s['status'] === 'pedido');
$feitos = array_filter($lista, static fn (array $s): bool => $s['status'] !== 'pedido');
?>
<div class="painel-page">
    <?php require __DIR__ . '/_topo.php'; ?>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('hand-coins') ?>Pix para fazer</h2><p>Faça o Pix no seu banco, confira se o nome é o mesmo e registre o código da transação.</p></div>
        <?php if ($fila === []): ?><div class="lista-vazia"><?= Icon::svg('circle-check') ?><strong>Nenhum repasse pendente</strong><p>Os pedidos de saque aparecem aqui.</p></div>
        <?php else: ?><ul class="influ-lista"><?php foreach ($fila as $s): $id = (int) $s['id']; $ver = ($aberta ?? 0) === $id; ?><li><span><strong><?= $e((string) $s['nome']) ?></strong><small>Pedido em <?= date('d/m/Y H:i', (int) strtotime((string) $s['pedido_em'])) ?> · CPF final <?= $e((string) $s['cpf_final']) ?><?= $s['conta'] === 'bloqueado' ? ' · conta bloqueada' : '' ?></small></span><span class="influ-acoes"><strong><?= $e(Numero::reais((string) $s['valor'])) ?></strong></span>
            <?php if (!$ver): ?><form method="post" action="<?= $u ?>/saques/<?= $id ?>/chave"><?= $token ?><button class="btn btn-primary btn-sm" type="submit"><?= Icon::svg('eye', 'icon-sm') ?>Ver chave Pix</button></form>
            <?php else: ?><div class="influ-contestar"><p class="influ-chave"><strong><?= $e(Conta::PIX[$s['pix_tipo']]) ?>:</strong> <?= $e($chave) ?></p>
                <form method="post" action="<?= $u ?>/saques/<?= $id ?>/pago"><?= $token ?><label><span>Código da transação (no comprovante)</span><input name="codigo_pix" maxlength="80" autocomplete="off" required></label><label><span>Sua senha</span><input type="password" name="senha_adm" autocomplete="current-password" required></label><button class="btn btn-primary btn-sm" type="submit">Marcar como pago</button></form>
                <form method="post" action="<?= $u ?>/saques/<?= $id ?>/recusar"><?= $token ?><label><span>Não deu para pagar: motivo</span><input name="motivo" maxlength="200" required></label><button class="btn btn-outline btn-sm" type="submit">Recusar</button></form></div><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?></section>
    <?php if ($feitos !== []): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('receipt-text') ?>Histórico</h2><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar/repasses"><?= Icon::svg('download', 'icon-sm') ?>Planilha</a></div><ul class="influ-lista"><?php foreach ($feitos as $s): ?><li><span><strong><?= $e((string) $s['nome']) ?></strong><small><?= date('d/m/Y H:i', (int) strtotime((string) $s['decidido_em'])) ?> · <?= $e((string) ($s['codigo_pix'] ?? $s['motivo'])) ?></small></span><span class="influ-acoes"><strong><?= $e(Numero::reais((string) $s['valor'])) ?></strong><span class="etiqueta <?= $s['status'] === 'pago' ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $e(Saques::STATUS[$s['status']]) ?></span></span></li><?php endforeach; ?></ul></section><?php endif; ?>
</div>
