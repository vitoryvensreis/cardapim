<?php
/**
 * Comanda da mesa ou do balcao. A mesa pode ter varias comandas (uma por pessoa): abas no topo (_comandas-mesa.php).
 * Computador: cardapio a esquerda, conta a direita. Celular/tablet: abas "Cardapio" e "Conta" + barra fixa com o total.
 * Espera: $c (ComandaService::detalhes), $cardapio, $livres, $caixaAberto, $base, $csrf, $erros, $enviado.
 */
use Cardapim\Core\Icon;
use Cardapim\Modules\Inventory\QuantidadeVenda;
use Cardapim\Services\Caixa\CaixaService;
use Cardapim\Services\Caixa\ComandaService;
use Cardapim\Shared\Numero;

$pageStyles = [...($pageStyles ?? []), 'css/balanca-caixa.css', 'css/agendamentos.css'];
$pageScripts = [...($pageScripts ?? []), 'js/complementos.js', 'js/balanca-caixa.js', 'js/imprimir-agent.js', 'js/mesa-vazia.js'];
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$r = static fn (int $c): string => Numero::reais(CaixaService::dec($c));
$p = $c['pedido'];
$url = $base . '/comandas/' . (int) $p['id'];
$agendado = !empty($p['agendado_para']);
$ativos = array_values(array_filter($c['itens'], static fn (array $i): bool => $i['cancelado_em'] === null));
$qtdItens = array_sum(array_map(static fn (array $i): int => QuantidadeVenda::contaItens(QuantidadeVenda::doBanco($i['quantidade']), (string) ($i['unidade'] ?? 'un')), $ativos));
$qtdTexto = static fn (array $i): string => QuantidadeVenda::textoDoBanco($i['quantidade'], (string) ($i['unidade'] ?? 'un'));
$servicoLigado = Numero::centavos((string) $p['servico_percentual']) > 0;
$pessoas = (int) ($p['pessoas'] ?? 0);
$desde = (int) strtotime((string) $p['criado_em']);
$minutos = max(0, (int) floor((time() - $desde) / 60));
$tempo = $minutos < 60 ? $minutos . ' min' : intdiv($minutos, 60) . 'h' . str_pad((string) ($minutos % 60), 2, '0', STR_PAD_LEFT);
// Venda no balcao aberta: aba "Entrega" e popup "Preparar pedido".
$entregaBalcao = $c['aberta'] && $p['tipo'] === 'balcao';
if ($entregaBalcao) {
    $pageStyles = [...($pageStyles ?? []), 'css/caixa-entrega.css'];
    $pageScripts = [...($pageScripts ?? []), 'js/caixa-entrega.js'];
}
if (!empty($notaFiscal)) {
    $pageStyles = [...($pageStyles ?? []), 'css/caixa-fiscal.css'];
    $pageScripts = [...($pageScripts ?? []), 'js/caixa-fiscal.js'];
}
?>
<div class="painel-page comanda-pagina" data-comanda>
    <header class="painel-cabecalho comanda-cabecalho">
        <div>
            <h1><?= $e($c['rotulo']) ?></h1>
            <p>Pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?> · aberta às <?= $e(date('H:i', $desde)) ?> (<?= $e($tempo) ?>)</p>
        </div>
        <div class="painel-acoes">
            <?php if ($c['aberta']): ?>
                <span class="etiqueta etiqueta-marca"><?= Icon::svg('utensils') ?>Conta aberta</span>
            <?php elseif ($p['status'] === 'concluido'): ?>
                <span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Conta paga</span>
            <?php else: ?>
                <span class="etiqueta etiqueta-alerta"><?= Icon::svg('circle-x') ?>Cancelada</span>
            <?php endif; ?>
            <a class="btn btn-outline btn-sm" href="<?= $e($base . '/mesas') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Mesas</a>
        </div>
    </header>
    <?php $idPedido = (int) $p['id']; $voltar = 'comanda'; require __DIR__ . '/_nota-fiscal.php'; ?>

    <?php $novaComandaUrl = $base . '/mesas/' . (int) ($p['id_mesa'] ?? 0) . '/comandas'; require __DIR__ . '/_comandas-mesa.php'; ?>

    <?php if ($c['aberta']): ?>
        <nav class="segmento comanda-abas" aria-label="Partes da comanda" data-comanda-abas hidden>
            <button type="button" data-comanda-aba="cardapio" aria-pressed="<?= $ativos === [] ? 'true' : 'false' ?>"><?= Icon::svg('book-open', 'icon-sm') ?>Cardápio</button>
            <button type="button" data-comanda-aba="conta" aria-pressed="<?= $ativos === [] ? 'false' : 'true' ?>"><?= Icon::svg('receipt', 'icon-sm') ?>Conta <span class="comanda-aba-qtd" data-regiao="aba-qtd"><?= (int) $qtdItens ?></span></button>
        </nav>
    <?php endif; ?>

    <?php if (is_array($trocoAviso ?? null)): ?>
        <div class="troco-destaque" role="status">
            <?= Icon::svg('hand-coins', 'icon-lg') ?>
            <div><span>Devolva de troco</span><strong><?= $e($r((int) $trocoAviso['troco'])) ?></strong>
                <small>O cliente entregou <?= $e($r((int) $trocoAviso['recebido'])) ?> · conta de <?= $e($r($c['total'])) ?></small></div>
        </div>
    <?php endif; ?>
    <div class="comanda-layout<?= $c['aberta'] ? '' : ' is-fechada' ?>">
        <?php if ($c['aberta']): ?>
            <section class="comanda-cardapio" aria-labelledby="titulo-cardapio" data-comanda-parte="cardapio">
                <h2 class="sr-only" id="titulo-cardapio">Cardápio</h2>
                <?php if ($agendado): ?><p class="conta-aviso">Encomenda para <?= $e(date('d/m/Y H:i', strtotime((string) $p['agendado_para']))) ?>. Remova o item para iniciar outra venda.</p><?php endif; ?>
                <?php if ($cardapio['total'] === 0): ?>
                    <div class="bloco"><div class="lista-vazia"><?= Icon::svg('package') ?><strong>O cardápio está vazio</strong><p>O gerente cadastra os produtos em Gerência, Estoque.</p></div></div>
                <?php else: ?>
                    <div class="comanda-busca">
                        <label class="busca">
                            <?= Icon::svg('search', 'icon-sm') ?>
                            <span class="sr-only">Buscar produto</span>
                            <input type="search" placeholder="Buscar produto" autocomplete="off" data-produto-busca>
                        </label>
                        <nav class="chips" aria-label="Categorias" data-produto-categorias>
                            <button type="button" aria-pressed="true" data-categoria="">Tudo</button>
                            <?php foreach ($cardapio['categorias'] as $cat): ?>
                                <button type="button" aria-pressed="false" data-categoria="<?= $e($cat['id']) ?>"><?= $e($cat['nome']) ?></button>
                            <?php endforeach; ?>
                        </nav>
                    </div>
                    <ul class="produtos-grade" data-produtos>
                        <?php foreach ($cardapio['categorias'] as $cat): foreach ($cat['produtos'] as $prod):
                            $podeAgendar = $p['tipo'] === 'balcao' && !$agendado && $ativos === [] && !empty($prod['agendavel']);
                            $podeLancar = !$agendado && ($prod['disponivel'] || $podeAgendar); ?>
                            <li data-produto-item data-categoria="<?= $e($cat['id']) ?>" data-nome="<?= $e(mb_strtolower($prod['nome'])) ?>">
                                <form method="post" action="<?= $e($url . '/itens') ?>" data-ajax>
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="produto" value="<?= (int) $prod['id'] ?>">
                                    <input type="hidden" name="quantidade" value="1">
                                    <button class="produto-botao" type="submit"<?= $podeLancar ? '' : ' disabled' ?>
                                            data-agendavel="<?= $podeAgendar ? '1' : '0' ?>" data-agenda-obrigatoria="<?= $podeAgendar && !$prod['disponivel'] ? '1' : '0' ?>" data-agenda-catalogo="<?= $e((string) json_encode($prod['agenda_catalogo'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
                                            data-produto-abrir data-produto-id="<?= (int) $prod['id'] ?>" data-produto-nome="<?= $e($prod['nome']) ?>" data-produto-centavos="<?= (int) $prod['centavos'] ?>"
                                            data-produto-unidade="<?= $e($prod['unidade']) ?>" data-produto-minimo="<?= (int) ($prod['minimo'] ?? 0) ?>"<?php if (!empty($prod['grupos'])): ?>
                                            data-produto-grupos="<?= $e((string) json_encode($prod['grupos'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"<?php endif; ?><?php if (!empty($prod['combo'])): ?>
                                            data-produto-combo="<?= $e((string) json_encode($prod['combo'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"<?php endif; ?>>
                                        <span class="produto-nome"><?= $e($prod['nome']) ?></span>
                                        <span class="produto-preco"><?= $e($prod['preco']) ?><?= !$prod['disponivel'] ? ($podeAgendar ? ' · Agendar' : ' · Acabou') : '' ?></span>
                                        <?php if ($podeLancar): ?><span class="produto-mais" aria-hidden="true"><?= Icon::svg('plus', 'icon-sm') ?></span><?php endif; ?>
                                    </button>
                                </form>
                            </li>
                        <?php endforeach; endforeach; ?>
                    </ul>
                    <p class="lista-vazia-filtro" data-produtos-nenhum hidden>Nenhum produto com esse nome.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="comanda-conta" aria-labelledby="titulo-conta" data-comanda-parte="conta">
            <div class="bloco conta" data-regiao="conta">
                <?php if ($c['aberta'] && $c['itens'] === [] && $c['pagamentos'] === [] && ComandaService::podeLiberar($p, $usuario->id)): ?><span hidden data-mesa-vazia="<?= $e($url . '/liberar') ?>"></span><?php endif; ?>
                <div class="bloco-cabecalho">
                    <h2 id="titulo-conta"><?= Icon::svg('receipt') ?>Conta</h2>
                    <?php if ($ativos !== []): ?><div class="conta-imprimir">
                        <?php if (!empty($producaoAtiva)): $novosProducao = (int) ($itensNovos ?? 0); ?>
                            <form method="post" action="<?= $e($base . '/imprimir/comanda/' . (int) $p['id']) ?>" class="form-imprimir" data-imprimir-agent>
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="modo" value="novos">
                                <button class="btn <?= $novosProducao > 0 ? 'btn-primary' : 'btn-outline' ?> btn-sm" type="submit" title="Envia os itens novos para a produção: cada item sai na impressora marcada no produto"<?= $novosProducao === 0 ? ' disabled data-sempre-desligado' : '' ?>><?= Icon::svg('chef-hat', 'icon-sm') ?><?= $novosProducao > 0 ? 'Novos itens (' . $novosProducao . ')' : 'Sem itens novos' ?></button>
                            </form>
                        <?php endif; ?>
                        <?php $acaoImprimir = $base . '/imprimir/comanda/' . (int) $p['id']; $rotuloImprimir = 'Conta'; require __DIR__ . '/_imprimir.php'; ?>
                    </div><?php endif; ?>
                </div>
                <?php if ($c['itens'] === []): ?>
                    <div class="conta-vazia">
                        <?= Icon::svg('utensils') ?>
                        <p><strong>Nenhum item ainda</strong>Toque nos produtos do cardápio para lançar.</p>
                    </div>
                <?php else: ?>
                    <ul class="conta-itens">
                        <?php foreach ($c['itens_agrupados'] as $grupo): ?>
                            <?php
                            $i = $grupo['lancamentos'][0];
                            $cancelado = $grupo['cancelado'];
                            $multiplo = count($grupo['lancamentos']) > 1;
                            ?>
                            <?php if ($grupo['tipo'] === 'combo'): ?>
                                <li class="<?= $cancelado ? 'is-cancelado' : '' ?>">
                                    <span class="conta-qtd"><?= Icon::svg('boxes', 'icon-sm') ?></span>
                                    <span class="conta-nome conta-combo-titulo"><?= $e((string) $grupo['nome']) ?><small class="conta-meta">Combo · <?= $e(date('H:i', (int) strtotime((string) $i['criado_em']))) ?><?= $i['autor'] ? ' · ' . $e((string) $i['autor']) : '' ?><?= $cancelado ? ' · Cancelado: ' . $e((string) $i['motivo_cancelamento']) : '' ?></small></span>
                                    <span class="conta-preco"><?= $e($r($grupo['total_centavos'])) ?></span>
                                    <?php if ($c['aberta'] && !$cancelado): ?>
                                        <button class="conta-cancelar" type="button" data-cancelar-item="<?= $e($url . '/itens/' . (int) $i['id'] . '/cancelar') ?>" data-item-nome="<?= $e('o ' . $grupo['nome'] . ' (combo inteiro)') ?>" aria-label="Cancelar o combo <?= $e((string) $grupo['nome']) ?>">
                                            <?= Icon::svg('x', 'icon-sm') ?>
                                        </button>
                                    <?php endif; ?>
                                </li>
                                <?php foreach ($grupo['lancamentos'] as $componente): ?>
                                    <li class="is-combo-item<?= $cancelado ? ' is-cancelado' : '' ?>">
                                        <span class="conta-qtd"><?= $e($qtdTexto($componente)) ?></span>
                                        <span class="conta-nome"><?= $e((string) $componente['nome']) ?><?php if ($componente['observacao']): ?><small><?= $e((string) $componente['observacao']) ?></small><?php endif; ?></span>
                                        <span class="conta-preco"><?= $e(Numero::reais((string) $componente['total'])) ?></span>
                                    </li>
                                <?php endforeach; ?>
                                <?php continue; ?>
                            <?php endif; ?>

                            <li class="<?= $cancelado ? 'is-cancelado' : '' ?>">
                                <span class="conta-qtd"><?= $e((string) $grupo['quantidade_texto']) ?></span>
                                <span class="conta-nome"><?= $e((string) $grupo['nome']) ?>
                                    <?php if (!empty($i['complementos_texto'])): ?><small class="item-complementos"><?= $e((string) $i['complementos_texto']) ?></small><?php endif; ?>
                                    <?php if ($i['observacao']): ?><small><?= $e((string) $i['observacao']) ?></small><?php endif; ?>
                                    <?php if (!$multiplo): ?>
                                        <small class="conta-meta"><?php if (QuantidadeVenda::porPeso((string) ($i['unidade'] ?? 'un'))): ?><?= $e(Numero::reais((string) $i['preco_unitario']) . QuantidadeVenda::sufixoPreco((string) $i['unidade'])) ?> · <?php endif; ?><?= $e(date('H:i', (int) strtotime((string) $i['criado_em']))) ?><?= $i['autor'] ? ' · ' . $e((string) $i['autor']) : '' ?><?= $cancelado ? ' · Cancelado: ' . $e((string) $i['motivo_cancelamento']) : '' ?></small>
                                    <?php endif; ?>
                                </span>
                                <span class="conta-preco"><?= $e($r($grupo['total_centavos'])) ?></span>
                                <?php if ($c['aberta'] && !$cancelado && !$multiplo): ?>
                                    <button class="conta-cancelar" type="button" data-cancelar-item="<?= $e($url . '/itens/' . (int) $i['id'] . '/cancelar') ?>" data-item-nome="<?= $e($qtdTexto($i) . ' ' . $i['nome']) ?>" aria-label="Cancelar <?= $e((string) $i['nome']) ?>">
                                        <?= Icon::svg('x', 'icon-sm') ?>
                                    </button>
                                <?php endif; ?>
                                <?php if ($multiplo): ?>
                                    <details class="conta-grupo-detalhes">
                                        <summary><?= Icon::svg('chevron-down', 'icon-sm') ?>Ver <?= count($grupo['lancamentos']) ?> lançamentos</summary>
                                        <div class="conta-grupo-lancamentos">
                                            <?php foreach ($grupo['lancamentos'] as $lancamento): ?>
                                                <div class="conta-grupo-lancamento">
                                                    <span><strong><?= $e($qtdTexto($lancamento)) ?> · <?= $e(date('H:i', (int) strtotime((string) $lancamento['criado_em']))) ?></strong><small><?= $lancamento['autor'] ? 'Lançado por ' . $e((string) $lancamento['autor']) : 'Responsável não informado' ?></small></span>
                                                    <strong><?= $e(Numero::reais((string) $lancamento['total'])) ?></strong>
                                                    <?php if ($c['aberta'] && !$cancelado): ?>
                                                        <button class="conta-cancelar" type="button" data-cancelar-item="<?= $e($url . '/itens/' . (int) $lancamento['id'] . '/cancelar') ?>" data-item-nome="<?= $e($qtdTexto($lancamento) . ' ' . $lancamento['nome']) ?>" aria-label="Cancelar lançamento de <?= $e((string) $lancamento['nome']) ?> das <?= $e(date('H:i', (int) strtotime((string) $lancamento['criado_em']))) ?>">
                                                            <?= Icon::svg('x', 'icon-sm') ?>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </details>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if (trim((string) ($p['observacao'] ?? '')) !== ''): ?>
                    <p class="conta-observacao"><?= Icon::svg('sticky-note', 'icon-sm') ?><span><strong>Observação do pedido</strong><?= nl2br($e((string) $p['observacao'])) ?></span></p>
                <?php endif; ?>

                <dl class="conta-totais">
                    <div><dt>Itens (<?= (int) $qtdItens ?>)</dt><dd><?= $e($r($c['subtotal'])) ?></dd></div>
                    <?php if ($servicoLigado || $c['servico'] > 0): ?><div><dt>Serviço (<?= $e(rtrim(rtrim(number_format((float) $p['servico_percentual'], 2, ',', ''), '0'), ',')) ?>%)</dt><dd><?= $e($r($c['servico'])) ?></dd></div><?php endif; ?>
                    <?php if ($c['desconto'] > 0): ?><div class="conta-desconto"><dt>Desconto<?= $p['motivo_desconto'] ? ' · ' . $e((string) $p['motivo_desconto']) : '' ?></dt><dd>−<?= $e($r($c['desconto'])) ?></dd></div><?php endif; ?>
                    <?php if (($c['taxa_pagamento'] ?? 0) > 0): ?><div class="conta-taxa-pagamento"><dt><?= $e((string) ($c['taxa_pagamento_rotulo'] ?: 'Taxas de pagamento')) ?></dt><dd><?= $e($r((int) $c['taxa_pagamento'])) ?></dd></div><?php endif; ?>
                    <div data-conta-taxa-entrega hidden><dt>Taxa de entrega</dt><dd data-conta-taxa-valor></dd></div>
                    <div class="conta-total"><dt>Total</dt><dd data-conta-total data-total-normal="<?= $e($r($c['total'])) ?>"><?= $e($r($c['total'])) ?></dd></div>
                    <?php if ($pessoas > 1 && $c['total'] > 0): ?><div class="conta-divisao"><dt>Dividido por <?= $pessoas ?></dt><dd><?= $e($r(intdiv($c['total'] + $pessoas - 1, $pessoas))) ?> cada</dd></div><?php endif; ?>
                    <?php if ($c['pago'] > 0): ?>
                        <div><dt>Já pago</dt><dd><?= $e($r($c['pago'])) ?></dd></div>
                        <?php if ($c['aberta']): ?><div class="conta-falta"><dt>Falta pagar</dt><dd><?= $e($r($c['restante'])) ?></dd></div><?php endif; ?>
                    <?php endif; ?>
                </dl>

                <?php if ($c['aberta']): ?>
                    <a class="btn btn-primary btn-lg btn-block conta-receber<?= $c['total'] > 0 ? '' : ' is-desligado' ?>" href="<?= $e($url . '/pagar') ?>"<?= $c['total'] > 0 ? '' : ' aria-disabled="true" tabindex="-1"' ?> data-conta-receber>
                        <?= Icon::svg('wallet', 'icon-sm') ?><span data-receber-texto data-texto-normal="<?= $agendado ? 'Receber e confirmar encomenda' : 'Receber e fechar conta' ?>"><?= $agendado ? 'Receber e confirmar encomenda' : 'Receber e fechar conta' ?></span>
                    </a>
                    <?php if (!$caixaAberto): ?><p class="conta-aviso"><?= Icon::svg('lock', 'icon-sm') ?>O caixa está fechado. <a href="<?= $e($base) ?>">Abra o caixa</a> para receber.</p><?php endif; ?>

                    <?php if ($p['tipo'] === 'balcao'): $temObs = trim((string) ($p['observacao'] ?? '')) !== ''; ?>
                        <details class="conta-mais"<?= isset($erros['observacao']) ? ' open' : '' ?>>
                            <summary><?= Icon::svg('sticky-note', 'icon-sm') ?><?= $temObs ? 'Editar observação do pedido' : 'Adicionar observação ao pedido' ?></summary>
                            <form method="post" action="<?= $e($url . '/observacao') ?>" class="conta-ajustes" novalidate data-ajax>
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <label class="campo-caixa"><span>Observação (sai na impressão)</span>
                                    <textarea name="observacao" rows="3" maxlength="<?= ComandaService::MAX_OBSERVACAO ?>" placeholder="Ex.: para viagem, embalar separado, cliente volta às 19h"<?= isset($erros['observacao']) ? ' aria-invalid="true"' : '' ?>><?= $e($enviado['observacao'] ?? (string) ($p['observacao'] ?? '')) ?></textarea></label>
                                <?php if (isset($erros['observacao'])): ?><p class="campo-erro"><?= $e($erros['observacao']) ?></p><?php endif; ?>
                                <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('save', 'icon-sm') ?>Salvar observação</button>
                            </form>
                        </details>
                        <?php require __DIR__ . '/_entrega-balcao.php'; ?>
                    <?php endif; ?>

                    <details class="conta-mais"<?= isset($erros['desconto']) || isset($erros['motivo_desconto']) || isset($erros['pessoas']) ? ' open' : '' ?>>
                        <summary><?= Icon::svg('percent', 'icon-sm') ?>Serviço, desconto e dividir a conta</summary>
                        <form method="post" action="<?= $e($url . '/ajustes') ?>" class="conta-ajustes" novalidate data-ajax>
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <label class="alternador"><span><strong>Taxa de serviço (<?= $e(rtrim(rtrim(number_format((float) ComandaService::SERVICO_PADRAO, 2, ',', ''), '0'), ',')) ?>%)</strong><small>Os 10% do garçom.</small></span>
                                <input type="checkbox" name="servico" value="1"<?= $servicoLigado ? ' checked' : '' ?>><span class="alternador-chave" aria-hidden="true"></span></label>
                            <div class="campos-linha">
                                <label class="campo-caixa"><span>Desconto (R$)</span><input name="desconto" inputmode="numeric" data-mask="money" placeholder="0,00" <?= $c['cupom'] !== '' ? 'disabled ' : '' ?>value="<?= $e($enviado['desconto'] ?? ($c['desconto'] > 0 ? Numero::dinheiroCampo((string) $p['desconto']) : '')) ?>"<?= isset($erros['desconto']) ? ' aria-invalid="true"' : '' ?>></label>
                                <label class="campo-caixa"><span>Dividir por</span><input name="pessoas" inputmode="numeric" maxlength="2" placeholder="pessoas" value="<?= $e($enviado['pessoas'] ?? ($pessoas > 0 ? (string) $pessoas : '')) ?>"<?= isset($erros['pessoas']) ? ' aria-invalid="true"' : '' ?>></label>
                            </div>
                            <label class="campo-caixa"><span>Motivo do desconto</span><input name="motivo_desconto" maxlength="140" <?= $c['cupom'] !== '' ? 'disabled ' : '' ?>placeholder="Ex.: aniversário, demora na cozinha" value="<?= $e($enviado['motivo_desconto'] ?? (string) ($p['motivo_desconto'] ?? '')) ?>"<?= isset($erros['motivo_desconto']) ? ' aria-invalid="true"' : '' ?>></label>
                            <?php foreach (['desconto', 'motivo_desconto', 'pessoas'] as $campo): if (isset($erros[$campo])): ?><p class="campo-erro"><?= $e($erros[$campo]) ?></p><?php endif; endforeach; ?>
                            <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('save', 'icon-sm') ?>Aplicar</button>
                        </form>
                    </details>

                    <?php if (!$agendado && $livres !== []): ?>
                        <details class="conta-mais">
                            <summary><?= Icon::svg('move', 'icon-sm') ?><?= $p['tipo'] === 'mesa' ? 'Trocar de mesa' : 'Levar para uma mesa' ?></summary>
                            <form method="post" action="<?= $e($url . '/transferir') ?>" class="conta-ajustes">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <label class="campo-caixa"><span>Para qual mesa?</span>
                                    <select name="mesa" required>
                                        <?php foreach ($livres as $m): ?><option value="<?= (int) $m['id'] ?>">Mesa <?= (int) $m['numero'] ?><?= $m['apelido'] ? ' · ' . $e((string) $m['apelido']) : '' ?><?= (int) $m['comandas'] > 0 ? ' (ocupada: entra como mais uma comanda)' : ' (livre)' ?></option><?php endforeach; ?>
                                    </select>
                                </label>
                                <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('move', 'icon-sm') ?>Levar a conta</button>
                            </form>
                        </details>
                    <?php endif; ?>

                    <?php if ($c['pago'] === 0): ?>
                        <details class="conta-mais conta-perigo">
                            <summary><?= Icon::svg('circle-x', 'icon-sm') ?>Cancelar comanda</summary>
                            <form method="post" action="<?= $e($url . '/cancelar') ?>" class="conta-ajustes"
                                  data-confirm="<?= count($c['irmas']) > 1 ? 'Os itens voltam para o estoque. As outras comandas da mesa continuam abertas.' : 'Os itens voltam para o estoque e a mesa fica livre.' ?>" data-confirm-titulo="Cancelar <?= $e($c['nome'] !== '' ? 'a comanda de ' . $c['nome'] : 'esta comanda') ?>?" data-confirm-acao="Cancelar comanda" data-confirm-perigo="1">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <label class="campo-caixa"><span>Motivo (opcional)</span><input name="motivo" maxlength="140" placeholder="Ex.: cliente foi embora sem consumir"></label>
                                <button class="btn btn-ghost btn-sm area-remover" type="submit"><?= Icon::svg('circle-x', 'icon-sm') ?>Cancelar comanda</button>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($c['pagamentos'] !== []): ?>
                        <h3 class="conta-subtitulo">Pagamentos</h3>
                        <ul class="caixa-linhas">
                            <?php foreach ($c['pagamentos'] as $pg): ?>
                                <li><span><strong><?= $e(CaixaService::FORMAS[$pg['forma']] ?? (string) $pg['forma']) ?></strong><small><?= $e(date('H:i', (int) strtotime((string) $pg['criado_em']))) ?><?= Numero::centavos((string) $pg['troco']) > 0 ? ' · troco ' . $e(Numero::reais((string) $pg['troco'])) : '' ?></small></span>
                                    <span class="caixa-valor"><?= $e(Numero::reais((string) $pg['valor'])) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($p['status'] === 'cancelado' && $p['motivo_cancelamento']): ?><p class="conta-aviso"><?= Icon::svg('info', 'icon-sm') ?>Motivo: <?= $e((string) $p['motivo_cancelamento']) ?></p><?php endif; ?>
                    <a class="btn btn-primary btn-block" href="<?= $e($base . '/mesas') ?>"><?= Icon::svg('armchair', 'icon-sm') ?>Voltar para as mesas</a>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <?php if ($c['aberta']): ?>
        <div class="comanda-barra" data-regiao="barra">
            <div><small><?= (int) $qtdItens ?> <?= $qtdItens === 1 ? 'item' : 'itens' ?></small><strong data-barra-total data-total-normal="<?= $e($r($c['restante'] > 0 || $c['pago'] > 0 ? $c['restante'] : $c['total'])) ?>"><?= $e($r($c['restante'] > 0 || $c['pago'] > 0 ? $c['restante'] : $c['total'])) ?></strong></div>
            <a class="btn btn-primary<?= $c['total'] > 0 ? '' : ' is-desligado' ?>" href="<?= $e($url . '/pagar') ?>"<?= $c['total'] > 0 ? '' : ' aria-disabled="true" tabindex="-1"' ?> data-conta-receber><?= Icon::svg('wallet', 'icon-sm') ?><span data-receber-texto data-texto-normal="Receber">Receber</span></a>
        </div>

        <?php if ($entregaBalcao) { require __DIR__ . '/_preparar-pedido.php'; } ?>

        <dialog class="folha" data-dialogo-produto aria-labelledby="produto-titulo">
            <form method="post" action="<?= $e($url . '/itens') ?>" class="folha-caixa" data-ajax data-form-produto>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="produto" value="" data-produto-campo>
                <div class="folha-topo">
                    <h2 id="produto-titulo" data-produto-titulo>Produto</h2>
                    <button class="folha-fechar" type="button" aria-label="Fechar" data-fechar-dialogo><?= Icon::svg('x') ?></button>
                </div>
                <div class="qtd" role="group" aria-label="Quantidade" data-qtd-bloco>
                    <button type="button" class="qtd-botao" data-qtd="-1" aria-label="Menos um"><?= Icon::svg('minus') ?></button>
                    <input class="qtd-valor" name="quantidade" value="1" inputmode="numeric" maxlength="2" aria-label="Quantidade" data-qtd-campo>
                    <button type="button" class="qtd-botao" data-qtd="1" aria-label="Mais um"><?= Icon::svg('plus') ?></button>
                </div>
                <?php // Produto vendido por quilo/litro: digita os numeros do visor da balanca (8 4 6 -> 0,846). ?>
                <div class="campo-peso" data-peso-bloco hidden>
                    <div class="balanca-pdv" data-balanca-pdv hidden>
                        <label class="balanca-pdv-opcao">
                            <input type="checkbox" data-balanca-automatica checked>
                            <span>Usar balança</span>
                        </label>
                        <span class="balanca-pdv-selo" data-balanca-selo role="status">Conectando...</span>
                    </div>
                    <label class="campo-caixa"><span data-peso-rotulo>Peso (kg)</span>
                        <input name="quantidade" inputmode="numeric" autocomplete="off" placeholder="0,000" data-mask="peso" data-peso-campo disabled aria-describedby="peso-ajuda balanca-status">
                    </label>
                    <p class="campo-peso-ajuda" id="peso-ajuda" data-peso-ajuda>Digite só os números da balança: 8 4 6 vira 0,846.</p>
                    <p class="balanca-pdv-status" id="balanca-status" data-balanca-status role="status" aria-live="polite" hidden></p>
                </div>
                <fieldset class="agenda-campos" data-caixa-agenda hidden>
                    <legend>Agendar encomenda</legend>
                    <label class="alternador"><span><strong>Agendar para outra data</strong><small>O estoque será baixado ao iniciar o preparo.</small></span><input type="checkbox" data-agenda-opcao><span class="alternador-chave" aria-hidden="true"></span></label>
                    <input type="hidden" name="agendar" value="0" data-agenda-valor>
                    <div class="agenda-campos" data-agenda-dados hidden>
                        <label class="campo-caixa"><span>Data</span><input type="date" name="agenda_data" disabled></label>
                        <label class="campo-caixa"><span>Horário</span><input type="time" name="agenda_hora" disabled></label>
                        <label class="campo-caixa"><span>Nome do cliente</span><input name="agenda_nome" maxlength="80" autocomplete="off" disabled></label>
                        <label class="campo-caixa"><span>WhatsApp com DDD</span><input name="agenda_whatsapp" type="tel" maxlength="20" autocomplete="off" disabled></label>
                    </div>
                </fieldset>
                <div class="produto-comps" data-produto-grupos hidden></div>
                <p class="campo-peso-ajuda texto-alerta" role="alert" data-grupos-erro hidden></p>
                <label class="campo-caixa"><span>Observação (opcional)</span><input name="observacao" maxlength="140" placeholder="Ex.: sem cebola, bem passado" autocomplete="off"></label>
                <button class="btn btn-primary btn-lg btn-block" type="submit" data-produto-lancar>Lançar</button>
            </form>
        </dialog>

        <dialog class="folha" data-dialogo-cancelar aria-labelledby="cancelar-titulo">
            <form method="post" action="" class="folha-caixa" data-ajax data-form-cancelar>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <div class="folha-topo">
                    <h2 id="cancelar-titulo">Cancelar <span data-cancelar-nome></span>?</h2>
                    <button class="folha-fechar" type="button" aria-label="Fechar" data-fechar-dialogo><?= Icon::svg('x') ?></button>
                </div>
                <p class="texto-suave">O item sai da conta e os ingredientes voltam para o estoque.</p>
                <fieldset class="escolhas escolhas-compactas">
                    <legend>Motivo</legend>
                    <?php foreach (['Lançado errado', 'Cliente desistiu', 'Demorou demais', 'Acabou na cozinha'] as $i => $motivo): ?>
                        <label class="escolha"><input type="radio" name="motivo" value="<?= $e($motivo) ?>"<?= $i === 0 ? ' checked' : '' ?>><span><?= $e($motivo) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <button class="btn btn-wine btn-block" type="submit"><?= Icon::svg('x', 'icon-sm') ?>Cancelar item</button>
            </form>
        </dialog>
    <?php endif; ?>

    <div class="impressao" aria-hidden="true">
        <p class="impressao-titulo"><?= $e((string) $restaurante['nome']) ?></p>
        <p><?= $e($c['rotulo']) ?> · Pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?> · <?= $e(date('d/m/Y H:i')) ?></p>
        <table>
            <?php foreach ($ativos as $i): ?><tr><td><?= $e($qtdTexto($i)) ?> <?= $e((string) $i['nome']) ?><?php if (QuantidadeVenda::porPeso((string) ($i['unidade'] ?? 'un'))): ?> (<?= $e(Numero::reais((string) $i['preco_unitario']) . QuantidadeVenda::sufixoPreco((string) $i['unidade'])) ?>)<?php endif; ?></td><td><?= $e(Numero::reais((string) $i['total'])) ?></td></tr><?php endforeach; ?>
            <tr class="impressao-linha"><td>Itens</td><td><?= $e($r($c['subtotal'])) ?></td></tr>
            <?php if ($c['servico'] > 0): ?><tr><td>Serviço</td><td><?= $e($r($c['servico'])) ?></td></tr><?php endif; ?>
            <?php if ($c['desconto'] > 0): ?><tr><td>Desconto</td><td>−<?= $e($r($c['desconto'])) ?></td></tr><?php endif; ?>
            <?php if (($c['taxa_pagamento'] ?? 0) > 0): ?><tr><td><?= $e((string) ($c['taxa_pagamento_rotulo'] ?: 'Taxas de pagamento')) ?></td><td><?= $e($r((int) $c['taxa_pagamento'])) ?></td></tr><?php endif; ?>
            <tr class="impressao-total"><td>Total</td><td><?= $e($r($c['total'])) ?></td></tr>
            <?php if ($pessoas > 1 && $c['total'] > 0): ?><tr><td>Por pessoa (<?= $pessoas ?>)</td><td><?= $e($r(intdiv($c['total'] + $pessoas - 1, $pessoas))) ?></td></tr><?php endif; ?>
        </table>
        <?php if (trim((string) ($p['observacao'] ?? '')) !== ''): ?><p>Observação: <?= $e((string) $p['observacao']) ?></p><?php endif; ?>
        <p>Não é documento fiscal.</p>
    </div>
</div>
