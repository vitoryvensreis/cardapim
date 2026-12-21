<?php
/** Promocoes das assinaturas. Espera: $promocoes (com 'link', 'beneficio', 'situacao', 'planos_nomes', 'pagantes'), $base, $csrf. */
use Cardapim\Core\Icon;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$selos = [
    'ativa' => ['etiqueta-ok', 'circle-check'],
    'pausada' => ['etiqueta-neutra', 'pause'],
    'expirada' => ['etiqueta-neutra', 'clock'],
    'esgotada' => ['etiqueta-atencao', 'lock'],
];
?>
<div class="painel-page">
    <header class="painel-cabecalho">
        <div>
            <h1>Promoções</h1>
            <p>Cupons de dias grátis e desconto para novos restaurantes. O restaurante usa o cupom no cadastro ou abre o link já com ele aplicado.</p>
        </div>
        <?php if ($promocoes !== []): ?>
            <div class="painel-acoes">
                <a class="btn btn-primary btn-sm" href="<?= $e($base . '/promocoes/nova') ?>"><?= Icon::svg('plus', 'icon-sm') ?>Nova promoção</a>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($promocoes === []): ?>
        <section class="bloco">
            <div class="lista-vazia">
                <?= Icon::svg('ticket-percent') ?>
                <strong>Nenhuma promoção ainda</strong>
                <p>Crie um cupom como "7 dias grátis", "1º mês grátis" ou "50% nos 3 primeiros meses" e divulgue o link.</p>
                <p class="lista-vazia-acao"><a class="btn btn-primary btn-sm" href="<?= $e($base . '/promocoes/nova') ?>"><?= Icon::svg('plus', 'icon-sm') ?>Criar promoção</a></p>
            </div>
        </section>
    <?php else: ?>
        <div class="promocoes-lista">
            <?php foreach ($promocoes as $p):
                [$classe, $icone] = $selos[$p['situacao']['chave']];
                $usos = (int) $p['usos'];
                $vale = $p['situacao']['chave'] === 'ativa';
            ?>
                <article class="promocao-card<?= $vale ? '' : ' is-inativa' ?>" id="promocao-<?= (int) $p['id'] ?>">
                    <div class="promocao-topo">
                        <div>
                            <h2><?= $e((string) $p['nome']) ?></h2>
                            <p class="promocao-codigo"><?= Icon::svg('ticket-percent', 'icon-sm') ?><code><?= $e((string) $p['codigo']) ?></code></p>
                        </div>
                        <span class="etiqueta <?= $classe ?>"><?= Icon::svg($icone) ?><?= $e($p['situacao']['rotulo']) ?></span>
                    </div>
                    <p class="promocao-beneficio"><?= Icon::svg('gift', 'icon-sm') ?><?= $e((string) $p['beneficio']) ?></p>
                    <ul class="promocao-info">
                        <li><?= Icon::svg('tags', 'icon-sm') ?><?= $p['planos_nomes'] === null ? 'Todos os planos pagos' : 'Vale para: ' . $e((string) $p['planos_nomes']) ?></li>
                        <li><?= Icon::svg('store', 'icon-sm') ?><?= $usos === 1 ? '1 uso' : $usos . ' usos' ?><?= $p['limite_usos'] !== null ? ' de ' . (int) $p['limite_usos'] : ' · sem limite' ?>
                            <?php if ($usos > 0): ?> · <?= (int) $p['pagantes'] === 1 ? '1 já pagou' : (int) $p['pagantes'] . ' já pagaram' ?><?php endif; ?></li>
                    </ul>

                    <?php if ($vale): ?>
                        <div class="convite-caixa">
                            <span class="convite-rotulo"><?= Icon::svg('link', 'icon-sm') ?>Link com o cupom aplicado</span>
                            <code class="convite-link"><?= $e((string) $p['link']) ?></code>
                            <div class="convite-acoes"><button class="btn btn-wine btn-sm" type="button" data-copiar="<?= $e((string) $p['link']) ?>"><?= Icon::svg('copy', 'icon-sm') ?>Copiar link</button></div>
                            <span class="texto-suave" data-copiado role="status"></span>
                        </div>
                    <?php endif; ?>

                    <div class="plano-admin-acoes">
                        <a class="btn btn-outline btn-sm" href="<?= $e($base . '/promocoes/' . (int) $p['id']) ?>"><?= Icon::svg('pencil', 'icon-sm') ?>Editar</a>
                        <form method="post" action="<?= $e($base . '/promocoes/' . (int) $p['id'] . '/ativo') ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg((int) $p['ativo'] === 1 ? 'pause' : 'play', 'icon-sm') ?><?= (int) $p['ativo'] === 1 ? 'Pausar' : 'Retomar' ?></button>
                        </form>
                        <?php if ($usos === 0): ?>
                            <form method="post" action="<?= $e($base . '/promocoes/' . (int) $p['id'] . '/excluir') ?>"
                                  data-confirm="O cupom deixa de existir. Promoção já usada não pode ser excluída, só pausada." data-confirm-titulo="Excluir a promoção <?= $e((string) $p['nome']) ?>?" data-confirm-acao="Excluir" data-confirm-perigo="1">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <button class="link-acao link-perigo" type="submit"><?= Icon::svg('trash', 'icon-sm') ?>Excluir</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="texto-suave planos-nota"><?= Icon::svg('info', 'icon-sm') ?>Editar uma promoção vale para os próximos cadastros. Quem já usou o cupom mantém o que foi combinado. Cada CNPJ usa no máximo um cupom.</p>
    <?php endif; ?>
</div>
