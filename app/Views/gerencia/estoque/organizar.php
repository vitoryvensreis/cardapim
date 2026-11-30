<?php
use Cardapim\Core\Icon;
use Cardapim\Shared\MidiaUrl;

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$acoes = static function (array $item) use ($e): void { ?>
    <span class="ord-acoes">
        <button type="button" class="ord-seta" data-ord-mover="-1" aria-label="<?= $e('Subir ' . $item['nome']) ?>"><?= Icon::svg('arrow-up', 'icon-sm') ?></button>
        <button type="button" class="ord-seta" data-ord-mover="1" aria-label="<?= $e('Descer ' . $item['nome']) ?>"><?= Icon::svg('arrow-down', 'icon-sm') ?></button>
    </span>
<?php };
$alca = static function (array $item) use ($e): void { ?>
    <button type="button" class="ord-alca" data-ord-alca aria-label="<?= $e('Mover ' . $item['nome'] . ' (setas para cima e para baixo)') ?>" title="Arraste para mover"><?= Icon::svg('move') ?></button>
<?php };
$lista = static function (string $escopo, array $itens) use ($e, $acoes, $alca): void { ?>
    <div class="ord-lista" data-ord-lista="<?= $e($escopo) ?>">
        <?php foreach ($itens as $item): ?>
            <div class="ord-item" data-ord-item="<?= $e($item['id']) ?>">
                <div class="ord-linha">
                    <?php $alca($item); ?>
                    <span class="ord-pos" data-ord-pos></span>
                    <?php if (array_key_exists('imagem', $item)): ?>
                        <?php if ($item['imagem']): ?><img class="ord-foto" src="<?= $e(MidiaUrl::publica($item['imagem'])) ?>" alt="" width="44" height="44" loading="lazy">
                        <?php else: ?><span class="ord-foto ord-foto-vazia"><?= Icon::svg('image', 'icon-sm') ?></span><?php endif; ?>
                    <?php endif; ?>
                    <strong class="ord-nome"><?= $e($item['nome']) ?></strong>
                    <?php $acoes($item); ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($itens === []): ?><p class="ord-vazio">Nenhum item para organizar.</p><?php endif; ?>
<?php };
$blocos = static function (string $escopo, string $prefixo, string $unidade) use ($listas, $e, $acoes, $alca, $lista): void { ?>
    <div class="ord-lista ord-blocos" data-ord-lista="<?= $e($escopo) ?>">
        <?php foreach ($listas[$escopo] ?? [] as $item): $filhos = $listas[$prefixo . $item['id']] ?? []; ?>
            <div class="ord-item ord-bloco" data-ord-item="<?= $e($item['id']) ?>">
                <div class="ord-linha ord-cab">
                    <?php $alca($item); ?><span class="ord-pos" data-ord-pos></span>
                    <button type="button" class="ord-expandir" data-ord-expandir aria-expanded="false" aria-controls="<?= $e($prefixo . $item['id']) ?>">
                        <span><strong><?= $e($item['nome']) ?></strong><small><?= count($filhos) ?> <?= $e($unidade) ?></small></span>
                        <?= Icon::svg('chevron-down', 'icon-sm') ?>
                    </button>
                    <?php $acoes($item); ?>
                </div>
                <div class="ord-filhos" id="<?= $e($prefixo . $item['id']) ?>" hidden>
                    <?php $lista($prefixo . $item['id'], $filhos); ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php };
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><h1>Estoque</h1><p>Escolha a ordem em que seus clientes veem o cardápio.</p></div></header>
    <?php require __DIR__ . '/_abas.php'; ?>
    <form class="ord-painel" method="post" action="<?= $e($base . '/estoque/organizar') ?>" data-ord-form>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="versao" value="<?= $e($versao) ?>">
        <section class="ord-intro">
            <div><h2>Organizar cardápio</h2><p>Segure a alça e arraste para mudar a posição. Toque na categoria para abrir seus produtos.</p></div>
            <button type="button" class="btn btn-outline btn-sm" data-ord-todos>Expandir todos</button>
        </section>
        <noscript><p class="notice notice-warning">Ative o JavaScript para organizar o cardápio.</p></noscript>
        <p class="ord-dica"><?= Icon::svg('move', 'icon-sm') ?> Arraste pela alça ou use as setas. Produtos indisponíveis continuam no final de sua categoria no cardápio.</p>
        <section aria-labelledby="ord-cat">
            <h3 class="ord-titulo" id="ord-cat">Categorias e produtos</h3>
            <?php $blocos('categorias', 'produtos:', 'produtos'); ?>
            <?php if ($listas['categorias'] === []): ?><p class="ord-vazio">Crie categorias na aba Categorias para organizá-las aqui.</p><?php endif; ?>
            <div class="ord-bloco ord-outros">
                <div class="ord-linha ord-cab">
                    <button type="button" class="ord-expandir" data-ord-expandir aria-expanded="false" aria-controls="ord-outros"><span><strong>Outros</strong><small><?= count($listas['produtos:0']) ?> produtos · sempre no final</small></span><?= Icon::svg('chevron-down', 'icon-sm') ?></button>
                </div>
                <div class="ord-filhos" id="ord-outros" hidden><?php $lista('produtos:0', $listas['produtos:0']); ?></div>
            </div>
        </section>
        <?php if (isset($listas['grupos'])): ?>
            <section id="ordenar-complementos" aria-labelledby="ord-comp">
                <h3 class="ord-titulo" id="ord-comp">Complementos</h3>
                <p class="ord-sub">Organize os grupos e as opções compartilhadas pelos produtos.</p>
                <?php $blocos('grupos', 'opcoes:', 'opções'); ?>
                <?php if ($listas['grupos'] === []): ?><p class="ord-vazio">Nenhum grupo de complementos cadastrado.</p><?php endif; ?>
            </section>
            <section id="ordenar-grupos-produto" aria-labelledby="ord-vinc">
                <h3 class="ord-titulo" id="ord-vinc">Grupos em cada produto</h3>
                <p class="ord-sub">A sequência pode ser diferente em cada produto. As escolhas especiais de combos e meio a meio mantêm suas regras.</p>
                <?php $temLigacoes = false; foreach ($listas as $escopo => $itens): if (!str_starts_with($escopo, 'produtos:')) continue;
                    foreach ($itens as $p): $g = $listas['ligacoes:' . $p['id']] ?? null; if ($g === null) continue; $temLigacoes = true; ?>
                    <div class="ord-bloco">
                        <div class="ord-linha ord-cab"><button type="button" class="ord-expandir" data-ord-expandir aria-expanded="false" aria-controls="<?= $e('ligacoes:' . $p['id']) ?>"><span><strong><?= $e($p['nome']) ?></strong><small><?= count($g) ?> grupos</small></span><?= Icon::svg('chevron-down', 'icon-sm') ?></button></div>
                        <div class="ord-filhos" id="<?= $e('ligacoes:' . $p['id']) ?>" hidden><?php $lista('ligacoes:' . $p['id'], $g); ?></div>
                    </div>
                <?php endforeach; endforeach; ?>
                <?php if (!$temLigacoes): ?><p class="ord-vazio">Nenhum produto com grupos vinculados.</p><?php endif; ?>
            </section>
        <?php endif; ?>
        <div class="ord-rodape">
            <p data-ord-status role="status" aria-live="polite">Nenhuma alteração pendente.</p>
            <button type="button" class="btn btn-outline" data-ord-descartar disabled>Descartar</button>
            <button type="submit" class="btn btn-primary" data-ord-salvar disabled><?= Icon::svg('save', 'icon-sm') ?>Salvar ordem</button>
        </div>
    </form>
</div>
