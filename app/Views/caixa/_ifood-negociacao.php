<?php
/**
 * Pedido do cliente no iFood (cancelar, cancelar parte ou reembolso), dentro da parte do iFood do Delivery.
 * Variaveis: $ifoodDados, $ifood, $url, $csrf, $e. So aparece em pedido do iFood.
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Ifood\NegociacaoIfood;
use Cardapim\Shared\Numero;

$neg = is_array($ifoodDados['negociacao'] ?? null) ? $ifoodDados['negociacao'] : null;
if ($neg === null) {
    return;
}
$abertaNeg = NegociacaoIfood::aberta($neg);
$resultadoNeg = ['aceita' => 'A loja aceitou', 'recusada' => 'A loja recusou', 'expirada' => 'O prazo acabou', 'respondida' => 'Respondido', 'encerrada' => 'Encerrado'];
?>
<section class="ifood-negociacao<?= $abertaNeg ? ' is-aberta' : '' ?>" aria-labelledby="titulo-negociacao">
    <h3 id="titulo-negociacao"><?= Icon::svg('message-circle', 'icon-sm') ?>O cliente pediu para <?= $e(NegociacaoIfood::titulo($neg)) ?></h3>
    <?php if (($neg['mensagem'] ?? '') !== ''): ?><p class="ifood-negociacao-mensagem">"<?= $e((string) $neg['mensagem']) ?>"</p><?php endif; ?>
    <?php if (!empty($neg['reembolso_max'])): ?><p class="texto-suave">Reembolso de até <?= $e(Numero::reais((string) ((int) $neg['reembolso_max'] / 100))) ?>.</p><?php endif; ?>
    <?php if ($abertaNeg && $ifood['conectado']): ?>
        <p><strong>Responda até <?= $e(NegociacaoIfood::prazo($neg)) ?>.</strong> Sem resposta, o iFood considera <?= ($neg['se_nao_responder'] ?? '') === 'aceita' ? 'aceito' : 'recusado' ?>.</p>
        <div class="ifood-negociacao-acoes">
            <form method="post" action="<?= $e($url . '/ifood-negociacao') ?>"
                  data-confirm="O iFood é avisado na hora e o pedido segue o que o cliente pediu." data-confirm-titulo="Aceitar o pedido do cliente?" data-confirm-acao="Aceitar">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="resposta" value="aceitar">
                <button class="btn btn-primary" type="submit" data-submit-label="Avisando o iFood..."><?= Icon::svg('check', 'icon-sm') ?>Aceitar</button>
            </form>
            <details class="ifood-negociacao-recusar">
                <summary class="btn btn-outline"><?= Icon::svg('x', 'icon-sm') ?>Recusar</summary>
                <form method="post" action="<?= $e($url . '/ifood-negociacao') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="resposta" value="recusar">
                    <label for="motivo-negociacao">Motivo (o iFood mostra para o cliente)</label>
                    <textarea class="campo-simples" id="motivo-negociacao" name="motivo" rows="2" minlength="5" maxlength="250" required></textarea>
                    <button class="btn btn-outline link-perigo" type="submit" data-submit-label="Avisando o iFood...">Enviar recusa</button>
                </form>
            </details>
        </div>
    <?php elseif ($abertaNeg): ?>
        <p>A integração com o iFood está desligada. Responda pelo Gestor de Pedidos do iFood até <?= $e(NegociacaoIfood::prazo($neg)) ?>.</p>
    <?php else: ?>
        <p class="texto-suave"><?= $e($resultadoNeg[(string) ($neg['status'] ?? '')] ?? 'Encerrado') ?><?= ($neg['motivo'] ?? '') !== '' && $neg['motivo'] !== null ? ': ' . $e((string) $neg['motivo']) : '' ?>.</p>
    <?php endif; ?>
</section>
