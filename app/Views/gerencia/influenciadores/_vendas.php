<?php
/** Lista de vendas com cupom de influenciador (gerente e adm). Espera: $vendas, $e, $csrf, $contestavel (bool), $url. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Numero;

$tipos = ['mesa' => 'mesa', 'balcao' => 'balcão', 'entrega' => 'entrega', 'retirada' => 'retirada'];
?>
<?php if ($vendas === []): ?><div class="lista-vazia"><?= Icon::svg('receipt-text') ?><strong>Nenhuma venda neste período</strong><p>A venda entra aqui em poucos minutos depois de concluída e paga.</p></div>
<?php else: ?><ul class="influ-lista"><?php foreach ($vendas as $l): $limite = $l['id_fatura'] === null || (in_array($l['fatura_status'], ['aberta', 'pendente'], true) && $l['fatura_vencimento'] >= date('Y-m-d')); ?><li>
    <span><strong><?= $e((string) $l['influenciador']) ?><?= isset($comRestaurante) ? ' · ' . $e((string) $l['restaurante']) : '' ?></strong>
        <small><?= date('d/m H:i', (int) strtotime((string) $l['criado_em'])) ?> · <?= $l['tipo'] === 'comissao' ? 'pedido ' . (int) $l['pedido_numero'] . ' (' . $e($tipos[$l['pedido_tipo']] ?? '') . '), cupom ' . $e((string) $l['codigo']) . ($l['atendente'] !== null ? ' aplicado por ' . $e((string) $l['atendente']) : ' pelo link') : $e((string) $l['descricao']) ?></small>
        <?php if ($l['contestacao'] !== null): ?><small class="influ-alerta">Contestação <?= ['aberta' => 'em análise', 'aceita' => 'aceita', 'recusada' => 'recusada'][$l['contestacao']] ?>: <?= $e((string) $l['contestacao_motivo']) ?></small><?php endif; ?></span>
    <span class="influ-acoes"><span class="influ-valores"><strong><?= $e(Numero::reais((string) $l['valor'])) ?></strong><small>de <?= $e(Numero::reais((string) $l['venda'])) ?></small></span>
        <?php if (!empty($contestavel) && $l['tipo'] === 'comissao' && $l['contestacao'] === null && $limite): ?><details class="influ-contestar"><summary>Contestar</summary><form method="post" action="<?= $e($url . '/vendas/' . (int) $l['id'] . '/contestar') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><label><span>O que aconteceu?</span><input name="motivo" maxlength="200" minlength="5" required></label><button class="btn btn-outline btn-sm" type="submit">Enviar</button></form></details><?php endif; ?></span></li><?php endforeach; ?></ul><?php endif; ?>
