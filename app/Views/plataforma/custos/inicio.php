<?php
/** Custos das APIs (adm): resumo, por loja, limites e precos. Espera: $aba, $mes, $r, $config, $desde, $nomes, $alertas, $precos, $itens, $erros, $erroGeral, $enviado, $csrf. */
use Cardapim\Controllers\Plataforma\CustosController;
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Numero;

require __DIR__ . '/_apoio.php';
$u = '/painel/custos';
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$atual = $mes === date('Y-m');
$limiteTotal = (float) ($config['limites']['total'] ?? 0);
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><h1>Custos das APIs</h1><p>Quanto cada serviço externo gasta. Valores estimados pelo uso; a cobrança certa é a de cada provedor.</p></div></header>
    <nav class="influ-abas" aria-label="Áreas dos custos"><?php foreach (CustosController::ABAS as $k => $rotulo): ?><a href="<?= $u ?>?aba=<?= $k ?><?= $atual ? '' : '&amp;mes=' . $e($mes) ?>"<?= $aba === $k ? ' aria-current="page"' : '' ?>><?= $rotulo ?></a><?php endforeach; ?></nav>
    <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
    <?php foreach ($alertas as $a): ?><div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><strong><?= $a['nivel'] === 100 ? 'Limite atingido' : 'Perto do limite' ?></strong><p><?= $e($a['texto']) ?></p></div></div><?php endforeach; ?>
    <?php if ($r['sem_preco'] !== [] && $aba !== 'precos'): ?><div class="notice notice-warning"><?= Icon::svg('tag') ?><div><strong>Falta o preço de <?= $e(implode(', ', array_map($recurso, $r['sem_preco']))) ?></strong><p>Esse uso está contando como zero. <a href="<?= $u ?>?aba=precos">Informar o preço</a></p></div></div><?php endif; ?>

    <?php if ($aba === 'resumo' || $aba === 'lojas'): ?>
        <form method="get" action="<?= $u ?>" class="influ-campo custos-mes"><input type="hidden" name="aba" value="<?= $aba ?>"><label><span>Mês</span><input type="month" name="mes" value="<?= $e($mes) ?>" max="<?= date('Y-m') ?>"></label><button class="btn btn-outline btn-sm" type="submit">Ver</button><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar?mes=<?= $e($mes) ?>"><?= Icon::svg('download', 'icon-sm') ?>Planilha</a></form>
    <?php endif; ?>

    <?php if ($aba === 'resumo'): ?>
        <ul class="influ-numeros">
            <li class="is-forte"><span><?= $atual ? 'Gasto até agora' : 'Gasto do mês' ?></span><strong><?= $e($reais($r['total'])) ?></strong><small><?= $r['fixo'] > 0 ? $e($reais($r['variavel']) . ' de uso e ' . $reais($r['fixo']) . ' fixos') : 'Em ' . $e($nomeMes($mes)) ?></small></li>
            <?php if ($atual): ?><li><span>Previsão para o mês</span><strong><?= $e($reais($r['previsao'])) ?></strong><small>Pela média por dia até hoje</small></li><?php endif; ?>
            <li><span>Chamadas</span><strong><?= $n($r['chamadas']) ?></strong><small><?= $r['erros'] > 0 ? $n($r['erros']) . ' com erro' : 'Nenhuma com erro' ?></small></li>
            <li><span>Limite do mês</span><strong><?= $limiteTotal > 0 ? $e($reais($limiteTotal)) : 'Sem limite' ?></strong><?php if ($limiteTotal > 0): ?><progress class="custos-barra<?= $r['total'] >= $limiteTotal * .8 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, (int) round($r['total'] / $limiteTotal * 100)) ?>"><?= (int) round($r['total'] / $limiteTotal * 100) ?>%</progress><?php else: ?><small><a href="<?= $u ?>?aba=limites">Definir limite</a></small><?php endif; ?></li>
        </ul>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('list') ?>Por API</h2></div>
            <ul class="influ-lista custos-lista"><?php $lista = CustosApi::APIS; uksort($lista, static fn (string $a, string $b): int => [$r['apis'][$b]['custo'] + $r['apis'][$b]['fixo'], $r['apis'][$b]['chamadas']] <=> [$r['apis'][$a]['custo'] + $r['apis'][$a]['fixo'], $r['apis'][$a]['chamadas']]);
            foreach ($lista as $api => [$nome, $icone, $faz]): $x = $r['apis'][$api]; $lim = (float) ($config['limites'][$api] ?? 0); if ($api === 'outras' && $x['chamadas'] === 0) { continue; } ?>
                <li><span><strong><?= Icon::svg($icone, 'icon-sm') ?><?= $e($nome) ?></strong><small><?= $e($faz) ?></small><small><?= $e($uso($api, $x)) ?></small></span>
                    <span class="custos-valor"><strong><?= $e($reais($x['custo'] + $x['fixo'])) ?></strong><?php if ($lim > 0): ?><progress class="custos-barra<?= $x['custo'] >= $lim * .8 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, (int) round($x['custo'] / $lim * 100)) ?>"><?= (int) round($x['custo'] / $lim * 100) ?>%</progress><small>Limite de <?= $e($reais($lim)) ?></small><?php elseif ($x['fixo'] > 0): ?><small><?= $e($reais($x['fixo'])) ?> fixos</small><?php endif; ?></span>
                    <span class="influ-acoes"><?= isset(CustosApi::PARAVEIS[$api]) ? $situacao($api) : '' ?><a class="btn btn-outline btn-sm" href="<?= $u ?>/api/<?= $api ?>?mes=<?= $e($mes) ?>">Detalhes<span class="sr-only"> de <?= $e($nome) ?></span></a></span></li>
            <?php endforeach; ?></ul></section>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('chart-column') ?>Gasto por dia</h2></div>
            <?php if ($r['variavel'] <= 0): ?><div class="lista-vazia"><?= Icon::svg('chart-column') ?><strong>Nenhum gasto em <?= $e($nomeMes($mes)) ?></strong></div>
            <?php else: $barras = $grafico($r['dias'], $mes); $graficoTitulo = 'Gasto por dia em ' . $nomeMes($mes); $graficoValor = static fn (int $v): string => ''; require dirname(__DIR__, 2) . '/gerencia/visao-geral/_barras.php'; endif; ?></section>
        <p class="texto-suave">As respostas em texto do bot incluem o histórico guardado. O resto conta desde <?= date('d/m/Y', (int) strtotime($desde)) ?>.</p>

    <?php elseif ($aba === 'lojas'): ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>Gasto por loja em <?= $e($nomeMes($mes)) ?></h2><p>O limite vale para a IA do bot (textos e áudios). Em branco, vale o limite geral<?= (float) $config['loja'] > 0 ? ' de ' . $e(Numero::reais($config['loja'])) : ', que hoje é sem limite' ?>. Zero deixa esta loja sem limite.</p></div>
            <?php if ($r['lojas'] === []): ?><div class="lista-vazia"><?= Icon::svg('store') ?><strong>Nenhum uso neste mês</strong></div><?php else: ?>
            <ul class="influ-lista custos-lista"><?php foreach ($r['lojas'] as $id => $l): arsort($l['apis']); $lim = (float) ($config['lojas'][$id] ?? $config['loja']); ?>
                <li><span><strong><?= $e($nomeLoja($id)) ?></strong><small><?= $n($l['chamadas']) ?> chamadas</small><small><?= $e(implode(' · ', array_map(static fn (string $a, float $v): string => CustosApi::APIS[$a][0] . ' ' . CustosApi::reais($v), array_keys(array_filter($l['apis'])), array_filter($l['apis']))) ?: 'Só chamadas sem custo') ?></small></span>
                    <span class="custos-valor"><strong><?= $e($reais($l['custo'])) ?></strong><?php if ($id > 0 && $lim > 0): ?><progress class="custos-barra<?= $l['ia'] >= $lim * .8 ? ' is-alta' : '' ?>" max="100" value="<?= min(100, (int) round($l['ia'] / $lim * 100)) ?>"><?= (int) round($l['ia'] / $lim * 100) ?>%</progress><small>IA: <?= $e($reais($l['ia'])) ?> de <?= $e($reais($lim)) ?></small><?php endif; ?></span>
                    <?php if ($id > 0 && isset($nomes[$id])): ?><form class="influ-campo" method="post" action="<?= $u ?>/lojas/<?= $id ?>"><?= $token ?><label><span>Limite por mês<span class="sr-only"> de <?= $e($nomeLoja($id)) ?></span></span><input name="limite" inputmode="decimal" maxlength="12" placeholder="Geral" value="<?= isset($config['lojas'][$id]) ? $e(Numero::dinheiroCampo($config['lojas'][$id])) : '' ?>"></label><button class="btn btn-outline btn-sm" type="submit">Salvar</button></form><?php endif; ?></li>
            <?php endforeach; ?></ul><?php endif; ?></section>

    <?php elseif ($aba === 'limites'):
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

    <?php else:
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
    <?php endif; ?>
</div>
