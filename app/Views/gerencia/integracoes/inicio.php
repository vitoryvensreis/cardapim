<?php
/** Integracoes: visao geral. Espera: $integracoes (provedor => dados), $ifoodDisponivel, $whatsappDisponivel, $whatsappPermitido, $oficial, $metaTodas, $agentConectado, $agentDownload, $assistentes (lista de IAs ligadas, ou null), $base. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Validation\Documento;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cartoes = [
    'ifood' => ['iFood', 'shopping-bag', 'Os pedidos do iFood entram no Delivery do caixa e baixam o estoque.', $ifoodDisponivel],
    'whatsapp' => ['WhatsApp', 'message-circle', 'Avisa o cliente sobre o pedido e responde pelo número da loja.', $whatsappDisponivel],
    'asaas' => ['Pix online (Asaas)', 'wallet', 'O cliente paga por Pix no cardápio e o dinheiro cai na sua conta Asaas.', true],
];
if (!$whatsappPermitido) {
    unset($cartoes['whatsapp']);
}
$detalhe = static function (string $provedor, array $i) use ($e): string {
    $d = $i['dados'];
    return match (true) {
        $provedor === 'ifood' && isset($d['loja_nome']) => 'Loja: ' . $e((string) $d['loja_nome']),
        $provedor === 'whatsapp' && !empty($d['numero']) => 'Número: ' . $e(Documento::formatarTelefone((string) $d['numero'])),
        $provedor === 'asaas' && $i['status'] !== 'desconectado' => 'Conta: ' . $e((string) (($d['conta_nome'] ?? '') ?: 'conectada')) . ' · ' . ($i['ambiente'] === 'sandbox' ? 'Sandbox (testes)' : 'Produção'),
        default => '',
    };
};

/** Uma linha de integracao que segue o padrao conectar/gerenciar (iFood, WhatsApp e Asaas). */
$linha = static function (string $provedor) use ($cartoes, $integracoes, $detalhe, $base, $e): void {
    [$nome, $icone, $descricao, $disponivel] = $cartoes[$provedor];
    $i = $integracoes[$provedor];
    $statusIntegracao = $i['status'];
    $texto = $detalhe($provedor, $i);
    $desligada = $statusIntegracao === 'desconectado';
    ?>
    <li class="integracao-cartao is-<?= $e($provedor) ?>">
        <span class="integracao-icone" aria-hidden="true"><?= Icon::svg($icone) ?></span>
        <div class="integracao-texto">
            <h3 id="integracao-<?= $e($provedor) ?>"><?= $e($nome) ?><?php if ($disponivel) { require __DIR__ . '/_status.php'; } else { ?><span class="etiqueta etiqueta-neutra"><?= Icon::svg('clock') ?>Em breve</span><?php } ?></h3>
            <p><?= $e($descricao) ?></p>
            <?php if ($texto !== ''): ?><p class="integracao-conta"><?= $texto ?></p><?php endif; ?>
            <?php if ($i['ultimo_erro']): ?><p class="texto-alerta"><?= $e((string) $i['ultimo_erro']) ?></p><?php endif; ?>
        </div>
        <div class="integracao-acoes">
            <a class="btn <?= $desligada && $disponivel ? 'btn-primary' : 'btn-outline' ?> btn-sm" href="<?= $e($base . '/integracoes/' . $provedor) ?>" aria-describedby="integracao-<?= $e($provedor) ?>">
                <?= $desligada ? ($disponivel ? 'Conectar' : 'Ver detalhes') : ($statusIntegracao === 'pendente' ? 'Continuar' : 'Gerenciar') ?>
            </a>
        </div>
    </li>
    <?php
};
// O que esta parado aparece primeiro, com o caminho para resolver.
$atencao = array_filter(array_keys($cartoes), static fn (string $k): bool => in_array($integracoes[$k]['status'], ['erro', 'pendente'], true));
?>
<div class="painel-page integracao-page integracoes-page">
    <header class="painel-cabecalho">
        <div>
            <h1>Integrações</h1>
            <p>Ligue o <?= marca_html() ?> aos serviços que a loja usa.</p>
        </div>
    </header>

    <?php foreach ($atencao as $provedor): ?>
        <div class="notice notice-warning integracoes-atencao" role="status"><?= Icon::svg('triangle-exclamation-point') ?>
            <div><strong><?= $e($cartoes[$provedor][0]) ?>: <?= $integracoes[$provedor]['status'] === 'pendente' ? 'falta terminar a conexão' : 'precisa de atenção' ?>.</strong>
                <p><a href="<?= $e($base . '/integracoes/' . $provedor) ?>"><?= $integracoes[$provedor]['status'] === 'pendente' ? 'Continuar de onde parou' : 'Ver o que aconteceu' ?></a></p></div>
        </div>
    <?php endforeach; ?>

    <section class="integracoes-grupo" aria-labelledby="grupo-vender">
        <header><h2 id="grupo-vender">Apps de entrega</h2><p>Receba pedidos de outros aplicativos sem trocar de tela.</p></header>
        <ul class="integracoes-lista">
            <?php $linha('ifood'); ?>
            <li class="integracao-cartao is-99food is-em-breve">
                <span class="integracao-icone" aria-hidden="true"><?= Icon::svg('utensils') ?></span>
                <div class="integracao-texto">
                    <h3>99Food</h3>
                    <p>Os pedidos da 99Food vão chegar junto com os do cardápio e do iFood.</p>
                </div>
                <div class="integracao-acoes"><span class="integracao-espera"><?= Icon::svg('clock', 'icon-sm') ?>Disponível em breve</span></div>
            </li>
        </ul>
    </section>

    <section class="integracoes-grupo" aria-labelledby="grupo-whatsapp">
        <header><h2 id="grupo-whatsapp">WhatsApp</h2><p>Avisos de pedido e atendimento pelo número da loja.</p></header>
        <ul class="integracoes-lista">
            <?php if ($whatsappPermitido): ?>
                <?php $linha('whatsapp'); ?>
                <?php [$classeBot, $iconeBot, $textoBot] = match (true) {
                    !$bot['liberado'] => ['etiqueta-neutra', 'lock', 'Não contratado'],
                    $bot['ativo'] => ['etiqueta-ok', 'circle-check', 'Ativo'],
                    default => ['etiqueta-neutra', 'power', 'Desativado'],
                }; ?>
                <li class="integracao-cartao is-bot">
                    <span class="integracao-icone" aria-hidden="true"><?= Icon::svg('sparkles') ?></span>
                    <div class="integracao-texto">
                        <h3 id="integracao-bot">Bot de atendimento<span class="etiqueta <?= $classeBot ?>"><?= Icon::svg($iconeBot) ?><?= $textoBot ?></span></h3>
                        <p>Tira dúvidas, informa o status e fecha o pedido na própria conversa.</p>
                    </div>
                    <div class="integracao-acoes">
                        <a class="btn <?= $bot['liberado'] && !$bot['ativo'] ? 'btn-primary' : 'btn-outline' ?> btn-sm" href="<?= $e($base . '/integracoes/whatsapp/bot') ?>" aria-describedby="integracao-bot"><?= !$bot['liberado'] ? 'Conhecer' : ($bot['ativo'] ? 'Gerenciar' : 'Ativar') ?></a>
                    </div>
                </li>
            <?php endif; ?>
            <li class="integracao-cartao is-meta">
                <span class="integracao-icone" aria-hidden="true"><?= Icon::svg('shield-check') ?></span>
                <div class="integracao-texto">
                    <h3 id="integracao-meta">WhatsApp oficial (Meta)<?php if ($oficial): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Em uso</span><?php else: ?><span class="etiqueta etiqueta-neutra"><?= $metaTodas ? 'Opcional' : 'Em teste' ?></span><?php endif; ?></h3>
                    <p>Usa a conta comercial da loja direto na Meta, sem depender de um celular ligado.<?= $metaTodas ? '' : ' Por enquanto, só para lojas convidadas.' ?></p>
                </div>
                <div class="integracao-acoes"><a class="btn btn-outline btn-sm" href="<?= $e($base . '/integracoes/meta') ?>" aria-describedby="integracao-meta"><?= $oficial ? 'Gerenciar' : 'Ver detalhes' ?></a></div>
            </li>
        </ul>
    </section>

    <section class="integracoes-grupo" aria-labelledby="grupo-pagamento">
        <header><h2 id="grupo-pagamento">Pagamentos</h2><p>Receba pelo cardápio online.</p></header>
        <ul class="integracoes-lista"><?php $linha('asaas'); ?></ul>
    </section>

    <?php if ($assistentes !== null): ?>
    <section class="integracoes-grupo" aria-labelledby="grupo-ia">
        <header><h2 id="grupo-ia">Inteligência artificial</h2><p>Use a sua IA para consultar e cuidar da loja conversando.</p></header>
        <ul class="integracoes-lista">
            <li class="integracao-cartao is-assistente">
                <span class="integracao-icone is-assistente" aria-hidden="true"><?= Icon::svg('sparkles') ?></span>
                <div class="integracao-texto">
                    <h3 id="integracao-ia">Assistente de IA<?php if ($assistentes !== []): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Conectado</span><?php endif; ?></h3>
                    <p>Ligue o Claude, o ChatGPT ou outra IA à loja: relatórios, estoque, produtos, pedidos, mesas e iFood.</p>
                    <?php if ($assistentes !== []): ?><p class="integracao-conta"><?= $e(implode(', ', array_unique(array_column($assistentes, 'aplicativo')))) ?></p><?php endif; ?>
                </div>
                <div class="integracao-acoes"><a class="btn <?= $assistentes === [] ? 'btn-primary' : 'btn-outline' ?> btn-sm" href="<?= $e($base . '/integracoes/assistente') ?>" aria-describedby="integracao-ia"><?= $assistentes === [] ? 'Conectar' : 'Gerenciar' ?></a></div>
            </li>
        </ul>
    </section>
    <?php endif; ?>

    <section class="integracoes-grupo" aria-labelledby="grupo-caixa">
        <header><h2 id="grupo-caixa">Computador do caixa</h2><p>Impressão, som de pedido novo e balança.</p></header>
        <ul class="integracoes-lista">
            <li class="integracao-cartao is-agent">
                <span class="integracao-icone" aria-hidden="true"><?= Icon::svg('monitor') ?></span>
                <div class="integracao-texto">
                    <h3><?= marca_html() ?> Agent<?php if (!empty($agentConectado)): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Conectado</span><?php else: ?><span class="etiqueta etiqueta-neutra"><?= Icon::svg('unplug') ?>Não conectado</span><?php endif; ?></h3>
                    <p>Programa para Windows que imprime sozinho, toca o som do pedido novo e lê a balança.</p>
                </div>
                <div class="integracao-acoes">
                    <?php if (!empty($agentConectado)): ?><a class="btn btn-outline btn-sm" href="<?= $e($base . '/integracoes/impressoras') ?>">Impressoras</a><?php endif; ?>
                    <a class="<?= !empty($agentConectado) ? 'link-acao' : 'btn btn-primary btn-sm' ?>" href="<?= $e((string) $agentDownload) ?>" rel="noopener" download><?= Icon::svg('download', 'icon-sm') ?>Baixar o Agent para Windows</a>
                    <?php if (empty($agentConectado)): ?><a class="link-acao" href="<?= $e($base . '/integracoes/impressoras') ?>">Ver impressoras</a><?php endif; ?>
                </div>
            </li>
        </ul>
    </section>

    <p class="integracoes-seguranca"><?= Icon::svg('shield-check', 'icon-sm') ?>Suas chaves ficam criptografadas e nunca aparecem inteiras. Só o gerente conecta ou desconecta, e tudo fica no histórico.</p>
</div>
