<?php
/** Limites por mes. Incluida por inicio.php. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Numero;

$campo = static fn (string $k): string => $enviado !== [] ? (is_string($enviado['limite'][$k] ?? null) ? $enviado['limite'][$k] : '') : (isset($config['limites'][$k]) ? Numero::dinheiroCampo($config['limites'][$k]) : '');
$marcado = static fn (string $campo, string $api, bool $salvo): bool => $enviado !== [] ? ($enviado[$campo][$api] ?? '') === '1' : $salvo;
$entrada = static fn (string $k, string $rotulo, string $dica): string => Campo::texto(['nome' => 'limite[' . $k . ']', 'rotulo' => $rotulo, 'valor' => $campo($k), 'erro' => $erros[$k] ?? null, 'dica' => $dica, 'attrs' => ['required' => false, 'inputmode' => 'decimal', 'maxlength' => 12, 'placeholder' => 'Sem limite']]); ?>
<form method="post" action="<?= $u ?>/limites" novalidate><?= $token ?>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('bell') ?>Limites gerais por mês</h2><p>Você recebe um e-mail quando o gasto passa de 80% e quando chega ao limite.</p></div><div class="form-grade">
        <?= $entrada('total', 'Todas as APIs juntas (R$)', 'Só avisa, não para nada.') ?>
        <?= Campo::texto(['nome' => 'limite_loja', 'rotulo' => 'IA do bot em cada loja (R$)', 'valor' => $enviado !== [] ? (is_string($enviado['limite_loja'] ?? null) ? $enviado['limite_loja'] : '') : ((float) $config['loja'] > 0 ? Numero::dinheiroCampo($config['loja']) : ''), 'erro' => $erros['loja'] ?? null, 'dica' => 'No limite, o bot da loja manda o link do cardápio e chama a equipe.', 'attrs' => ['required' => false, 'inputmode' => 'decimal', 'maxlength' => 12, 'placeholder' => 'Sem limite']]) ?></div></section>
    <?php foreach (CustosApi::PARAVEIS as $api => $efeito): [$nome, $icone, $faz] = CustosApi::APIS[$api]; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg($icone) ?><?= $e($nome) ?></h2><p><?= $e($faz) ?>. <?= $e($efeito) ?></p></div>
            <?= Campo::alternador('ligada[' . $api . ']', 'Usar ' . $nome, 'Desligar para o uso na hora, em todas as lojas.', $marcado('ligada', $api, !in_array($api, $config['desligadas'], true))) ?>
            <?= $entrada($api, 'Limite por mês (R$)', 'Este mês: ' . $reais($r['apis'][$api]['custo']) . '.') ?>
            <?= Campo::alternador('parar[' . $api . ']', 'Parar quando chegar ao limite', 'Volta sozinho no dia 1. Desmarcado, só avisa.', $marcado('parar', $api, in_array($api, $config['parar'], true))) ?></section>
    <?php endforeach; ?>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('bell-ring') ?>As outras só avisam</h2><p>Parar uma destas derrubaria pedidos, pagamentos ou o acesso dos clientes.</p></div><div class="form-grade">
        <?php foreach (CustosApi::APIS as $api => [$nome]): if (isset(CustosApi::PARAVEIS[$api]) || in_array($api, ['outras', 'enderecos'], true)) { continue; } ?><?= $entrada($api, $nome . ' (R$)', 'Este mês: ' . $reais($r['apis'][$api]['custo']) . '.') ?><?php endforeach; ?></div></section>
    <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar limites</button></div>
</form>
