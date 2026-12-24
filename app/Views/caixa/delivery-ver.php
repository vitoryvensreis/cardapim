<?php
/**
 * Pedido do delivery no caixa: o que fazer agora (aceitar, pronto, despachar para o motoqueiro, entregue) e os dados.
 * $troca (opcional): opcoes do "Trocar forma de pagamento" (pagamento pendente, fora do iFood; no caixa o Pix so registra).
 * Espera: $d (DeliveryService::detalhes), $entregadores, $caixaAberto, $gestor, $base, $csrf, $restaurante,
 * $voltarEtapa (DeliveryService::opcaoVoltar: "Voltar para ..." ou o motivo de nao poder voltar),
 * $abrirConfirmarPix (opcional): abre sozinho o popup "Confirmar pagamento Pix" (logo depois do aceite),
 * $ifood (null ou ['dados' => ifood_dados, 'conectado' => bool] para pedido do iFood).
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Ifood\IfoodAcoes;
use Cardapim\Services\Ifood\PedidoIfood;
use Cardapim\Services\Pedidos\StatusPedido;
use Cardapim\Shared\Numero;
use Cardapim\Shared\Validation\Documento;

$pageScripts = [...($pageScripts ?? []), 'js/imprimir-agent.js'];
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$p = $d['pedido'];
$url = $base . '/delivery/' . (int) $p['id'];
$status = (string) $p['status'];
$agendamento = !empty($p['agendado_para']);
$aguardaAgenda = $agendamento && empty($p['agendamento_liberado_em']);
$entrega = $p['tipo'] === 'entrega';
$emAndamento = !in_array($status, ['concluido', 'cancelado'], true);
$total = Numero::centavos((string) $p['total']);
$troco = $p['forma_pagamento'] === 'dinheiro' && $p['troco_para'] !== null ? Numero::centavos((string) $p['troco_para']) - $total : 0;
$endereco = trim(implode(', ', array_filter([(string) $p['entrega_logradouro'] . ($p['entrega_numero'] ? ', ' . $p['entrega_numero'] : ''), (string) ($p['entrega_complemento'] ?? ''), (string) ($p['entrega_bairro'] ?? ''), (string) ($p['entrega_cidade'] ?? '')])));
$mapa = $p['entrega_latitude'] !== null
    ? 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string) $p['entrega_latitude']) . '&mlon=' . rawurlencode((string) $p['entrega_longitude']) . '#map=18/' . $p['entrega_latitude'] . '/' . $p['entrega_longitude']
    : 'https://www.openstreetmap.org/search?query=' . rawurlencode($endereco);
$etapas = $entrega ? ['recebido' => 'Recebido', 'em_preparo' => 'Em preparo', 'pronto' => 'Pronto', 'saiu_entrega' => 'Saiu', 'concluido' => 'Entregue']
    : ['recebido' => 'Recebido', 'em_preparo' => 'Em preparo', 'pronto' => 'Pronto', 'concluido' => 'Retirado'];
if ($agendamento) {
    $etapas = ['recebido' => 'Recebido', 'agendado' => 'Agendado'] + $etapas;
}
$ordem = array_keys($etapas);
$posicao = array_search($status, $ordem, true);
$ifood ??= null;
$doIfood = $ifood !== null;
$ifoodDados = $ifood['dados'] ?? [];
$entregaIfood = $doIfood && $p['ifood_entregue_por'] === 'ifood';
$cancelando = $doIfood && ($ifoodDados['cancelamento'] ?? null) === 'solicitado';
$formaTexto = $doIfood && !empty($ifoodDados['pagamento']) ? (string) $ifoodDados['pagamento'] : StatusPedido::forma((string) $p['forma_pagamento'], (string) $p['tipo']);
if ($doIfood && $status === 'cancelado' && str_starts_with($formaTexto, 'Cobrar na')) {
    $formaTexto = 'Nada a cobrar: o pedido foi cancelado.';
}
// Pedido do cliente ja respondido (aqui ou no iFood) ou vencido: o aviso "Responda ate..." nao vale mais.
$avisosIfood = $ifoodDados['avisos'] ?? [];
if (!\Cardapim\Services\Ifood\NegociacaoIfood::aberta(is_array($ifoodDados['negociacao'] ?? null) ? $ifoodDados['negociacao'] : [])) {
    $avisosIfood = array_filter($avisosIfood, static fn ($a): bool => !str_contains((string) $a, 'Responda no pedido até'));
}
$doCaixa = StatusPedido::doCaixa($p);
if ($doCaixa && $p['pagamento_status'] === 'pago') {
    // Pago no caixa na hora: o entregador nao cobra nada.
    $formaTexto = 'Pago no caixa (' . (['pix_entrega' => 'Pix', 'dinheiro' => 'Dinheiro', 'debito' => 'Débito', 'credito' => 'Crédito'][(string) $p['forma_pagamento']] ?? 'pago') . ')';
}
$minutos = max(0, (int) floor((time() - (int) strtotime((string) $p['criado_em'])) / 60));
// Pix pela chave do restaurante ainda nao confirmado: a equipe pede o comprovante e confirma (popup "Confirmar pagamento Pix").
$pixConferir = \Cardapim\Services\Caixa\DeliveryService::pixParaConferir($p);
$whatsCliente = preg_replace('/\D/', '', (string) ($p['cliente_whatsapp'] ?? '')) ?? '';
$whatsCliente = strlen($whatsCliente) >= 10 ? 'https://wa.me/' . (strlen($whatsCliente) <= 11 ? '55' : '') . $whatsCliente : '';
if (!empty($notaFiscal)) {
    $pageStyles = [...($pageStyles ?? []), 'css/caixa-fiscal.css'];
    $pageScripts = [...($pageScripts ?? []), 'js/caixa-fiscal.js'];
}
?>
<div class="painel-page delivery-pedido" data-regiao="pagina-pedido">
    <header class="painel-cabecalho">
        <div>
            <h1>Pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?></h1>
            <p><?php if ($doIfood): ?><span class="etiqueta etiqueta-ifood"><?= Icon::svg('shopping-bag') ?>iFood<?= $p['ifood_display_id'] ? ' #' . $e((string) $p['ifood_display_id']) : '' ?></span> <?php endif; ?><?php if ($doCaixa): ?><span class="etiqueta etiqueta-ifood selo-caixa"><?= Icon::svg('monitor') ?>Feito no caixa</span> <?php endif; ?><?= $entrega ? ($entregaIfood ? 'Entrega pelo iFood' : 'Entrega') : 'Retirada no local' ?> · feito às <?= $e(date('H:i', (int) strtotime((string) $p['criado_em']))) ?><?= $emAndamento ? ' (' . ($minutos < 60 ? $minutos . ' min' : intdiv($minutos, 60) . 'h' . str_pad((string) ($minutos % 60), 2, '0', STR_PAD_LEFT)) . ')' : '' ?></p>
        </div>
        <div class="painel-acoes">
            <?php $acaoImprimir = $base . '/imprimir/pedido/' . (int) $p['id']; $rotuloImprimir = 'Imprimir'; require __DIR__ . '/_imprimir.php'; ?>
            <a class="btn btn-outline btn-sm" href="<?= $e($base . '/delivery') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Delivery</a>
        </div>
    </header>
    <?php $idPedido = (int) $d['pedido']['id']; $voltar = 'delivery'; require __DIR__ . '/_nota-fiscal.php'; ?>

    <?php if ($agendamento): ?>
        <div class="notice notice-info"><?= Icon::svg('calendar-clock') ?><div><strong>Agendado para <?= $e(date('d/m/Y H:i', (int) strtotime((string) $p['agendado_para']))) ?></strong><p><?= $aguardaAgenda ? 'A encomenda ainda não foi enviada para a cozinha.' : 'Preparo liberado.' ?></p></div></div>
    <?php endif; ?>
    <?php if ($status !== 'cancelado' && $status !== 'aguardando_pagamento'): ?>
        <ol class="etapas" aria-label="Situação do pedido">
            <?php foreach ($etapas as $chave => $rotulo): $i = array_search($chave, $ordem, true); ?>
                <li class="<?= $posicao !== false && $i < $posicao ? 'is-feito' : ($i === $posicao ? 'is-agora' : '') ?>"<?= $i === $posicao ? ' aria-current="step"' : '' ?>><span><?= $e($rotulo) ?></span></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>

    <?php if (!empty($voltarEtapa)): ?>
        <div class="etapa-voltar">
            <?php if ($voltarEtapa['bloqueio'] === null): ?>
                <form method="post" action="<?= $e($url . '/voltar') ?>" class="etapa-voltar-form"
                      data-confirm="<?= $e((string) ($voltarEtapa['aviso'] ?? 'O pedido volta uma etapa. Você pode avançar de novo depois.')) ?>"
                      data-confirm-titulo="Voltar o pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?> para <?= $e($voltarEtapa['rotulo']) ?>?"
                      data-confirm-acao="Voltar etapa"<?= $status === 'concluido' ? ' data-confirm-perigo="1"' : '' ?>>
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <label class="sr-only" for="motivo-voltar">Motivo para voltar (opcional, só a equipe vê)</label>
                    <input id="motivo-voltar" name="motivo" maxlength="140" autocomplete="off" placeholder="Motivo (opcional)">
                    <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('undo-2', 'icon-sm') ?>Voltar para <?= $e($voltarEtapa['rotulo']) ?></button>
                </form>
            <?php else: ?>
                <p class="etapa-voltar-bloqueio texto-suave"><?= Icon::svg('lock', 'icon-sm') ?><?= $e($voltarEtapa['bloqueio']) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="delivery-colunas-detalhe">
        <section class="bloco delivery-acao" aria-labelledby="titulo-agora">
            <h2 id="titulo-agora" class="sr-only">O que fazer agora</h2>
            <?php if ($doIfood): ?>
                <?php foreach ($avisosIfood as $aviso): ?>
                    <div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><p><?= $e((string) $aviso) ?></p></div></div>
                <?php endforeach; ?>
                <?php require __DIR__ . '/_ifood-negociacao.php'; ?>
                <?php if ($emAndamento && !$ifood['conectado']): ?>
                    <div class="notice notice-info"><?= Icon::svg('unplug') ?><div><p>A integração com o iFood está desligada: o que você fizer aqui não chega ao iFood. Use também o Gestor de Pedidos do iFood.</p></div></div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($status === 'aguardando_pagamento'): ?>
                <div class="acao-info"><?= Icon::svg('clock', 'icon-lg') ?><div><strong>Esperando o cliente pagar o Pix</strong><p><?= $p['forma_pagamento'] === 'pix_comprovante'
                    ? 'Quando o cliente enviar o comprovante, o pedido vira "Novo" para você conferir.' : 'Quando o pagamento cair, o pedido vira "Novo" sozinho.' ?></p></div></div>
            <?php elseif ($status === 'cancelado'): ?>
                <div class="acao-info is-cancelado"><?= Icon::svg('circle-x', 'icon-lg') ?><div><strong>Pedido cancelado</strong><p><?= $e((string) ($p['motivo_cancelamento'] ?? '')) ?></p></div></div>
            <?php elseif ($status === 'concluido'): ?>
                <div class="acao-info is-ok"><?= Icon::svg('circle-check', 'icon-lg') ?><div><strong><?= $entrega ? 'Entregue' : 'Retirado' ?> às <?= $e(date('H:i', (int) strtotime((string) $p['concluido_em']))) ?></strong><p><?= $d['entregador'] ? 'Levado por ' . $e($d['entregador']) . '. ' : '' ?>Pagamento registrado no caixa.</p></div></div>
            <?php elseif ($cancelando): ?>
                <div class="acao-info"><?= Icon::svg('clock', 'icon-lg') ?><div><strong>Cancelamento pedido ao iFood</strong><p>Aguardando a confirmação do iFood. O pedido é cancelado aqui (e o estoque volta) quando o iFood confirmar.</p></div></div>
            <?php else: ?>
                <?php if ($pixConferir): ?>
                    <div class="acao-info acao-pix-chave"><?= Icon::svg('receipt-text', 'icon-lg') ?><div><strong>Pix a confirmar</strong>
                        <p>Pix pela chave de <?= $e(Numero::reais((string) $p['total'])) ?>. Peça o comprovante ao cliente e confira no app do banco se o valor caiu.
                            <?= !empty($p['comprovante_enviado_em']) ? 'O cliente avisou às ' . $e(date('H:i', (int) strtotime((string) $p['comprovante_enviado_em']))) . ' que mandou o comprovante.' : '' ?></p></div></div>
                    <button class="btn btn-wine btn-block" type="button" data-confirmar-pix-abrir="confirmar-pix"><?= Icon::svg('circle-check', 'icon-sm') ?>Confirmar pagamento Pix</button>
                <?php endif; ?>
                <?php if ($status === 'recebido'): ?>
                    <form method="post" action="<?= $e($url . '/aceitar') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="btn btn-primary btn-lg btn-block" type="submit"><?= Icon::svg($agendamento ? 'calendar-clock' : 'chef-hat', 'icon-sm') ?><?= $agendamento ? 'Aceitar agendamento' : 'Aceitar e preparar' ?></button></form>
                <?php endif; ?>
                <?php if ($status === 'agendado'): ?>
                    <form method="post" action="<?= $e($url . '/liberar-agendamento') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="btn btn-primary btn-lg btn-block" type="submit"><?= Icon::svg('chef-hat', 'icon-sm') ?>Iniciar preparo</button></form>
                <?php endif; ?>
                <?php if (!$aguardaAgenda && in_array($status, ['recebido', 'em_preparo'], true)): ?>
                    <form method="post" action="<?= $e($url . '/pronto') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="btn <?= $status === 'em_preparo' ? 'btn-primary btn-lg' : 'btn-outline' ?> btn-block" type="submit"><?= Icon::svg('package-check', 'icon-sm') ?>Pedido pronto</button></form>
                <?php endif; ?>

                <?php if ($entregaIfood): ?>
                    <?php require __DIR__ . '/_ifood-entregador.php'; ?>
                <?php endif; ?>

                <?php if (!$aguardaAgenda && $entrega && !$entregaIfood && in_array($status, ['recebido', 'em_preparo', 'pronto'], true)): ?>
                    <form method="post" action="<?= $e($url . '/despachar') ?>" class="despachar">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <fieldset>
                            <legend><?= Icon::svg('bike', 'icon-sm') ?>Quem vai levar?</legend>
                            <?php if ($entregadores === []): ?>
                                <p class="texto-suave">Nenhum entregador cadastrado.<?= $gestor ? ' <a href="/' . $e(rawurlencode((string) $restaurante['slug'])) . '/gerencia/equipe/nova?funcao=motoqueiro">Cadastrar entregador</a>' : ' Peça ao gerente para cadastrar na Equipe.' ?></p>
                            <?php else: ?>
                                <div class="entregadores">
                                    <?php foreach ($entregadores as $i => $ent): ?>
                                        <label class="entregador"><input type="radio" name="entregador" value="<?= (int) $ent['id'] ?>"<?= count($entregadores) === 1 ? ' checked' : '' ?> required>
                                            <span><strong><?= $e($ent['nome']) ?></strong><small><?= $ent['em_rota'] > 0 ? $ent['em_rota'] . ' em rota agora' : 'Livre' ?></small></span></label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </fieldset>
                        <?php if ($entregadores !== []): ?><button class="btn <?= $status === 'pronto' ? 'btn-primary btn-lg' : 'btn-outline' ?> btn-block" type="submit"><?= Icon::svg('send', 'icon-sm') ?>Despachar</button><?php endif; ?>
                    </form>
                <?php endif; ?>

                <?php if (!$aguardaAgenda && (($entrega && $status === 'saiu_entrega') || (!$entrega && in_array($status, ['pronto', 'em_preparo', 'recebido'], true)))): ?>
                    <?php if ($status === 'saiu_entrega' && $d['entregador']): ?><p class="acao-rota"><?= Icon::svg('bike', 'icon-sm') ?>Saiu com <strong><?= $e($d['entregador']) ?></strong> às <?= $e(date('H:i', (int) strtotime((string) $p['despachado_em']))) ?>.</p>
                        <?php $pos = $d['posicao'] ?? null; $idade = $pos ? time() - (int) strtotime((string) $pos['atualizado_em']) : null; ?>
                        <p class="acao-local <?= $pos && $idade <= 120 ? 'is-ao-vivo' : '' ?>"><?= Icon::svg('map-pin', 'icon-sm') ?>
                            <?php if ($pos && $idade <= 1800): ?><?= $idade <= 120 ? 'Localização ao vivo' : 'Última localização' ?> (há <?= $idade < 60 ? max(0, $idade) . ' s' : intdiv($idade, 60) . ' min' ?>). <a href="https://www.openstreetmap.org/?mlat=<?= $e((string) $pos['latitude']) ?>&amp;mlon=<?= $e((string) $pos['longitude']) ?>#map=17/<?= $e((string) $pos['latitude']) ?>/<?= $e((string) $pos['longitude']) ?>" target="_blank" rel="noopener">Ver no mapa</a>
                            <?php else: ?>O entregador não está compartilhando a localização.<?php endif; ?></p>
                    <?php endif; ?>
                    <?php if ($entregaIfood): ?><p class="texto-suave">O iFood conclui este pedido sozinho quando o cliente receber.</p><?php endif; ?>
                    <form method="post" action="<?= $e($url . '/concluir') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="btn <?= (!$entrega && $status !== 'pronto') || $entregaIfood ? 'btn-outline' : 'btn-primary btn-lg' ?> btn-block" type="submit"<?= !$caixaAberto && $p['pagamento_status'] !== 'pago' ? ' disabled' : '' ?>>
                            <?= Icon::svg('circle-check', 'icon-sm') ?><?= $entrega ? ($entregaIfood ? 'Marcar como entregue' : 'Entregue e recebido') : 'Cliente retirou' ?>
                        </button></form>
                    <?php if (!$caixaAberto && $p['pagamento_status'] !== 'pago'): ?><p class="conta-aviso"><?= Icon::svg('lock', 'icon-sm') ?>Abra o caixa para receber este pedido. <a href="<?= $e($base) ?>">Abrir caixa</a></p><?php endif; ?>
                <?php endif; ?>

                <details class="conta-mais conta-perigo">
                    <summary><?= Icon::svg('circle-x', 'icon-sm') ?>Cancelar pedido</summary>
                    <?php if ($doIfood && $ifood['conectado']): ?>
                    <form method="post" action="<?= $e($url . '/cancelar') ?>" class="conta-ajustes"
                          data-confirm="O pedido é cancelado no iFood e o cliente é avisado pelo iFood. O estoque volta quando o iFood confirmar." data-confirm-titulo="Cancelar o pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?> no iFood?" data-confirm-acao="Pedir cancelamento" data-confirm-perigo="1">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <label class="campo-caixa"><span>Motivo (o iFood pede um da lista)</span>
                            <select name="motivo_ifood" required data-motivos-ifood="<?= $e($url . '/motivos-ifood') ?>">
                                <option value="">Escolha o motivo</option>
                                <?php foreach (IfoodAcoes::MOTIVOS as $codigo => $rotulo): ?><option value="<?= $e((string) $codigo) ?>"><?= $e($rotulo) ?></option><?php endforeach; ?>
                            </select></label>
                        <p class="texto-suave" data-motivos-ifood-status aria-live="polite"></p>
                        <label class="campo-caixa"><span>Detalhe (opcional)</span><input name="motivo" maxlength="140" placeholder="Ex.: acabou o refrigerante de 2 litros"></label>
                        <button class="btn btn-ghost btn-sm area-remover" type="submit"><?= Icon::svg('circle-x', 'icon-sm') ?>Pedir cancelamento ao iFood</button>
                    </form>
                    <?php else: ?>
                    <form method="post" action="<?= $e($url . '/cancelar') ?>" class="conta-ajustes"
                          data-confirm="O cliente vê o cancelamento e o estoque volta." data-confirm-titulo="Cancelar o pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?>?" data-confirm-acao="Cancelar pedido" data-confirm-perigo="1">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <label class="campo-caixa"><span>Motivo (o cliente vê)</span><input name="motivo" required minlength="3" maxlength="140" placeholder="<?= $agendamento ? 'Ex.: sem disponibilidade na agenda' : 'Ex.: acabou o produto, endereço fora da área' ?>"></label>
                        <button class="btn btn-ghost btn-sm area-remover" type="submit"><?= Icon::svg('circle-x', 'icon-sm') ?>Cancelar pedido</button>
                    </form>
                    <?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if ($pixConferir && $emAndamento && $status !== 'aguardando_pagamento'): ?>
                <dialog class="folha confirmar-pix" id="confirmar-pix" aria-labelledby="confirmar-pix-titulo" data-confirmar-pix<?= !empty($abrirConfirmarPix) ? ' data-abrir' : '' ?>>
                    <div class="folha-caixa">
                        <div class="folha-topo">
                            <h2 id="confirmar-pix-titulo">Confirmar pagamento Pix</h2>
                            <button class="folha-fechar" type="button" aria-label="Fechar" data-fechar-dialogo><?= Icon::svg('x') ?></button>
                        </div>
                        <p class="confirmar-pix-valor"><span>Pix pela chave · pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?></span><strong><?= $e(Numero::reais((string) $p['total'])) ?></strong></p>
                        <ol class="confirmar-pix-passos">
                            <li>Peça o comprovante ao cliente no WhatsApp.</li>
                            <li>Confira no app do banco se o valor caiu.</li>
                            <li>Toque em <strong>Recebi o comprovante</strong>.</li>
                        </ol>
                        <p class="confirmar-pix-situacao"><?= Icon::svg(!empty($p['comprovante_enviado_em']) ? 'circle-check' : 'clock', 'icon-sm') ?><?= !empty($p['comprovante_enviado_em'])
                            ? 'O cliente avisou às ' . $e(date('H:i', (int) strtotime((string) $p['comprovante_enviado_em']))) . ' que mandou o comprovante.'
                            : 'O cliente ainda não avisou que mandou o comprovante.' ?></p>
                        <?php if ($whatsCliente !== ''): ?>
                            <a class="btn btn-outline btn-block" href="<?= $e($whatsCliente) ?>" target="_blank" rel="noopener"><?= Icon::svg('message-circle', 'icon-sm') ?>Abrir a conversa com o cliente</a>
                        <?php endif; ?>
                        <form method="post" action="<?= $e($url . '/confirmar-pix') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button class="btn btn-primary btn-lg btn-block" type="submit"><?= Icon::svg('circle-check', 'icon-sm') ?>Recebi o comprovante, confirmar Pix</button></form>
                        <details class="conta-mais conta-perigo">
                            <summary><?= Icon::svg('circle-x', 'icon-sm') ?>Pix não recebido</summary>
                            <form method="post" action="<?= $e($url . '/cancelar') ?>" class="conta-ajustes">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <p class="texto-suave">O pedido é cancelado, o estoque volta e o cliente vê o motivo na tela do pedido.</p>
                                <label class="campo-caixa"><span>Motivo (o cliente vê)</span><input name="motivo" required minlength="3" maxlength="140" value="Pix não recebido. Pagamento não confirmado."></label>
                                <button class="btn btn-ghost btn-sm area-remover" type="submit"><?= Icon::svg('circle-x', 'icon-sm') ?>Cancelar o pedido</button>
                            </form>
                        </details>
                        <button class="btn btn-ghost btn-block" type="button" data-fechar-dialogo>Confirmar depois</button>
                    </div>
                </dialog>
            <?php endif; ?>

            <div class="pagamento-resumo">
                <h3><?= Icon::svg('wallet', 'icon-sm') ?>Pagamento</h3>
                <p><strong><?= $e($formaTexto) ?></strong>
                    <?php if ($p['pagamento_status'] === 'pago'): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('check') ?>Pago</span><?php endif; ?></p>
                <p class="pagamento-total"><?= $e(Numero::reais((string) $p['total'])) ?></p>
                <?php if (Numero::centavos((string) ($p['taxa_pagamento'] ?? '0')) > 0): ?><p class="texto-suave"><?= Icon::svg('percent', 'icon-sm') ?>Inclui <?= $e((string) ($p['taxa_pagamento_rotulo'] ?: 'taxa da forma de pagamento')) ?>: <?= $e(Numero::reais((string) $p['taxa_pagamento'])) ?></p><?php endif; ?>
                <?php if (!empty($troca)): $trocaAcao = $url . '/forma'; $trocaId = 'troca-forma'; $trocaPedeCpf = false; require __DIR__ . '/../partials/trocar-forma.php'; endif; ?>
                <?php foreach ($doIfood ? $ifoodDados['cupons'] : [] as $cupom): if (!is_array($cupom)) { continue; } ?>
                    <p class="texto-suave"><?= Icon::svg('ticket-percent', 'icon-sm') ?><?= $e((string) ($cupom['descricao'] ?? 'Cupom')) ?>: <?= $e(Numero::reais(PedidoIfood::decimal((int) ($cupom['valor'] ?? 0)))) ?><?= !empty($cupom['pago_por']) ? ' (pago ' . $e(strtr((string) $cupom['pago_por'], ['iFood' => 'pelo iFood', 'loja' => 'pela loja'])) . ')' : '' ?></p>
                <?php endforeach; ?>
                <?php if ($troco > 0): ?><p class="pagamento-troco"><?= Icon::svg('banknote', 'icon-sm') ?>Troco para <?= $e(Numero::reais((string) $p['troco_para'])) ?>: levar <strong><?= $e(Numero::reais(\Cardapim\Services\Caixa\CaixaService::dec($troco))) ?></strong></p><?php endif; ?>
            </div>
        </section>

        <section class="bloco" aria-labelledby="titulo-dados">
            <h2 class="sr-only" id="titulo-dados">Dados do pedido</h2>
            <div class="pedido-cliente">
                <h3><?= Icon::svg('user', 'icon-sm') ?><?= $e((string) ($p['cliente_nome'] ?? 'Cliente')) ?></h3>
                <?php if ($doIfood): ?>
                    <?php if (!empty($ifoodDados['telefone'])): ?><p class="texto-suave pedido-info"><?= Icon::svg('phone', 'icon-sm') ?>Telefone do iFood: <?= $e((string) $ifoodDados['telefone']) ?></p><?php endif; ?>
                    <?php if (!empty($ifoodDados['documento'])): ?><p class="texto-suave pedido-info"><?= Icon::svg('file-text', 'icon-sm') ?>CPF/CNPJ na nota: <?= $e((string) $ifoodDados['documento']) ?></p><?php endif; ?>
                    <?php if (isset($ifoodDados['pedidos_na_loja'])): ?><p class="texto-suave"><?= (int) $ifoodDados['pedidos_na_loja'] <= 1 ? 'Primeiro pedido nesta loja pelo iFood.' : (int) $ifoodDados['pedidos_na_loja'] . ' pedidos nesta loja pelo iFood.' ?></p><?php endif; ?>
                    <?php if (!empty($ifoodDados['agendado_para'])): ?><p class="etiqueta etiqueta-atencao"><?= Icon::svg('calendar-clock') ?>Agendado para <?= $e(date('d/m H:i', (int) strtotime((string) $ifoodDados['agendado_para']))) ?></p><?php endif; ?>
                <?php endif; ?>
                <?php if ($p['cliente_whatsapp']): ?>
                    <a class="link-acao" href="https://wa.me/55<?= $e((string) $p['cliente_whatsapp']) ?>" target="_blank" rel="noopener"><?= Icon::svg('phone', 'icon-sm') ?><?= $e(Documento::formatarTelefone((string) $p['cliente_whatsapp'])) ?></a>
                <?php endif; ?>
            </div>
            <?php if ($entrega): ?>
                <div class="pedido-endereco">
                    <h3><?= Icon::svg('map-pin', 'icon-sm') ?>Entregar em</h3>
                    <p><?= $e($endereco) ?></p>
                    <?php if ($p['entrega_referencia']): ?><p class="texto-suave">Referência: <?= $e((string) $p['entrega_referencia']) ?></p><?php endif; ?>
                    <p class="texto-suave"><?= $e((string) ($p['area_descricao'] ?? '')) ?><?= $p['entrega_distancia_km'] !== null ? ' · ' . $e(str_replace('.', ',', (string) (float) $p['entrega_distancia_km'])) . ' km' : '' ?></p>
                    <a class="link-acao" href="<?= $e($mapa) ?>" target="_blank" rel="noopener"><?= Icon::svg('map', 'icon-sm') ?>Ver no mapa</a>
                </div>
            <?php endif; ?>
            <h3 class="pedido-subtitulo"><?= Icon::svg('receipt', 'icon-sm') ?>Itens</h3>
            <ul class="conta-itens">
                <?php foreach ($d['itens'] as $i): ?>
                    <li><span class="conta-qtd"><?= $e(\Cardapim\Modules\Inventory\QuantidadeVenda::textoDoBanco($i['quantidade'], (string) ($i['unidade'] ?? 'un'))) ?></span><span class="conta-nome"><?= $e((string) $i['nome']) ?><?php if (!empty($i['complementos_texto'])): ?><small class="item-complementos"><?= $e((string) $i['complementos_texto']) ?></small><?php endif; ?><?php if ($i['observacao']): ?><small><?= $e((string) $i['observacao']) ?></small><?php endif; ?></span><span class="conta-preco"><?= $e(Numero::reais((string) $i['total'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <dl class="conta-totais">
                <div><dt>Itens</dt><dd><?= $e(Numero::reais((string) $p['subtotal'])) ?></dd></div>
                <?php if (Numero::centavos((string) $p['desconto']) > 0): ?><div><dt><?= ($p['desconto_origem'] ?? null) === 'cupom' ? 'Cupom ' . $e((string) $p['cupom_codigo']) : (($p['desconto_origem'] ?? null) === 'fidelidade' ? 'Desconto fidelidade' : 'Descontos e cupons') ?></dt><dd>- <?= $e(Numero::reais((string) $p['desconto'])) ?></dd></div><?php endif; ?>
                <?php if ($entrega || Numero::centavos((string) $p['taxa_entrega']) > 0): ?><div><dt><?= $doIfood ? 'Entrega e taxas' : 'Taxa de entrega' ?></dt><dd><?= Numero::centavos((string) $p['taxa_entrega']) === 0 ? 'Grátis' : $e(Numero::reais((string) $p['taxa_entrega'])) ?></dd></div><?php endif; ?>
                <?php if (Numero::centavos((string) ($p['taxa_pagamento'] ?? '0')) > 0): ?><div><dt><?= $e((string) ($p['taxa_pagamento_rotulo'] ?? 'Taxa da forma de pagamento')) ?></dt><dd><?= $e(Numero::reais((string) $p['taxa_pagamento'])) ?></dd></div><?php endif; ?>
                <div class="conta-total"><dt>Total</dt><dd><?= $e(Numero::reais((string) $p['total'])) ?></dd></div>
            </dl>
            <?php if ($p['observacao']): ?><p class="pedido-obs"><?= Icon::svg('pencil', 'icon-sm') ?><?= $e((string) $p['observacao']) ?></p><?php endif; ?>
            <details class="conta-mais">
                <summary><?= Icon::svg('rotate-ccw-clock', 'icon-sm') ?>Linha do tempo</summary>
                <ul class="caixa-linhas">
                    <?php foreach ($d['eventos'] as $ev): ?><li><span><?= $e((string) $ev['descricao']) ?></span><span class="texto-suave"><?= $e(date('H:i', (int) strtotime((string) $ev['criado_em']))) ?></span></li><?php endforeach; ?>
                </ul>
            </details>
        </section>
    </div>

    <div class="impressao" aria-hidden="true">
        <p class="impressao-titulo"><?= $e((string) $restaurante['nome']) ?> · Pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($p) ?></p>
        <p><?= $entrega ? 'ENTREGA' : 'RETIRADA' ?><?= $doIfood ? ' · iFood' . ($p['ifood_display_id'] ? ' #' . $e((string) $p['ifood_display_id']) : '') . ($entregaIfood ? ' (entregador iFood)' : '') : '' ?> · <?= $e(date('d/m/Y H:i', (int) strtotime((string) $p['criado_em']))) ?></p>
        <p><?= $e((string) ($p['cliente_nome'] ?? '')) ?><?= $p['cliente_whatsapp'] ? ' · ' . $e(Documento::formatarTelefone((string) $p['cliente_whatsapp'])) : '' ?></p>
        <?php if ($entrega): ?><p><?= $e($endereco) ?><?= $p['entrega_referencia'] ? ' (' . $e((string) $p['entrega_referencia']) . ')' : '' ?></p><?php endif; ?>
        <table>
            <?php foreach ($d['itens'] as $i): ?><tr><td><?= $e(\Cardapim\Modules\Inventory\QuantidadeVenda::textoDoBanco($i['quantidade'], (string) ($i['unidade'] ?? 'un'))) ?> <?= $e((string) $i['nome']) ?><?= !empty($i['complementos_texto']) ? '<br><small>' . $e((string) $i['complementos_texto']) . '</small>' : '' ?><?= $i['observacao'] ? ' (' . $e((string) $i['observacao']) . ')' : '' ?></td><td><?= $e(Numero::reais((string) $i['total'])) ?></td></tr><?php endforeach; ?>
            <?php if ($entrega): ?><tr><td>Entrega</td><td><?= $e(Numero::reais((string) $p['taxa_entrega'])) ?></td></tr><?php endif; ?>
            <?php if (Numero::centavos((string) ($p['taxa_pagamento'] ?? '0')) > 0): ?><tr><td><?= $e((string) ($p['taxa_pagamento_rotulo'] ?? 'Taxa da forma de pagamento')) ?></td><td><?= $e(Numero::reais((string) $p['taxa_pagamento'])) ?></td></tr><?php endif; ?>
            <tr class="impressao-total"><td>Total</td><td><?= $e(Numero::reais((string) $p['total'])) ?></td></tr>
        </table>
        <p><?= $e($formaTexto) ?><?= $p['pagamento_status'] === 'pago' && !$doIfood && !$doCaixa ? ' (PAGO)' : '' ?><?= $troco > 0 ? ' · troco para ' . $e(Numero::reais((string) $p['troco_para'])) : '' ?></p>
        <?php if ($pixConferir): ?><p class="impressao-total">SOLICITAR COMPROVANTE (Pix a confirmar)</p><?php endif; ?>
        <?php if ($p['observacao']): ?><p>Obs.: <?= $e((string) $p['observacao']) ?></p><?php endif; ?>
    </div>
</div>
