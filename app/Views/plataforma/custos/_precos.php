<?php
/** Precos de cada API. Incluida por inicio.php. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Html\Campo;

$valor = static function (string $item, string $k) use ($enviado, $precos): string {
    if ($enviado !== []) {
        return is_string($enviado['p'][$item][$k] ?? null) ? $enviado['p'][$item][$k] : '';
    }
    $v = $precos[$item][$k] ?? null;
    return $v === null ? '' : ($k === 'franquia' ? ($v > 0 ? number_format($v, 0, '', '.') : '') : ((float) $v > 0 || !empty($precos[$item]['salvo']) || $item === 'acrescimo' ? CustosApi::campo((float) $v) : ''));
};
$entrada = static fn (string $item, string $k, string $rotulo, string $dica = ''): string => Campo::texto(['nome' => 'p[' . $item . '][' . $k . ']', 'rotulo' => $rotulo, 'valor' => $valor($item, $k), 'erro' => $k === 'valor' ? ($erros[$item] ?? null) : null, 'dica' => $dica, 'attrs' => ['required' => false, 'inputmode' => 'decimal', 'maxlength' => 14, 'placeholder' => '0']]); ?>
<form method="post" action="<?= $u ?>/precos" novalidate><?= $token ?>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('circle-dollar-sign') ?>Dólar</h2><p>Gemini, Groq e Google cobram em dólar. Os preços valem deste mês em diante; os meses anteriores não mudam.</p></div><div class="form-grade">
        <?= $entrada('cambio', 'valor', 'Valor do dólar (R$)', 'Vem com a PTAX de 23/12/2026. Atualize quando quiser.') ?><?= $entrada('acrescimo', 'valor', 'Impostos e taxas do cartão (%)', 'Por exemplo, o IOF. Soma nos preços em dólar.') ?></div></section>
    <?php foreach (CustosApi::APIS as $api => [$nome, $icone, $faz, $cobra]): if ($api === 'outras' && $itens[$api] === []) { continue; } ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg($icone) ?><?= $e($nome) ?></h2></div>
            <?php foreach ($itens[$api] as $item): $m = CustosApi::moeda($item) === 'USD' ? 'US$' : 'R$'; ?>
                <fieldset class="custos-preco"><legend><?= $e($recurso($item)) ?><?php if (in_array($item, $r['sem_preco'], true)): ?> <span class="etiqueta etiqueta-atencao">Falta o preço</span><?php endif; ?></legend><div class="form-grade">
                    <?php if ($cobra === 'tokens'): ?><?= $entrada($item, 'valor', 'Entrada, por milhão de tokens (' . $m . ')') ?><?= $entrada($item, 'saida', 'Saída, por milhão de tokens (' . $m . ')') ?>
                    <?php elseif ($cobra === 'horas'): ?><?= $entrada($item, 'valor', 'Por hora de áudio (' . $m . ')') ?>
                    <?php elseif ($cobra === 'pagamento'): ?><?= $entrada($item, 'valor', 'Por pagamento (R$)') ?><?= $entrada($item, 'saida', 'Mais % sobre o valor') ?>
                    <?php else: ?><?= $entrada($item, 'valor', ($cobra === 'unidade' ? 'Por mensagem (' : 'Por mil chamadas (') . $m . ')') ?><?= $entrada($item, 'franquia', 'Grátis por mês', $cobra === 'unidade' ? 'Quantidade de mensagens.' : 'Quantidade de chamadas.') ?><?php endif; ?></div></fieldset>
            <?php endforeach; ?>
            <div class="form-grade"><?= $entrada('fixo:' . $api, 'valor', 'Custo fixo por mês (R$)', 'Plano, servidor ou chip, se houver.') ?></div></section>
    <?php endforeach; ?>
    <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar preços</button></div>
</form>
