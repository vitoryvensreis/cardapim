<?php
/** Restaurantes participantes e pedido de parceria. Espera: $restaurantes, $minhas [id => status], $sugestao, $conta, $b, $csrf. */
use Cardapim\Core\AssetUrl;
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\MidiaUrl;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pode = $conta['status'] === 'aprovado';
?>
<div class="shell pc-pagina">
    <header class="pc-topo"><h1>Restaurantes</h1><p>Escolha quem você quer divulgar. O restaurante analisa seu pedido.</p></header>
    <?php if (!$pode): ?><div class="notice notice-info"><?= Icon::svg('info') ?><div><strong><?= $conta['status'] === 'pendente' ? 'Você pode pedir parcerias assim que seu cadastro for aprovado.' : 'Sua conta não pode pedir parcerias agora.' ?></strong></div></div><?php endif; ?>
    <?php if ($restaurantes === []): ?>
        <section class="pc-cartao pc-vazio"><span class="pc-icone"><?= Icon::svg('store') ?></span><h3>Nenhum restaurante participando ainda</h3><p>Os restaurantes estão entrando no programa. Volte em breve.</p></section>
    <?php else: ?>
        <label class="pc-busca"><?= Icon::svg('search', 'icon-sm') ?><span class="sr-only">Buscar restaurante ou cidade</span><input type="search" placeholder="Buscar por nome ou cidade" data-pc-busca autocomplete="off"></label>
        <div class="pc-grade" data-pc-lista>
            <?php foreach ($restaurantes as $x): $id = (int) $x['id_restaurante']; $status = $minhas[$id] ?? null; $livre = $status === null || in_array($status, ['encerrada', 'recusada'], true); ?>
                <article class="pc-cartao pc-restaurante" data-pc-texto="<?= $e(mb_strtolower($x['nome'] . ' ' . $x['cidade'] . ' ' . $x['bairro'])) ?>">
                    <header>
                        <?php if (!empty($x['logo_path'])): ?><img src="<?= $e(MidiaUrl::publica((string) $x['logo_path'])) ?>" width="52" height="52" alt="" loading="lazy"><?php else: ?><span class="pc-icone"><?= Icon::svg('store') ?></span><?php endif; ?>
                        <div><h3><?= $e((string) $x['nome']) ?></h3><small><?= $e(trim($x['cidade'] . ' - ' . $x['estado'], ' -')) ?></small></div>
                    </header>
                    <p class="pc-ganho"><strong><?= $e(Desconto::rotulo((string) $x['comissao_tipo'], (string) $x['comissao_valor'])) ?></strong> de comissão por venda</p>
                    <p class="pc-regras"><?= $e(ucfirst(Programa::resumoOferta($x))) ?>.</p>
                    <a class="pc-link" href="<?= $e(AssetUrl::base() . '/' . $x['slug']) ?>" target="_blank" rel="noopener">Ver cardápio <?= Icon::svg('external-link', 'icon-sm') ?></a>
                    <?php if (!$livre): ?><p class="pc-status"><?= $e(Parcerias::STATUS[$status]) ?></p>
                    <?php elseif ($pode): ?>
                        <form class="pc-pedir" method="post" action="<?= $e($b) ?>/parcerias">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="restaurante" value="<?= $id ?>">
                            <label><span>Código do seu cupom</span><input name="codigo" value="<?= $e($sugestao) ?>" minlength="3" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" required></label>
                            <button class="btn pc-btn-escuro btn-sm" type="submit">Pedir parceria</button>
                        </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="pc-vazio" data-pc-nenhum hidden>Nenhum restaurante com esse nome ou cidade.</p>
    <?php endif; ?>
</div>
