<?php
/** Status operacional do iFood; $p normalizado em IfoodLojaService. */
use Cardapim\Core\Icon;

$abertas = array_filter($p['situacao'], static fn (array $s): bool => (bool) $s['disponivel']);
[$classeLoja, $iconeLoja, $tituloLoja, $textoLoja] = match (true) {
    $p['situacao'] === [] => ['is-aviso', 'circle-exclamation-point', 'Situação não confirmada', 'O iFood não informou se a loja está recebendo pedidos.'],
    count($abertas) === count($p['situacao']) => ['is-ok', 'circle-check', 'Loja aberta no iFood', 'Os clientes conseguem fazer pedidos agora.'],
    $abertas !== [] => ['is-aviso', 'circle-pause', 'Loja aberta em parte no iFood', 'Alguma forma de pedido está fechada. Veja abaixo.'],
    default => ['is-aviso', 'circle-pause', 'Loja fechada no iFood', 'Os clientes não conseguem fazer pedidos agora.'],
};
$operacoes = ['DELIVERY' => 'Entrega', 'TAKEOUT' => 'Retirada', 'INDOOR' => 'Consumo no local', 'DINE_IN' => 'Consumo no local'];
$canais = ['ifood-app' => 'app do iFood'];
?>
    <section class="bloco ifood-agora <?= $classeLoja ?>" aria-labelledby="titulo-situacao" data-ifood-status>
        <div class="ifood-agora-topo">
            <span class="ifood-agora-icone" aria-hidden="true"><?= Icon::svg($iconeLoja) ?></span>
            <div>
                <small>Disponibilidade agora</small>
                <h2 id="titulo-situacao"><?= $e($tituloLoja) ?></h2>
                <p><?= $e($textoLoja) ?></p>
            </div>
        </div>
        <?= $aviso($p['erros']['situacao'] ?? null) ?>
        <?php if (($p['divergencia'] ?? false) === true): ?>
            <div class="notice notice-warning" role="status"><?= Icon::svg('circle-exclamation-point') ?><div><p><strong>Pausa vigente, mas loja aberta no iFood.</strong> O iFood cadastrou uma interrupção, porém confirma que a operação continua disponível para pedidos. Verifique as condições da loja de teste e acompanhe a confirmação no Portal do Parceiro. O Deliveryzim pode manter um bloqueio preventivo de novos pedidos feitos diretamente por seu cardápio.</p></div></div>
        <?php endif; ?>
        <?php if ($p['situacao'] !== []): ?>
        <details class="ifood-agora-detalhes"<?= count($abertas) === count($p['situacao']) ? '' : ' open' ?>>
            <summary>Ver o que o iFood conferiu<?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
        <ul class="saude-lista">
            <?php foreach ($p['situacao'] as $s): ?>
                <li class="saude-item <?= $s['disponivel'] ? 'is-ok' : 'is-aviso' ?>"><?= Icon::svg($s['disponivel'] ? 'circle-check' : 'circle-pause') ?>
                    <span><strong><?= $e($operacoes[strtoupper((string) $s['operacao'])] ?? ucfirst(strtolower((string) $s['operacao']))) ?><?= $s['canal'] !== '' ? ' · ' . $e($canais[$s['canal']] ?? (string) $s['canal']) : '' ?>: <?= $s['disponivel'] ? 'aberta' : 'fechada' ?></strong>
                        <small><?= $e($s['mensagem'] !== '' ? $s['mensagem'] : 'Situação: ' . $s['estado']) ?></small>
                        <?php foreach ($s['validacoes'] as $v): ?><small><?= $e($v) ?></small><?php endforeach; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
        </details>
        <?php endif; ?>
    </section>

