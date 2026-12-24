<?php
/**
 * Influenciadores do restaurante. Desligado: convite, oferta e simulacao. Ligado: numeros, pedidos, parcerias, vendas e faturas.
 * Espera: $programa, $config, $tarifas, $parcerias, $faturas, $vendas, $mes, $erros, $erroGeral, $enviado, $base, $csrf.
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Numero;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = Programa::valores($programa, $enviado);
$ligado = (int) $programa['ativo'] === 1;
$url = $base . '/influenciadores';
$cent = static fn (mixed $x): int => Numero::centavos((string) $x);
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$pedidos = array_filter($parcerias, static fn (array $p): bool => $p['status'] === 'pedido');
$outras = array_filter($parcerias, static fn (array $p): bool => !in_array($p['status'], ['pedido', 'recusada'], true));
$soma = static fn (string $k): int => array_sum(array_map(static fn (array $l): int => $cent($l[$k]), $vendas));
$formaAtual = $v('forma_cobranca') !== '' ? $v('forma_cobranca') : 'pix';
$aberta = array_values(array_filter($faturas, static fn (array $f): bool => $f['status'] === 'pendente'))[0] ?? null;
?>
<div class="painel-page">
    <?php if (!$ligado): ?>
        <section class="influ-hero" aria-labelledby="influ-titulo">
            <div>
                <h1 id="influ-titulo">Venda muito mais <em>com quem já tem público.</em></h1>
                <p>Influenciadores da região divulgam seu cupom. Você só paga comissão quando a venda acontece.</p>
                <ol class="influ-passos"><li><b>1</b>Você define o desconto e a comissão</li><li><b>2</b>Aprova quem pode divulgar</li><li><b>3</b>Paga uma fatura por mês, só do que vendeu</li></ol>
                <a class="btn btn-primary" href="#influ-oferta">Montar minha oferta <?= Icon::svg('arrow-down', 'icon-sm') ?></a>
            </div>
            <div class="influ-grafico" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><span><?= Icon::svg('trending-up') ?></span></div>
        </section>
    <?php else: ?>
        <header class="painel-cabecalho">
            <div><h1>Influenciadores</h1><p>Quem divulga seu restaurante e quanto cada um vendeu.</p></div>
            <span class="etiqueta <?= $programa['funcionando'] ? 'etiqueta-ok' : 'etiqueta-atencao' ?>"><?= Icon::svg($programa['funcionando'] ? 'circle-check' : 'circle-pause') ?><?= $programa['funcionando'] ? 'Programa ligado' : 'Programa pausado' ?></span>
        </header>
    <?php endif; ?>

    <?php if ($programa['fatura_atrasada'] !== null || $aberta !== null): $f = $programa['fatura_atrasada'] ?? $aberta; $atrasada = $programa['fatura_atrasada'] !== null; $estorno = ($f['status'] ?? '') === 'estornada'; ?>
        <div class="notice <?= $atrasada ? 'notice-warning' : 'notice-info' ?>" role="<?= $atrasada ? 'alert' : 'status' ?>"><?= Icon::svg($atrasada ? 'triangle-exclamation-point' : 'receipt') ?>
            <div><strong><?= $atrasada ? ($estorno ? 'Os cupons estão parados: o pagamento da fatura foi estornado' : 'Os cupons estão parados: a fatura venceu') : 'Fatura em aberto' ?></strong><p><?= $e(Numero::reais((string) $f['total'])) ?>, vencimento em <?= date('d/m/Y', (int) strtotime((string) $f['vencimento'])) ?>.<?= $estorno ? ' Fale com o suporte para acertar. O resto do sistema continua normal.' : ($atrasada ? ' Pagou, volta sozinho. O resto do sistema continua normal.' : '') ?></p>
            <?php if (!empty($f['link']) && !$estorno): ?><a class="btn btn-primary btn-sm" href="<?= $e((string) $f['link']) ?>" target="_blank" rel="noopener noreferrer">Pagar agora</a><?php endif; ?></div></div>
    <?php endif; ?>

    <?php if ($ligado): ?>
        <ul class="influ-numeros" aria-label="Números de <?= $e(Faturas::mes($mes)) ?>">
            <li><span>Vendas com cupom</span><strong><?= count(array_filter($vendas, static fn (array $l): bool => $l['tipo'] === 'comissao')) ?></strong></li>
            <li><span>Valor vendido</span><strong><?= $e(Numero::reais(Desconto::dec(max(0, $soma('venda'))))) ?></strong></li>
            <li><span>Comissão do mês</span><strong><?= $e(Numero::reais(Desconto::dec(max(0, $soma('valor'))))) ?></strong></li>
        </ul>
        <?php if ($pedidos !== []): ?>
            <section class="bloco influ-pedidos" aria-labelledby="influ-pedidos"><div class="bloco-cabecalho"><h2 id="influ-pedidos"><?= Icon::svg('user-plus') ?>Querem divulgar você</h2></div>
                <ul class="influ-lista"><?php foreach ($pedidos as $p): ?><li>
                    <span><strong><?= $e((string) $p['influenciador']) ?></strong><small><?= $e((string) $p['rede']) ?> · cupom <?= $e((string) $p['codigo']) ?></small><?php if ($p['alerta'] !== null): ?><small class="influ-alerta"><?= Icon::svg('triangle-exclamation-point', 'icon-sm') ?><?= $e((string) $p['alerta']) ?></small><?php endif; ?></span>
                    <span class="influ-acoes"><a class="btn btn-primary btn-sm" href="<?= $e($url . '/' . (int) $p['id']) ?>">Analisar</a></span></li><?php endforeach; ?></ul></section>
        <?php endif; ?>
        <section class="bloco" aria-labelledby="influ-parcerias"><div class="bloco-cabecalho"><h2 id="influ-parcerias"><?= Icon::svg('users') ?>Parcerias</h2></div>
            <?php if ($outras === []): ?><div class="lista-vazia"><?= Icon::svg('users') ?><strong>Nenhuma parceria ainda</strong><p>Seu restaurante já aparece para os influenciadores. Quando alguém pedir, avisamos por e-mail e aqui.</p></div>
            <?php else: ?><ul class="influ-lista"><?php foreach ($outras as $p): ?><li>
                <span><strong><?= $e((string) $p['influenciador']) ?> · <?= $e((string) $p['codigo']) ?></strong><small><?= (int) $p['vendas'] === 1 ? '1 venda' : (int) $p['vendas'] . ' vendas' ?>, <?= $e(Numero::reais((string) $p['vendido'])) ?> vendidos, <?= $e(Numero::reais((string) $p['comissao'])) ?> de comissão</small></span>
                <span class="influ-acoes"><span class="etiqueta <?= $p['status'] === 'ativa' ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $e(Parcerias::STATUS[$p['status']]) ?></span><a class="btn btn-outline btn-sm" href="<?= $e($url . '/' . (int) $p['id']) ?>">Abrir</a></span></li><?php endforeach; ?></ul><?php endif; ?></section>
        <section class="bloco" aria-labelledby="influ-vendas"><div class="bloco-cabecalho"><h2 id="influ-vendas"><?= Icon::svg('receipt-text') ?>Vendas de <?= $e(Faturas::mes($mes)) ?></h2>
            <form method="get" class="influ-mes"><label><span class="sr-only">Mês</span><input type="month" name="mes" value="<?= $e($mes) ?>" max="<?= date('Y-m') ?>"></label><button class="btn btn-outline btn-sm" type="submit">Ver</button></form></div>
            <?php $contestavel = true; require __DIR__ . '/_vendas.php'; ?></section>
    <?php endif; ?>

    <?php if ($faturas !== []): ?>
        <section class="bloco" aria-labelledby="influ-faturas"><div class="bloco-cabecalho"><h2 id="influ-faturas"><?= Icon::svg('receipt') ?>Faturas</h2></div>
            <ul class="influ-lista"><?php foreach ($faturas as $f): ?><li><span><strong><?= $e(ucfirst(Faturas::mes((string) $f['competencia']))) ?></strong><small>Comissões <?= $e(Numero::reais((string) $f['comissoes'])) ?><?= $cent($f['taxa_plataforma']) > 0 ? ' + taxa ' . $e(Numero::reais((string) $f['taxa_plataforma'])) : '' ?><?= $cent($f['tarifa']) > 0 ? ' + tarifa do Asaas ' . $e(Numero::reais((string) $f['tarifa'])) : '' ?> · vence <?= date('d/m/Y', (int) strtotime((string) $f['vencimento'])) ?></small></span>
                <span class="influ-acoes"><strong><?= $e(Numero::reais((string) $f['total'])) ?></strong><span class="etiqueta <?= $f['status'] === 'paga' ? 'etiqueta-ok' : ($f['status'] === 'pendente' ? 'etiqueta-atencao' : 'etiqueta-neutra') ?>"><?= $e(Faturas::STATUS[$f['status']]) ?></span>
                <?php if ($f['status'] === 'pendente' && !empty($f['link'])): ?><a class="btn btn-primary btn-sm" href="<?= $e((string) $f['link']) ?>" target="_blank" rel="noopener noreferrer">Pagar</a><?php endif; ?></span></li><?php endforeach; ?></ul></section>
    <?php endif; ?>

    <?php if ($programa['liberado']): ?>
    <form id="influ-oferta" method="post" action="<?= $e($url) ?>" novalidate data-influ-oferta data-taxa="<?= $e((string) $config['taxa']) ?>" data-tarifas="<?= $e((string) json_encode(array_intersect_key($tarifas, Programa::FORMAS), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)) ?>">
        <?= $token ?>
        <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
        <div class="influ-colunas">
            <section class="bloco" aria-labelledby="influ-of"><div class="bloco-cabecalho"><h2 id="influ-of"><?= Icon::svg('ticket-percent') ?><?= $ligado ? 'Sua oferta' : 'Monte sua oferta' ?></h2><p><?= $ligado ? 'Vale para as próximas parcerias. Para mudar uma que já existe, abra a parceria.' : 'É o que os influenciadores veem. Você pode mudar para cada um.' ?></p></div>
                <?php require __DIR__ . '/_oferta.php'; ?></section>
            <section class="bloco influ-simulacao" aria-labelledby="influ-sim"><div class="bloco-cabecalho"><h2 id="influ-sim"><?= Icon::svg('calculator') ?>Quanto vai custar</h2><p>Simulação do mês. Mude os números e veja.</p></div>
                <div class="form-grade">
                    <?= Campo::texto(['nome' => 'sim_vendas', 'rotulo' => 'Vendas com cupom', 'valor' => $v('sim_vendas') !== '' ? $v('sim_vendas') : '50', 'attrs' => ['inputmode' => 'numeric', 'maxlength' => 5]]) ?>
                    <?= Campo::texto(['nome' => 'sim_ticket', 'rotulo' => 'Valor de cada venda', 'valor' => $v('sim_ticket') !== '' ? $v('sim_ticket') : '60,00', 'attrs' => ['inputmode' => 'numeric', 'data-mask' => 'money']]) ?>
                </div>
                <fieldset class="influ-tipo influ-forma" id="campo-forma_cobranca"><legend>Como quer pagar a fatura</legend><?php foreach (Programa::FORMAS as $k => $rotulo): ?><label><input type="radio" name="forma_cobranca" value="<?= $k ?>"<?= $formaAtual === $k ? ' checked' : '' ?>><span><?= $rotulo ?></span></label><?php endforeach; ?></fieldset>
                <?php if (isset($erros['forma_cobranca'])): ?><p class="field-msg influ-erro" role="alert"><?= $e($erros['forma_cobranca']) ?></p><?php endif; ?>
                <dl class="influ-conta" aria-live="polite">
                    <div><dt>Você vende</dt><dd data-sim="vendido"></dd></div><div><dt>Desconto dos clientes</dt><dd>− <span data-sim="desconto"></span></dd></div>
                    <div><dt>Comissão dos influenciadores</dt><dd data-sim="comissao"></dd></div><?php if ((float) $config['taxa'] > 0): ?><div><dt>Taxa do programa (<?= $e(Desconto::rotulo('percentual', (string) $config['taxa'])) ?>)</dt><dd data-sim="taxa"></dd></div><?php endif; ?>
                    <div><dt>Tarifa do Asaas</dt><dd data-sim="tarifa"></dd></div><div class="is-total"><dt>Fatura do mês</dt><dd data-sim="fatura"></dd></div><div class="is-sobra"><dt>Fica para você</dt><dd data-sim="sobra"></dd></div>
                </dl>
                <p class="influ-nota">Estimativa. A fatura sai no começo do mês e vence no dia <?= (int) $config['vencimento_dia'] ?>. Abaixo de R$ 5,00, soma no mês seguinte.</p>
                <?php if (!$ligado): ?>
                    <label class="influ-termos" id="campo-termos"><input type="checkbox" name="termos" value="1"<?= $v('termos') === '1' ? ' checked' : '' ?>><span>Vi a simulação e aceito os <a href="<?= $e(Programa::url('/termos')) ?>" target="_blank" rel="noopener">termos do programa</a>.</span></label>
                    <?php if (isset($erros['termos'])): ?><p class="field-msg influ-erro" role="alert"><?= $e($erros['termos']) ?></p><?php endif; ?>
                <?php endif; ?>
                <button class="btn btn-primary btn-lg btn-block" type="submit"><?= Icon::svg($ligado ? 'save' : 'trending-up', 'icon-sm') ?><?= $ligado ? 'Salvar oferta' : 'Ligar e vender mais' ?></button>
            </section>
        </div>
    </form>
    <?php endif; ?>
    <?php if ($ligado): ?>
        <form method="post" action="<?= $e($url) ?>/desligar" data-confirm="Os cupons dos influenciadores param na hora. As comissões já geradas continuam na próxima fatura." data-confirm-titulo="Desligar o programa?" data-confirm-acao="Desligar" data-confirm-perigo="1"><?= $token ?><button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('power', 'icon-sm') ?>Desligar o programa</button></form>
    <?php endif; ?>
</div>
