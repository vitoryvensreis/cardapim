<?php
/**
 * Desconto, comissao e limites: usado na oferta do restaurante e na parceria (gerente e adm).
 * Espera: $v (callable campo => texto), $erros, $config.
 */
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Shared\Html\Campo;

$ev = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tipo = static function (string $k, string $titulo, string $dica) use ($v, $erros, $ev): string {
    $fixo = $v($k . '_tipo') === 'fixo';
    return '<div class="influ-valor"><fieldset class="influ-tipo"><legend>' . $ev($titulo) . '</legend>'
        . '<label><input type="radio" name="' . $k . '_tipo" value="percentual"' . ($fixo ? '' : ' checked') . '><span>%</span></label><label><input type="radio" name="' . $k . '_tipo" value="fixo"' . ($fixo ? ' checked' : '') . '><span>R$</span></label></fieldset>'
        . Campo::texto(['nome' => $k . '_valor', 'rotulo' => 'Valor', 'valor' => $v($k . '_valor'), 'erro' => $erros[$k . '_valor'] ?? null, 'dica' => $dica, 'attrs' => ['inputmode' => 'decimal', 'maxlength' => 9, 'autocomplete' => 'off']]) . '</div>';
};
$dinheiro = ['inputmode' => 'numeric', 'data-mask' => 'money', 'placeholder' => '0,00', 'autocomplete' => 'off'];
?>
<div class="form-grade">
    <?= $tipo('desconto', 'Desconto para o cliente', 'Até ' . Desconto::rotulo('percentual', (string) $config['desconto_max']) . '.') ?>
    <?= $tipo('comissao', 'Comissão do influenciador', 'Sobre os itens já com desconto. Até ' . Desconto::rotulo('percentual', (string) $config['comissao_max']) . '.') ?>
</div>
<div class="influ-onde" id="campo-vale_online">
    <?= Campo::alternador('vale_online', 'Vale nos pedidos pelo link', 'O cliente abre seu cardápio pelo link do influenciador e o desconto entra sozinho.', $v('vale_online') === '1') ?>
    <?= Campo::alternador('vale_loja', 'Vale na loja', 'O caixa ou o garçom digita o código na hora de receber.', $v('vale_loja') === '1') ?>
    <?php if (isset($erros['vale_online'])): ?><p class="field-msg influ-erro" role="alert"><?= $ev($erros['vale_online']) ?></p><?php endif; ?>
</div>
<div class="form-grade">
    <?= Campo::texto(['nome' => 'teto_mensal', 'rotulo' => 'Máximo de comissão por mês', 'valor' => $v('teto_mensal'), 'opcional' => true, 'erro' => $erros['teto_mensal'] ?? null, 'dica' => 'Por influenciador. Chegou no valor, o cupom para até o mês seguinte.', 'attrs' => $dinheiro]) ?>
    <?= Campo::texto(['nome' => 'pedido_minimo', 'rotulo' => 'Pedido mínimo', 'valor' => $v('pedido_minimo'), 'opcional' => true, 'erro' => $erros['pedido_minimo'] ?? null, 'dica' => 'Em itens, sem a entrega.', 'attrs' => $dinheiro]) ?>
    <?= Campo::texto(['nome' => 'limite_usos', 'rotulo' => 'Limite de usos', 'valor' => $v('limite_usos'), 'opcional' => true, 'erro' => $erros['limite_usos'] ?? null, 'dica' => 'Quantas vezes o cupom pode ser usado no total.', 'attrs' => ['inputmode' => 'numeric', 'maxlength' => 6]]) ?>
</div>
<?= Campo::alternador('um_por_cliente', '1 uso por cliente', 'No caixa e na mesa, a equipe informa o WhatsApp do cliente.', $v('um_por_cliente') === '1') ?>
