<?php
/**
 * Cardapio no iFood numa tela so: produtos daqui (publicar, preco, situacao) e itens que so existem no iFood (ligar).
 * Espera: $pronto, $categorias (IfoodPublicacao::painel), $precoPorProduto, $itensPortal, $produtos, $base, $csrf.
 */
use Cardapim\Core\Icon;
use Cardapim\Shared\MidiaUrl;
use Cardapim\Shared\Numero;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$situacoes = [
    'publicado' => ['etiqueta-ok', 'circle-check', 'No iFood'],
    'pendente' => ['etiqueta-atencao', 'clock', 'Enviando'],
    'erro' => ['etiqueta-alerta', 'circle-exclamation-point', 'Com erro'],
    'nao' => ['etiqueta-neutra', 'minus', 'Não publicado'],
];
$total = array_sum(array_map(static fn (array $c): int => count($c['produtos']), $categorias));
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes/ifood/cardapio') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>iFood</a>
            <h1>Cardápio no iFood</h1>
            <p>O cardápio do <?= marca_html() ?> vai para o iFood com categoria, foto, preço e complementos. Você cadastra uma vez aqui.</p>
        </div>
    </header>

    <?php if (!$pronto): ?>
        <section class="bloco">
            <div class="lista-vazia">
                <?= Icon::svg('clock') ?>
                <strong>A publicação está sendo liberada</strong>
                <p>Falta uma atualização do sistema no servidor. Assim que for feita, você publica o cardápio por aqui.</p>
            </div>
        </section>
    <?php else: ?>
        <section class="bloco" aria-labelledby="titulo-como-publicar">
            <div class="bloco-cabecalho"><h2 id="titulo-como-publicar"><?= Icon::svg('info') ?>Como funciona</h2></div>
            <ol class="passos-2fa">
                <li><strong>Cadastre em Estoque</strong> a categoria, o produto (com foto) e os complementos.</li>
                <li><strong>Marque aqui</strong> os produtos e toque em "Publicar no iFood".</li>
                <?php if (!empty($precoPorProduto)): ?>
                    <li><strong>Preço no iFood:</strong> deixe em branco para seguir a <a href="<?= $e($base . '/integracoes/ifood/cardapio') ?>#preco-ifood">regra da loja</a>. Preencha só onde quiser um preço diferente: ele fica fixo até você mudar ou apagar.</li>
                <?php endif; ?>
                <li><strong>Depois é automático:</strong> mudou preço, nome, foto ou pausou um complemento aqui, o iFood é atualizado em até 1 minuto. Para ver na hora, toque em "Enviar mudanças agora".</li>
            </ol>
        </section>

        <?php if ($total === 0): ?>
            <section class="bloco">
                <div class="lista-vazia">
                    <?= Icon::svg('package') ?>
                    <strong>Nenhum produto cadastrado</strong>
                    <p>Cadastre os produtos em Estoque e volte aqui.</p>
                    <a class="btn btn-primary btn-sm" href="<?= $e($base . '/estoque/produtos/novo') ?>"><?= Icon::svg('plus', 'icon-sm') ?>Cadastrar produto</a>
                </div>
            </section>
        <?php else: ?>
            <form method="post" action="<?= $e($base . '/integracoes/ifood/publicar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?php foreach ($categorias as $cat): ?>
                    <section class="bloco ifood-cardapio" aria-label="<?= $e($cat['nome']) ?>">
                        <h2 class="ifood-publicar-categoria"><?= $e($cat['nome']) ?></h2>
                        <ul class="ifood-itens">
                            <?php foreach ($cat['produtos'] as $p): [$classe, $icone, $rotulo] = $situacoes[$p['situacao']] ?? $situacoes['nao']; ?>
                                <li class="ifood-publicar-item">
                                    <input type="checkbox" id="pub-<?= (int) $p['id'] ?>" name="produtos[]" value="<?= (int) $p['id'] ?>"<?= $p['por_unidade'] && ($p['traducao']['situacao'] ?? '') !== 'nao' ? '' : ' disabled' ?>>
                                    <?php if ($p['imagem']): ?>
                                        <img src="<?= $e(MidiaUrl::publica((string) $p['imagem'])) ?>" alt="" width="56" height="56" loading="lazy">
                                    <?php else: ?>
                                        <span class="ifood-sem-foto" aria-hidden="true"><?= Icon::svg('image', 'icon-sm') ?></span>
                                    <?php endif; ?>
                                    <label for="pub-<?= (int) $p['id'] ?>">
                                        <strong><?= $e($p['nome']) ?></strong>
                                        <small><?= $e(!empty($p['meio']) ? ($p['faixa_pizza'] !== '' ? 'Pizza · ' . $p['faixa_pizza'] : 'Pizza') : $p['preco']) ?><?= $p['por_unidade'] && empty($p['meio']) && $p['preco_ifood'] !== $p['preco'] ? ' · No iFood: ' . $e($p['preco_ifood']) : '' ?><?= $p['grupos'] !== [] ? ' · Complementos: ' . $e(implode(', ', $p['grupos'])) : '' ?></small>
                                        <?php $tr = $p['traducao'] ?? ['situacao' => 'pronto', 'motivos' => []]; ?>
                                        <small class="ifood-traducao is-<?= $e($tr['situacao']) ?>"><?= Icon::svg(['pronto' => 'circle-check', 'ajuste' => 'circle-exclamation-point', 'nao' => 'circle-x'][$tr['situacao']] ?? 'info', 'icon-sm') ?><?= ['pronto' => 'Pronto para o iFood', 'ajuste' => 'Vai com ajuste', 'nao' => 'Não dá para publicar por aqui'][$tr['situacao']] ?? '' ?></small>
                                        <?php foreach ($tr['motivos'] as $motivo): ?><small<?= $tr['situacao'] === 'nao' ? ' class="texto-alerta"' : '' ?>><?= $e($motivo) ?></small><?php endforeach; ?>
                                        <?php if ($p['situacao'] === 'erro' && $p['erro']): ?><small class="texto-alerta"><?= $e((string) $p['erro']) ?></small><?php endif; ?>
                                    </label>
                                    <?php if (!empty($precoPorProduto) && $p['por_unidade'] && empty($p['meio'])): ?>
                                        <div class="ifood-preco-proprio">
                                            <label for="preco-<?= (int) $p['id'] ?>">Preço no iFood <span class="sr-only">de <?= $e($p['nome']) ?></span></label>
                                            <span class="ifood-preco-proprio-campo"><span aria-hidden="true">R$</span><input id="preco-<?= (int) $p['id'] ?>" name="precos[<?= (int) $p['id'] ?>]" inputmode="decimal" maxlength="9" autocomplete="off" value="<?= $e($p['preco_proprio']) ?>" placeholder="<?= $e($p['preco_regra']) ?>"></span>
                                        </div>
                                    <?php endif; ?>
                                    <span class="etiqueta <?= $classe ?>"><?= Icon::svg($icone) ?><?= $rotulo ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
                <div class="form-acoes ifood-publicar-acoes">
                    <?php if (!empty($precoPorProduto)): ?>
                        <button class="btn btn-outline" type="submit" formaction="<?= $e($base . '/integracoes/ifood/publicar/precos') ?>" data-submit-label="Salvando..."><?= Icon::svg('check', 'icon-sm') ?>Salvar preços</button>
                    <?php endif; ?>
                    <button class="btn btn-primary" type="submit" data-submit-label="Publicando..."><?= Icon::svg('send', 'icon-sm') ?>Publicar no iFood</button>
                </div>
            </form>
            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/ifood/publicar/sincronizar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-outline" type="submit" data-submit-label="Enviando..."><?= Icon::svg('refresh-cw', 'icon-sm') ?>Enviar mudanças agora</button>
            </form>
        <?php endif; ?>

        <section class="bloco ifood-cardapio" id="itens-portal" aria-labelledby="titulo-itens-portal">
            <div class="bloco-cabecalho">
                <h2 id="titulo-itens-portal"><?= Icon::svg('link') ?>Itens montados no Portal do iFood</h2>
                <p>Estes itens existem no iFood, mas não foram publicados por aqui. Ligue cada um ao produto certo para a venda baixar o estoque.</p>
            </div>
            <?php if ($itensPortal === []): ?>
                <p class="texto-suave ifood-portal-vazio"><?= Icon::svg('circle-check', 'icon-sm') ?>Nenhum item fora do Deliveryzim.</p>
            <?php else: ?>
                <form method="post" action="<?= $e($base . '/integracoes/ifood/cardapio/ligar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="volta" value="publicar">
                    <ul class="ifood-itens">
                        <?php foreach ($itensPortal as $item): $ligado = $item['id_produto'] !== null && (int) $item['produto_ativo'] === 1; ?>
                            <li class="ifood-item">
                                <div class="ifood-item-info">
                                    <strong><?= $e((string) $item['nome']) ?></strong>
                                    <small><?= $e(implode(' · ', array_filter([(string) ($item['categoria'] ?? ''), (float) ($item['preco'] ?? 0) > 0 ? Numero::reais((string) $item['preco']) : '']))) ?></small>
                                    <span class="etiqueta <?= $ligado ? 'etiqueta-ok' : 'etiqueta-atencao' ?>"><?= Icon::svg($ligado ? 'circle-check' : 'circle-exclamation-point') ?><?= $ligado ? 'Ligado' : 'Sem produto daqui' ?></span>
                                </div>
                                <div class="ifood-item-produto">
                                    <label for="portal-<?= (int) $item['id'] ?>">Produto daqui</label>
                                    <select id="portal-<?= (int) $item['id'] ?>" name="produto[<?= (int) $item['id'] ?>]">
                                        <option value="">Sem ligação</option>
                                        <?php foreach ($produtos as $prod): ?>
                                            <option value="<?= (int) $prod['id'] ?>"<?= (int) $item['id_produto'] === $prod['id'] ? ' selected' : '' ?>><?= $e($prod['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if ($item['ultimo_erro'] !== null): ?><small class="texto-alerta"><?= $e((string) $item['ultimo_erro']) ?></small><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('check', 'icon-sm') ?>Salvar ligações</button></div>
                </form>
            <?php endif; ?>
            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/ifood/cardapio/buscar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="volta" value="publicar">
                <button class="btn btn-outline btn-sm" type="submit" data-submit-label="Buscando..."><?= Icon::svg('refresh-cw', 'icon-sm') ?>Buscar itens no iFood</button>
            </form>
        </section>
    <?php endif; ?>
</div>
