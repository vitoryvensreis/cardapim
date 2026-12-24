<?php
/** Saldo, saque e extrato. Nunca mostra dados do cliente. Espera: $saldo, $extrato, $saques, $impedimento, $codigoEnviado, $conta, $b, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Saques;
use Cardapim\Shared\Numero;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$r = static fn (int $c): string => Numero::reais(($c < 0 ? '-' : '') . Desconto::dec(abs($c)));
$situacao = static fn (array $l): string => match (true) { $l['contestacao'] === 'aberta' => 'Em análise', $l['id_fatura'] === null => 'A faturar', $l['fatura_status'] === 'paga' => 'Liberada', $l['fatura_status'] === 'estornada' => 'Pagamento estornado', default => 'Aguardando o restaurante' };
?>
<div class="shell pc-pagina">
    <header class="pc-topo"><h1>Financeiro</h1><p>Você saca o que os restaurantes já pagaram.</p></header>
    <ul class="pc-numeros" aria-label="Saldo">
        <li class="is-forte"><span>Disponível para sacar</span><strong><?= $e($r($saldo['disponivel'])) ?></strong></li>
        <li><span>Aguardando o restaurante pagar</span><strong><?= $e($r($saldo['aguardando'])) ?></strong></li>
        <li><span>A faturar no dia 1</span><strong><?= $e($r($saldo['aberto'])) ?></strong></li>
        <li><span>Já recebido no Pix</span><strong><?= $e($r($saldo['pago'])) ?></strong></li>
    </ul>

    <section class="pc-cartao pc-saque" id="saque" aria-labelledby="pc-saque">
        <h2 id="pc-saque"><?= Icon::svg('banknote') ?>Pedir saque</h2>
        <?php if ($impedimento !== null): ?>
            <p><?= $e($impedimento) ?></p>
            <?php if ($conta['pix_cifrada'] === null): ?><a class="btn pc-btn-escuro btn-sm" href="<?= $e($b) ?>/conta#pix">Cadastrar chave Pix</a><?php endif; ?>
        <?php else: ?>
            <p>Vamos enviar <strong><?= $e($r($saldo['disponivel'])) ?></strong> para a chave <?= $e(Conta::PIX[$conta['pix_tipo']]) ?> <?= $e(Conta::pixMascarada((string) $conta['pix_cifrada'])) ?>. É um saque por mês.</p>
            <form method="post" action="<?= $e($b) ?>/codigo"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="para" value="saque"><button class="btn <?= $codigoEnviado ? 'btn-outline' : 'pc-btn-escuro' ?> btn-sm" type="submit"><?= $codigoEnviado ? 'Enviar outro código' : 'Receber código por e-mail' ?></button></form>
            <?php if ($codigoEnviado): ?>
                <form class="pc-codigo" method="post" action="<?= $e($b) ?>/saques"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <label><span class="sr-only">Código do e-mail</span><input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="000000" required autofocus></label><button class="btn pc-btn-escuro" type="submit">Pedir saque</button></form>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($saques !== []): ?>
            <ul class="pc-lista">
                <?php foreach ($saques as $s): ?><li><span><strong><?= $e(Numero::reais((string) $s['valor'])) ?></strong><small><?= date('d/m/Y', (int) strtotime((string) $s['pedido_em'])) ?><?= $s['codigo_pix'] !== null ? ' · Pix ' . $e((string) $s['codigo_pix']) : ($s['motivo'] !== null ? ' · ' . $e((string) $s['motivo']) : '') ?></small></span><em class="pc-status is-<?= $e((string) $s['status']) ?>"><?= $e(Saques::STATUS[$s['status']]) ?></em></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <div class="pc-titulo"><h2>Extrato</h2></div>
    <?php if ($extrato === []): ?>
        <section class="pc-cartao pc-vazio"><span class="pc-icone"><?= Icon::svg('receipt') ?></span><h3>Nenhuma venda ainda</h3><p>Quando alguém comprar com seu cupom e o pedido for entregue e pago, aparece aqui em poucos minutos.</p></section>
    <?php else: ?>
        <ul class="pc-lista pc-cartao">
            <?php foreach ($extrato as $l): ?>
                <li><span><strong><?= $e((string) $l['restaurante']) ?></strong><small><?= date('d/m/Y H:i', (int) strtotime((string) $l['criado_em'])) ?> · <?= $e((string) $l['descricao']) ?></small></span>
                    <span class="pc-lista-valor"><strong><?= $e(Numero::reais((string) $l['valor'])) ?></strong><small><?= $e($situacao($l)) ?></small></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
