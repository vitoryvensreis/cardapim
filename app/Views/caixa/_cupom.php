<?php
/**
 * Cupom do cliente na conta, usado no caixa (pagar.php) e no garcom (conta.php). So aparece se o restaurante tem cupom valendo.
 * O campo de WhatsApp abre quando o cupom e "1 por cliente". Entra antes do primeiro pagamento.
 * Espera: $c (ComandaService::detalhes), $url (da comanda), $csrf, $erros, $enviado, $e, $r.
 */
use Cardapim\Core\Icon;

if (!$c['aceita_cupom']) {
    return;
}
$noGarcom = str_contains($url, '/garcom/');
$pedeWhatsapp = isset($erros['cupom_whatsapp']) || trim((string) ($enviado['cupom_whatsapp'] ?? '')) !== '';
?>
<?php if ($c['cupom'] !== ''): ?>
    <form method="post" action="<?= $e($url . ($noGarcom ? '/cupom' : '/cupom/remover')) ?>" class="conta-cupom is-aplicado">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <?php if ($noGarcom): ?><input type="hidden" name="remover" value="1"><?php endif; ?>
        <?= Icon::svg('ticket-percent') ?>
        <p><strong>Cupom <?= $e($c['cupom']) ?></strong><small><?= $e($r($c['desconto'])) ?> de desconto</small></p>
        <?php if ($c['pago'] === 0): ?><button class="btn btn-outline btn-sm" type="submit">Tirar</button><?php endif; ?>
    </form>
<?php elseif ($c['pago'] === 0 && $c['subtotal'] > 0): ?>
    <details class="conta-cupom"<?= isset($erros['cupom']) || $pedeWhatsapp ? ' open' : '' ?>>
        <summary><?= Icon::svg('ticket-percent') ?>O cliente tem cupom?</summary>
        <form method="post" action="<?= $e($url . '/cupom') ?>" novalidate>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <label><span>Código do cupom</span>
                <input name="cupom" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="Ex.: ANA10" value="<?= $e((string) ($enviado['cupom'] ?? '')) ?>"<?= isset($erros['cupom']) ? ' aria-invalid="true"' : '' ?>></label>
            <?php if ($pedeWhatsapp): ?>
                <label><span>WhatsApp do cliente</span>
                    <input name="cupom_whatsapp" type="tel" inputmode="tel" maxlength="20" autocomplete="off" placeholder="(85) 99999-9999" value="<?= $e((string) ($enviado['cupom_whatsapp'] ?? '')) ?>"<?= isset($erros['cupom_whatsapp']) ? ' aria-invalid="true"' : '' ?>></label>
            <?php endif; ?>
            <button class="btn btn-outline" type="submit">Aplicar</button>
            <?php foreach (['cupom', 'cupom_whatsapp'] as $campo): if (isset($erros[$campo])): ?><p class="campo-erro"><?= $e((string) $erros[$campo]) ?></p><?php endif; endforeach; ?>
        </form>
    </details>
<?php endif; ?>
