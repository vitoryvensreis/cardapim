<?php
/**
 * Cadastro/edicao de produto com ficha tecnica.
 * Espera: $produto (null = novo), $valores, $erros, $categorias, $insumos (mapaParaFicha), $base, $csrf.
 * Opcional: $gruposComplemento (null = complementos ainda nao liberados), $fotoAtual,
 * $impressorasProducao (impressoras do Agent pelos apelidos; null = recurso ainda nao liberado).
 */
use Cardapim\Core\Icon;
use Cardapim\Modules\Inventory\UnidadeMedida;
use Cardapim\Services\Gerencia\ProdutoService;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $campo): string => is_string($valores[$campo] ?? null) ? $valores[$campo] : '';
$novo = $produto === null;
$acao = $novo ? $base . '/estoque/produtos' : $base . '/estoque/produtos/' . (int) $produto['id'];
$opcoesCategoria = [];
foreach ($categorias as $c) {
    $opcoesCategoria[(string) $c['id']] = $c['nome'];
}
$opcoesCategoria[ProdutoService::CATEGORIA_NOVA] = '+ Criar nova categoria';
$controle = ProdutoService::controle($v('controle'));
$siglaVenda = ['un' => 'un', 'kg' => 'kg', 'l' => 'L'];
$unidadeVenda = in_array($v('unidade_venda'), ['kg', 'l'], true) ? $v('unidade_venda') : 'un';
$porPeso = $unidadeVenda !== 'un';
$porcoesValores = array_values(array_filter(is_array($valores['porcoes'] ?? null) ? $valores['porcoes'] : [], 'is_string'));
$porcoesValores = array_pad(array_slice($porcoesValores, 0, ProdutoService::MAX_PORCOES), ProdutoService::MAX_PORCOES, '');
$nomeUnidade = ['un' => '1 unidade', 'kg' => '1 kg vendido', 'l' => '1 litro vendido'][$unidadeVenda];
$fichaInsumos = is_array($valores['ficha_insumo'] ?? null) ? $valores['ficha_insumo'] : [];
$fichaQtds = is_array($valores['ficha_quantidade'] ?? null) ? $valores['ficha_quantidade'] : [];
$fichaFlags = is_array($valores['ficha_controla'] ?? null) ? $valores['ficha_controla'] : [];
$controleLiberado = !empty($controleInsumoLiberado);
if ($fichaInsumos === []) {
    $fichaInsumos = [''];
    $fichaQtds = [''];
}

/** Uma linha da ficha (tambem usada como modelo para o botao "Adicionar insumo"). */
$linhaFicha = static function (string $idInsumo, string $qtd, string $flag = '1') use ($insumos, $e, $controleLiberado): string {
    $sigla = isset($insumos[(int) $idInsumo]) ? UnidadeMedida::from($insumos[(int) $idInsumo]['unidade'])->sigla() : '';
    $opcoes = '<option value="">Escolha o insumo</option>';
    foreach ($insumos as $i) {
        $u = UnidadeMedida::from($i['unidade']);
        $opcoes .= '<option value="' . $i['id'] . '" data-unidade="' . $e($u->sigla()) . '" data-custo="' . $e((string) ($i['custo'] ?? '')) . '" data-controla="' . (($i['controla'] ?? true) ? '1' : '0') . '"'
            . ((string) $i['id'] === $idInsumo ? ' selected' : '') . '>' . $e($i['nome'] . ($i['ativo'] ? '' : ' (desativado)')) . '</option>';
    }
    return '<div class="ficha-linha" data-ficha-linha>'
        . '<label><span class="sr-only">Insumo</span><select name="ficha_insumo[]" data-ficha-insumo>' . $opcoes . '</select></label>'
        . '<label class="ficha-qtd"><span class="sr-only">Quantidade por produto</span><input name="ficha_quantidade[]" value="' . $e($qtd) . '" inputmode="decimal" autocomplete="off" placeholder="Qtd." data-mask="quantity" data-ficha-qtd>'
        . '<span data-ficha-unidade>' . $e($sigla) . '</span></label>'
        . '<button class="btn-icone is-perigo" type="button" data-ficha-remover aria-label="Remover este insumo da ficha">' . Icon::svg('x', 'icon-sm') . '</button>'
        . ($controleLiberado ? '<label class="ficha-controle" data-controle-linha><span>Baixa do estoque</span><select name="ficha_controla[]" data-ficha-controle>'
            . '<option value="1"' . ($flag !== '0' ? ' selected' : '') . '>Baixar</option>'
            . '<option value="0"' . ($flag === '0' ? ' selected' : '') . '>Não baixar do estoque</option></select></label>'
            . '<small class="ficha-controle" data-ficha-livre hidden>Este insumo não controla quantidade.</small>' : '')
        . '</div>';
};
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/estoque/produtos') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Produtos</a>
            <h1><?= $novo ? 'Novo produto' : $e('Editar: ' . $produto['nome']) ?></h1>
            <p>Os campos com <strong>(opcional)</strong> podem ficar em branco.</p>
        </div>
    </header>

    <?= Campo::resumoErros($erros) ?>

    <form method="post" action="<?= $e($acao) ?>" enctype="multipart/form-data" novalidate data-validate-form data-produto-form>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

        <section class="bloco" aria-labelledby="titulo-dados">
            <div class="bloco-cabecalho"><h2 id="titulo-dados"><?= Icon::svg('hamburger') ?>O que você vende</h2></div>
            <div class="form-grade">
                <?= Campo::texto(['nome' => 'nome', 'rotulo' => 'Nome do produto', 'valor' => $v('nome'), 'icone' => 'utensils-crossed', 'erro' => $erros['nome'] ?? null, 'classe' => 'col-inteira',
                    'dica' => 'Como aparece no cardápio. Exemplo: X-Burger', 'attrs' => ['maxlength' => 150, 'data-validate' => 'required', 'autocomplete' => 'off']]) ?>
                <fieldset class="opcoes-modo opcoes-unidade col-inteira" id="campo-unidade_venda">
                    <legend>Como você vende</legend>
                    <?php foreach (ProdutoService::UNIDADES_VENDA as $valorUnidade => $rotuloUnidade): ?>
                        <label class="opcao-modo">
                            <input type="radio" name="unidade_venda" value="<?= $e($valorUnidade) ?>"<?= $unidadeVenda === $valorUnidade ? ' checked' : '' ?> data-unidade-venda>
                            <span><strong><?= $e($rotuloUnidade) ?></strong><small><?= $e(['un' => 'Cada venda é 1, 2, 3... (lanche, lata, porção).', 'kg' => 'O preço é o do quilo; no caixa digita o peso (ex.: 0,846 kg).', 'l' => 'O preço é o do litro; no caixa digita o volume (ex.: 0,350 L).'][$valorUnidade]) ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?= Campo::texto(['nome' => 'preco', 'rotulo' => ['un' => 'Preço de venda', 'kg' => 'Preço do quilo', 'l' => 'Preço do litro'][$unidadeVenda], 'valor' => $v('preco'), 'icone' => 'banknote', 'erro' => $erros['preco'] ?? null,
                    'dica' => $porPeso ? 'Exemplo: 59,90 o ' . ($unidadeVenda === 'kg' ? 'quilo' : 'litro') : 'Exemplo: 24,90', 'id' => 'campo-preco',
                    'attrs' => ['inputmode' => 'numeric', 'data-mask' => 'money', 'data-validate' => 'required', 'autocomplete' => 'off', 'placeholder' => '0,00', 'data-preco']]) ?>
                <?= Campo::selecao(['nome' => 'categoria', 'rotulo' => 'Categoria', 'valor' => $v('categoria'), 'icone' => 'tags', 'erro' => $erros['categoria'] ?? null, 'opcional' => true,
                    'vazio' => 'Sem categoria', 'dica' => 'Agrupa os produtos no cardápio (Lanches, Bebidas...).', 'attrs' => ['data-categoria']], $opcoesCategoria) ?>
                <div class="col-inteira" data-nova-categoria<?= $v('categoria') === ProdutoService::CATEGORIA_NOVA ? '' : ' hidden' ?>>
                    <?= Campo::texto(['nome' => 'nova_categoria', 'rotulo' => 'Nome da nova categoria', 'valor' => $v('nova_categoria'), 'icone' => 'plus', 'erro' => $erros['nova_categoria'] ?? null,
                        'opcional' => true, 'dica' => 'Ela é criada junto com o produto.', 'attrs' => ['maxlength' => 80, 'autocomplete' => 'off']]) ?>
                </div>
                <?= Campo::areaTexto(['nome' => 'descricao', 'rotulo' => 'Descrição', 'valor' => $v('descricao'), 'erro' => $erros['descricao'] ?? null, 'opcional' => true, 'classe' => 'col-inteira',
                    'dica' => 'O que vem no produto. Aparece para o cliente.', 'attrs' => ['maxlength' => 500, 'rows' => 3]]) ?>
                <?= Campo::texto(['nome' => 'codigo', 'rotulo' => 'Código', 'valor' => $v('codigo'), 'icone' => 'qr-code', 'erro' => $erros['codigo'] ?? null, 'opcional' => true,
                    'dica' => 'Para achar rápido no caixa. Exemplo: 101', 'attrs' => ['maxlength' => 40, 'autocomplete' => 'off']]) ?>
            </div>
            <?= Campo::alternador('disponivel', 'Disponível para venda', 'Desligue para pausar o produto sem apagar nada.', $v('disponivel') === '1') ?>
            <div class="produto-foto" id="campo-foto">
                <?php if (!empty($fotoAtual)): ?>
                    <img src="<?= $e(\Cardapim\Shared\MidiaUrl::publica((string) $fotoAtual)) ?>" alt="Foto atual do produto" width="96" height="96" loading="lazy">
                <?php endif; ?>
                <div class="opcao-campo">
                    <label for="foto-produto"><strong><?= empty($fotoAtual) ? 'Foto do produto' : 'Trocar a foto' ?></strong> <span class="field-optional">(opcional)</span></label>
                    <input id="foto-produto" type="file" name="foto" accept="image/png,image/jpeg,image/webp" aria-describedby="foto-dica">
                    <small class="texto-suave" id="foto-dica">PNG, JPG ou WebP, a partir de 300 x 275 pixels e até 5 MB. Aparece no cardápio e no iFood.</small>
                    <?php if (isset($erros['foto'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['foto']) ?></p><?php endif; ?>
                    <?php if (!empty($fotoAtual)): ?>
                        <label class="opcao-tirar"><input type="checkbox" name="tirar_foto" value="1"><span>Tirar a foto</span></label>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <?php if (isset($gruposComplemento) && is_array($gruposComplemento)):
            $marcados = array_map('strval', is_array($valores['grupos'] ?? null) ? $valores['grupos'] : []);
            $ordemGrupo = is_array($valores['ordem_grupo'] ?? null) ? $valores['ordem_grupo'] : [];
        ?>
            <section class="bloco" aria-labelledby="titulo-complementos" id="campo-complementos">
                <div class="bloco-cabecalho">
                    <h2 id="titulo-complementos"><?= Icon::svg('square-plus') ?>Complementos</h2>
                    <p>Escolhas que o cliente faz neste produto (adicionais, borda, molho...). Só para produto vendido por unidade.</p>
                </div>
                <?php if (isset($erros['complementos'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['complementos']) ?></p><?php endif; ?>
                <?php if ($gruposComplemento === []): ?>
                    <p class="texto-suave">Nenhum grupo cadastrado ainda. <a href="<?= $e($base . '/estoque/complementos/novo') ?>">Criar grupo de complementos</a></p>
                <?php else: ?>
                    <fieldset class="produto-grupos">
                        <legend class="sr-only">Grupos de complementos deste produto</legend>
                        <?php foreach ($gruposComplemento as $g): $gid = (string) $g['id']; ?>
                            <div class="produto-grupo">
                                <input type="checkbox" id="grupo-<?= $e($gid) ?>" name="grupos[]" value="<?= $e($gid) ?>"<?= in_array($gid, $marcados, true) ? ' checked' : '' ?>>
                                <label for="grupo-<?= $e($gid) ?>"><span><strong><?= $e($g['nome']) ?></strong>
                                    <small><?= $e(implode(', ', array_map(static fn (array $o): string => $o['nome'], array_slice($g['opcoes'], 0, 6))) . (count($g['opcoes']) > 6 ? '...' : '')) ?></small>
                                    <?php $gmin = (int) $g['minimo']; $gmax = (int) $g['maximo']; ?>
                                    <em class="produto-grupo-regra<?= $gmin > 0 ? ' is-obrigatorio' : '' ?>" data-regra-grupo><?= $e($gmin > 0
                                        ? 'Escolha obrigatória · ' . ($gmin === $gmax ? 'escolhe ' . $gmin : 'de ' . $gmin . ' a ' . $gmax)
                                        : 'Escolha opcional' . ($gmax > 1 ? ' · até ' . $gmax : '')) ?></em></span></label>
                                <label class="sr-only" for="ordem-<?= $e($gid) ?>">Posição do grupo <?= $e($g['nome']) ?></label>
                                <input class="campo-simples produto-grupo-ordem" id="ordem-<?= $e($gid) ?>" name="ordem_grupo[<?= $e($gid) ?>]" type="number" min="1" max="99" inputmode="numeric"
                                       value="<?= $e((string) ($ordemGrupo[$gid] ?? $ordemGrupo[(int) $gid] ?? '')) ?>" placeholder="Ordem" title="Ordem em que aparece">
                            </div>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="texto-suave">Ordem: 1 aparece primeiro. <a href="<?= $e($base . '/estoque/organizar#ordenar-grupos-produto') ?>">Organizar arrastando</a>. Se a escolha é obrigatória ou opcional vem do grupo, em <a href="<?= $e($base . '/estoque/complementos') ?>">Complementos</a>. <span data-regra-combo hidden>Neste produto, que é combo, vale o que você escolher em cada grupo na seção Combo, abaixo.</span></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (isset($comboDados) && is_array($comboDados) && isset($gruposComplemento) && is_array($gruposComplemento)):
            $comboAtivo = ($valores['combo_ativo'] ?? '') === '1';
            $fixosP = array_values(is_array($valores['combo_fixo_produto'] ?? null) ? $valores['combo_fixo_produto'] : []);
            $fixosQ = array_values(is_array($valores['combo_fixo_qtd'] ?? null) ? $valores['combo_fixo_qtd'] : []);
            $linhasFixos = min(\Cardapim\Modules\Catalog\Combo::MAX_FIXOS, max(4, count(array_filter($fixosP)) + 2));
            $opcoesCombo = $comboDados['opcoes'];
            // Limite de cada grupo neste combo (salvo, ou opcional ate o maximo do grupo).
            $limitesCombo = is_array($valores['combo_grupo'] ?? null) && !array_is_list($valores['combo_grupo']) ? $valores['combo_grupo'] : [];
        ?>
            <section class="bloco" aria-labelledby="titulo-combo" id="campo-combo" data-combo>
                <div class="bloco-cabecalho">
                    <h2 id="titulo-combo"><?= Icon::svg('boxes') ?>Combo</h2>
                    <p>Ao lançar, o combo vira os itens separados: cada um baixa o próprio estoque e sai na impressora dele. O preço do combo é dividido entre os itens.</p>
                </div>
                <input type="hidden" name="combo_enviado" value="1">
                <label class="alternador">
                    <span><strong>Este produto é um combo</strong><small>Ex.: Combo Família com 1 baião, 1 batata e 2 espetos à escolha.</small></span>
                    <input type="checkbox" name="combo_ativo" value="1" data-combo-ativo<?= $comboAtivo ? ' checked' : '' ?>><span class="alternador-chave" aria-hidden="true"></span>
                </label>
                <?php if (isset($erros['combo_ativo'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['combo_ativo']) ?></p><?php endif; ?>
                <div class="combo-corpo" data-combo-corpo<?= $comboAtivo ? '' : ' hidden' ?>>
                    <h3 class="combo-subtitulo">Itens inclusos <small>já vêm no combo, o cliente não tira</small></h3>
                    <?php if (isset($erros['combo_fixos'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['combo_fixos']) ?></p><?php endif; ?>
                    <div class="combo-fixos">
                        <?php for ($i = 0; $i < $linhasFixos; $i++): $sel = (string) ($fixosP[$i] ?? ''); ?>
                            <div class="combo-fixo">
                                <label class="sr-only" for="combo-fixo-<?= $i ?>">Item incluso <?= $i + 1 ?></label>
                                <select class="campo-simples" id="combo-fixo-<?= $i ?>" name="combo_fixo_produto[<?= $i ?>]" data-combo-fixo>
                                    <option value="">Escolha um produto</option>
                                    <?php foreach ($comboDados['produtos'] as $cp): ?>
                                        <option value="<?= (int) $cp['id'] ?>" data-centavos="<?= \Cardapim\Shared\Numero::centavos($cp['preco']) ?>"<?= $sel === (string) $cp['id'] ? ' selected' : '' ?>><?= $e($cp['nome']) ?> · <?= $e(\Cardapim\Shared\Numero::reais($cp['preco'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <label class="sr-only" for="combo-qtd-<?= $i ?>">Quantidade</label>
                                <input class="campo-simples combo-qtd" id="combo-qtd-<?= $i ?>" name="combo_fixo_qtd[<?= $i ?>]" type="number" min="1" max="30" inputmode="numeric" value="<?= $e((string) ($fixosQ[$i] ?? '1')) ?>" data-combo-qtd>
                            </div>
                        <?php endfor; ?>
                    </div>
                    <p class="combo-soma" data-combo-soma aria-live="polite"></p>
                    <label class="combo-maximo" for="combo-maximo"><span><strong>Máximo total de itens no combo</strong><small>Inclusos + escolhidos. Ex.: 4 com 2 inclusos = o cliente escolhe até 2. Vazio = sem limite.</small></span>
                        <input class="campo-simples" id="combo-maximo" name="combo_maximo" type="number" min="1" max="99" inputmode="numeric" value="<?= $e((string) ($valores['combo_maximo'] ?? '')) ?>"<?= isset($erros['combo_maximo']) ? ' aria-invalid="true"' : '' ?>></label>
                    <?php if (isset($erros['combo_maximo'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['combo_maximo']) ?></p><?php endif; ?>

                    <h3 class="combo-subtitulo">Escolhas do cliente <small>grupos marcados em Complementos, acima</small></h3>
                    <p class="texto-suave">Em cada opção: ligue a um produto (baixa o estoque e sai na impressora dele) e, se quiser, limite quantas dela cabem no combo. O valor a mais é o preço da opção no grupo. Em cada grupo, diga se a escolha é obrigatória ou opcional e quantos o cliente escolhe neste combo (vale no lugar do limite do grupo em Complementos).</p>
                    <?php if (isset($erros['combo_grupos'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['combo_grupos']) ?></p><?php endif; ?>
                    <?php if (isset($erros['combo_opcoes'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['combo_opcoes']) ?></p><?php endif; ?>
                    <p class="texto-suave" data-combo-sem-grupo>Nenhum grupo marcado em Complementos.</p>
                    <?php foreach ($gruposComplemento as $g): ?>
                        <?php $lim = $limitesCombo[(int) $g['id']] ?? ['minimo' => 0, 'maximo' => (int) $g['maximo']]; $gid = (int) $g['id']; ?>
                        <div class="combo-grupo" data-combo-grupo="<?= $gid ?>">
                            <h4><?= $e($g['nome']) ?> <small data-combo-regra></small></h4>
                            <?php $obrig = isset($lim['obrigatorio']) ? $lim['obrigatorio'] === '1' : (int) ($lim['minimo'] ?? 0) > 0; ?>
                            <div class="combo-limite" data-combo-limite>
                                <label class="combo-limite-campo" for="combo-gobr-<?= $gid ?>"><span>Escolha neste combo</span>
                                    <select class="campo-simples" id="combo-gobr-<?= $gid ?>" name="combo_grupo[<?= $gid ?>][obrigatorio]" data-combo-obrigatorio>
                                        <option value="1"<?= $obrig ? ' selected' : '' ?>>Obrigatória: o cliente tem que escolher</option>
                                        <option value="0"<?= $obrig ? '' : ' selected' ?>>Opcional: o cliente escolhe se quiser</option>
                                    </select></label>
                                <label class="combo-limite-campo" for="combo-gmin-<?= $gid ?>" data-combo-minimo<?= $obrig ? '' : ' hidden' ?>><span>Pelo menos</span>
                                    <input class="campo-simples combo-qtd" id="combo-gmin-<?= $gid ?>" name="combo_grupo[<?= $gid ?>][minimo]" type="number" min="1" max="30" inputmode="numeric" value="<?= max(1, (int) ($lim['minimo'] ?? 1)) ?>"></label>
                                <label class="combo-limite-campo" for="combo-gmax-<?= $gid ?>"><span>No máximo</span>
                                    <input class="campo-simples combo-qtd" id="combo-gmax-<?= $gid ?>" name="combo_grupo[<?= $gid ?>][maximo]" type="number" min="1" max="30" inputmode="numeric" value="<?= (int) ($lim['maximo'] ?? $g['maximo']) ?>"></label>
                            </div>
                            <?php foreach ($g['opcoes'] as $o): $oc = $opcoesCombo[(int) $o['id']] ?? ['id_produto' => null, 'maximo' => null]; $oid = (int) $o['id']; ?>
                                <div class="combo-opcao">
                                    <span class="combo-opcao-nome"><?= $e($o['nome']) ?><?= \Cardapim\Shared\Numero::centavos($o['preco']) > 0 ? ' <small>+' . $e(\Cardapim\Shared\Numero::reais($o['preco'])) . '</small>' : '' ?></span>
                                    <label class="sr-only" for="combo-op-<?= $oid ?>">Produto ligado a <?= $e($o['nome']) ?></label>
                                    <select class="campo-simples" id="combo-op-<?= $oid ?>" name="combo_opcao[<?= $oid ?>][produto]">
                                        <option value="">Sem produto (opção comum)</option>
                                        <?php foreach ($comboDados['produtos'] as $cp): ?>
                                            <option value="<?= (int) $cp['id'] ?>"<?= $oc['id_produto'] === (int) $cp['id'] ? ' selected' : '' ?>><?= $e($cp['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <label class="sr-only" for="combo-max-<?= $oid ?>">Máximo de <?= $e($o['nome']) ?></label>
                                    <input class="campo-simples combo-qtd" id="combo-max-<?= $oid ?>" name="combo_opcao[<?= $oid ?>][maximo]" type="number" min="1" max="30" inputmode="numeric" placeholder="Máx." title="Máximo desta opção no combo (vazio = livre)" value="<?= $oc['maximo'] !== null ? (int) $oc['maximo'] : '' ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (isset($meioDados) && is_array($meioDados)):
            $meioAtivo = ($valores['meio_ativo'] ?? '') === '1';
            $meioOrigem = ($valores['meio_origem'] ?? 'categoria') === 'produtos' ? 'produtos' : 'categoria';
            $meioMin = (int) ($valores['meio_minimo'] ?? 1);
            $meioMax = (int) ($valores['meio_maximo'] ?? 2);
            $meioRegra = (string) ($valores['meio_regra'] ?? 'fracionado');
            $meioSabores = array_map('strval', is_array($valores['meio_sabores'] ?? null) ? $valores['meio_sabores'] : []);
            $meioCategoria = (string) ($valores['meio_categoria'] ?? '');
        ?>
            <section class="bloco" aria-labelledby="titulo-especiais" id="campo-meio" data-meio>
                <div class="bloco-cabecalho">
                    <h2 id="titulo-especiais"><?= Icon::svg('sparkles') ?>Produtos especiais</h2>
                    <p>Modos especiais de venda para este produto.</p>
                </div>
                <input type="hidden" name="meio_enviado" value="1">
                <label class="alternador">
                    <span><strong>Meio a Meio</strong><small>O cliente escolhe os sabores. Ex.: pizza meia calabresa e meia mista. Cada sabor baixa a fração do próprio estoque (2 sabores = 0,5 de cada).</small></span>
                    <input type="checkbox" name="meio_ativo" value="1" data-meio-ativo<?= $meioAtivo ? ' checked' : '' ?>><span class="alternador-chave" aria-hidden="true"></span>
                </label>
                <?php if (isset($erros['meio_ativo'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['meio_ativo']) ?></p><?php endif; ?>
                <div class="combo-corpo meio-corpo" data-meio-corpo<?= $meioAtivo ? '' : ' hidden' ?>>
                    <h3 class="combo-subtitulo">Sabores <small>produtos vendidos por unidade, que não são combo nem Meio a Meio</small></h3>
                    <fieldset class="opcoes-modo meio-origem">
                        <legend class="sr-only">De onde vêm os sabores</legend>
                        <label class="opcao-modo">
                            <input type="radio" name="meio_origem" value="categoria" data-meio-origem<?= $meioOrigem === 'categoria' ? ' checked' : '' ?>>
                            <span><strong>Uma categoria inteira</strong><small>Ex.: todos os produtos de "Pizzas grandes". Produto novo na categoria já entra.</small></span>
                        </label>
                        <label class="opcao-modo">
                            <input type="radio" name="meio_origem" value="produtos" data-meio-origem<?= $meioOrigem === 'produtos' ? ' checked' : '' ?>>
                            <span><strong>Produtos escolhidos</strong><small>Marque um por um.</small></span>
                        </label>
                    </fieldset>
                    <div data-meio-parte="categoria"<?= $meioOrigem === 'categoria' ? '' : ' hidden' ?>>
                        <label class="combo-limite-campo" for="meio-categoria"><span>Categoria dos sabores</span>
                            <select class="campo-simples" id="meio-categoria" name="meio_categoria">
                                <option value="">Escolha a categoria</option>
                                <?php foreach ($categorias as $cat): ?>
                                    <option value="<?= (int) $cat['id'] ?>"<?= $meioCategoria === (string) $cat['id'] ? ' selected' : '' ?>><?= $e((string) $cat['nome']) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                    </div>
                    <div class="meio-sabores" data-meio-parte="produtos"<?= $meioOrigem === 'produtos' ? '' : ' hidden' ?>>
                        <?php if ($meioDados['candidatos'] === []): ?>
                            <p class="texto-suave">Nenhum produto vendido por unidade para escolher ainda.</p>
                        <?php else: foreach ($meioDados['candidatos'] as $cp): $sid = (int) $cp['id']; ?>
                            <label class="chip-opcao meio-sabor"><input type="checkbox" name="meio_sabores[]" value="<?= $sid ?>"<?= in_array((string) $sid, $meioSabores, true) ? ' checked' : '' ?>><span><?= $e($cp['nome']) ?> <small><?= $e(\Cardapim\Shared\Numero::reais($cp['preco'])) ?></small></span></label>
                        <?php endforeach; endif; ?>
                    </div>
                    <?php if (isset($erros['meio_sabores'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['meio_sabores']) ?></p><?php endif; ?>

                    <h3 class="combo-subtitulo">Quantos sabores <small>mínimo e máximo podem ser iguais: 2 e 2 = só sai com 2 sabores</small></h3>
                    <div class="combo-limite">
                        <label class="combo-limite-campo" for="meio-minimo"><span>Mínimo</span>
                            <select class="campo-simples" id="meio-minimo" name="meio_minimo">
                                <?php for ($n = 1; $n <= \Cardapim\Modules\Catalog\MeioAMeio::MAX_SABORES; $n++): ?><option value="<?= $n ?>"<?= $meioMin === $n ? ' selected' : '' ?>><?= $n ?></option><?php endfor; ?>
                            </select></label>
                        <label class="combo-limite-campo" for="meio-maximo"><span>Máximo</span>
                            <select class="campo-simples" id="meio-maximo" name="meio_maximo">
                                <?php for ($n = 1; $n <= \Cardapim\Modules\Catalog\MeioAMeio::MAX_SABORES; $n++): ?><option value="<?= $n ?>"<?= $meioMax === $n ? ' selected' : '' ?>><?= $n ?></option><?php endfor; ?>
                            </select></label>
                    </div>
                    <?php if (isset($erros['meio_quantidade'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['meio_quantidade']) ?></p><?php endif; ?>

                    <h3 class="combo-subtitulo">Preço</h3>
                    <fieldset class="opcoes-modo meio-regras">
                        <legend class="sr-only">Como o preço é calculado</legend>
                        <label class="opcao-modo">
                            <input type="radio" name="meio_regra" value="fracionado"<?= $meioRegra === 'fracionado' ? ' checked' : '' ?>>
                            <span><strong>Fracionado</strong><small>Soma dos sabores dividida pela quantidade. Ex.: R$ 40 + R$ 50 = R$ 45.</small></span>
                        </label>
                        <label class="opcao-modo">
                            <input type="radio" name="meio_regra" value="maior"<?= $meioRegra === 'maior' ? ' checked' : '' ?>>
                            <span><strong>Sabor mais caro</strong><small>Ex.: R$ 40 e R$ 50 = R$ 50.</small></span>
                        </label>
                        <label class="opcao-modo">
                            <input type="radio" name="meio_regra" value="personalizado"<?= $meioRegra === 'personalizado' ? ' checked' : '' ?>>
                            <span><strong>Preço personalizado</strong><small>Vale o preço deste produto, lá em cima, para qualquer sabor.</small></span>
                        </label>
                    </fieldset>
                    <?php if (isset($erros['meio_regra'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['meio_regra']) ?></p><?php endif; ?>
                    <p class="meio-aviso"><?= Icon::svg('info', 'icon-sm') ?><span>Produto Meio a Meio <strong>não é publicado no iFood</strong> por aqui. Monte a pizza direto no Portal do Parceiro do iFood: os pedidos chegam aqui e baixam o estoque dos sabores.</span></p>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!empty($opcoesProduto)): $ondeVende = ($valores['onde_vende'] ?? 'todos') === 'presencial' ? 'presencial' : 'todos'; ?>
            <section class="bloco" aria-labelledby="titulo-onde-vende" id="campo-onde-vende">
                <div class="bloco-cabecalho">
                    <h2 id="titulo-onde-vende"><?= Icon::svg('store') ?>Onde vende</h2>
                    <p>Alguns produtos só podem ser vendidos no restaurante. Exemplo: cerveja de garrafa com casco retornável.</p>
                </div>
                <fieldset class="opcoes-modo">
                    <legend class="sr-only">Onde este produto é vendido</legend>
                    <label class="opcao-modo">
                        <input type="radio" name="onde_vende" value="todos"<?= $ondeVende === 'todos' ? ' checked' : '' ?>>
                        <span><strong>No delivery e no restaurante</strong><small>Aparece no cardápio online, no iFood, no caixa e no garçom.</small></span>
                    </label>
                    <label class="opcao-modo">
                        <input type="radio" name="onde_vende" value="presencial"<?= $ondeVende === 'presencial' ? ' checked' : '' ?>>
                        <span><strong>Só no restaurante (mesa e balcão)</strong><small>Some do cardápio online e do iFood. Continua no caixa e no garçom.</small></span>
                    </label>
                </fieldset>
            </section>
        <?php endif; ?>

        <?php if (isset($impressorasProducao) && is_array($impressorasProducao)):
            $impMarcadas = array_map('strval', is_array($valores['impressoras'] ?? null) ? $valores['impressoras'] : []);
            $naoImprime = ($valores['nao_imprime'] ?? '') === '1';
        ?>
            <section class="bloco" aria-labelledby="titulo-impressoras" id="campo-impressoras">
                <div class="bloco-cabecalho">
                    <h2 id="titulo-impressoras"><?= Icon::svg('printer') ?>Sai na impressora</h2>
                    <p>Na via de produção, este produto sai só nas impressoras marcadas (pelo apelido do <?= marca_html() ?> Agent). Sem nenhuma marcada, sai na impressora padrão da produção.</p>
                </div>
                <?php if ($impressorasProducao === []): ?>
                    <p class="texto-suave">Nenhuma impressora cadastrada ainda. Cadastre no <?= marca_html() ?> Agent do computador e veja em <a href="<?= $e($base . '/integracoes/impressoras') ?>">Integrações &gt; Impressoras</a>.</p>
                <?php else: ?>
                    <input type="hidden" name="impressoras_enviado" value="1">
                    <?php if (!empty($opcoesProduto)): ?>
                        <label class="alternador">
                            <span><strong>Não imprime</strong><small>Este produto não sai em nenhuma impressora quando é lançado. Ex.: refrigerante pego no balcão.</small></span>
                            <input type="checkbox" name="nao_imprime" value="1" data-nao-imprime<?= $naoImprime ? ' checked' : '' ?>><span class="alternador-chave" aria-hidden="true"></span>
                        </label>
                    <?php endif; ?>
                    <fieldset class="produto-grupos produto-impressoras" data-impressoras-produto<?= $naoImprime ? ' hidden' : '' ?>>
                        <legend class="sr-only">Impressoras onde este produto sai</legend>
                        <?php foreach ($impressorasProducao as $imp): $iid = (string) $imp['id']; ?>
                            <div class="produto-grupo">
                                <input type="checkbox" id="impressora-<?= $e($iid) ?>" name="impressoras[]" value="<?= $e($iid) ?>"<?= in_array($iid, $impMarcadas, true) ? ' checked' : '' ?>>
                                <label for="impressora-<?= $e($iid) ?>"><span><strong><?= $e($imp['apelido']) ?></strong><small>Computador: <?= $e($imp['computador']) ?></small></span></label>
                            </div>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="texto-suave">Para marcar vários produtos de uma vez, use <a href="<?= $e($base . '/estoque/categorias') ?>">Categorias</a>.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="bloco" aria-labelledby="titulo-peso" data-bloco-peso<?= $porPeso ? '' : ' hidden' ?>>
            <div class="bloco-cabecalho">
                <h2 id="titulo-peso"><?= Icon::svg('scale') ?><span>Venda por <span data-nome-unidade><?= $unidadeVenda === 'l' ? 'litro' : 'quilo' ?></span></span></h2>
                <p>No caixa e no garçom a equipe digita o peso da balança. No cardápio online o cliente escolhe uma das porções abaixo.</p>
            </div>
            <div class="form-grade">
                <?= Campo::texto(['nome' => 'venda_minima', 'rotulo' => 'Quantidade mínima por venda', 'valor' => $v('venda_minima'), 'icone' => 'scale', 'erro' => $erros['venda_minima'] ?? null, 'opcional' => true,
                    'dica' => 'Evita lançar um peso pequeno por engano. Exemplo: 0,100 (100 gramas).', 'attrs' => ['inputmode' => 'numeric', 'data-mask' => 'peso', 'autocomplete' => 'off', 'placeholder' => '0,000']]) ?>
            </div>
            <fieldset class="porcoes" id="campo-porcoes">
                <legend>Porções do cardápio online <span class="field-optional">(opcional)</span></legend>
                <p class="ficha-ajuda">Sem porção, o produto só é vendido no caixa e no garçom. Exemplo: 0,250 · 0,500 · 1,000. O preço de cada uma sai do preço do <span data-nome-unidade><?= $unidadeVenda === 'l' ? 'litro' : 'quilo' ?></span>.</p>
                <?php if (isset($erros['porcoes'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['porcoes']) ?></p><?php endif; ?>
                <div class="porcoes-grade">
                    <?php foreach ($porcoesValores as $i => $porcao): ?>
                        <label class="porcao-campo">
                            <span class="sr-only">Porção <?= $i + 1 ?></span>
                            <input name="porcoes[]" value="<?= $e($porcao) ?>" inputmode="numeric" autocomplete="off" placeholder="0,000" data-mask="peso" data-porcao>
                            <span class="porcao-sigla" data-sigla-unidade><?= $unidadeVenda === 'l' ? 'L' : 'kg' ?></span>
                            <small class="porcao-preco" data-porcao-preco aria-live="polite"></small>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        </section>

        <section class="bloco" aria-labelledby="titulo-estoque">
            <div class="bloco-cabecalho">
                <h2 id="titulo-estoque"><?= Icon::svg('package') ?>Estoque deste produto</h2>
                <p>Escolha como cada venda mexe no estoque.</p>
            </div>
            <?php if (isset($erros['controle'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['controle']) ?></p><?php endif; ?>
            <fieldset class="opcoes-modo">
                <legend class="sr-only">Como controlar o estoque</legend>
                <label class="opcao-modo">
                    <input type="radio" name="controle" value="estoque"<?= $controle === 'estoque' ? ' checked' : '' ?> data-controle>
                    <span><strong>Baixar dos insumos (ficha técnica)</strong><small>Para o que você prepara: pizza, lanche, açaí. Cada venda tira os insumos da ficha abaixo; se um acabar, o produto sai de venda sozinho.</small></span>
                </label>
                <label class="opcao-modo">
                    <input type="radio" name="controle" value="proprio"<?= $controle === 'proprio' ? ' checked' : '' ?> data-controle>
                    <span><strong>Contar as unidades deste produto</strong><small>Para o que você compra pronto e revende: refrigerante, água, cerveja lata. Cada venda tira 1 e, quando zerar, sai de venda sozinho.</small></span>
                </label>
                <label class="opcao-modo">
                    <input type="radio" name="controle" value="livre"<?= $controle === 'livre' ? ' checked' : '' ?> data-controle>
                    <span><strong>Não controlar estoque</strong><small>O produto fica sempre à venda, até você pausar.</small></span>
                </label>
            </fieldset>

            <div class="ficha-area proprio-area" data-proprio-area<?= $controle === 'proprio' ? '' : ' hidden' ?>>
                <input type="hidden" name="estoque_quantidade_antes" value="<?= $e($v('estoque_quantidade_antes')) ?>">
                <div class="proprio-campos">
                    <?= Campo::texto(['nome' => 'estoque_quantidade', 'rotulo' => 'Quanto tem agora', 'valor' => $v('estoque_quantidade'), 'icone' => 'package',
                        'erro' => $erros['estoque_quantidade'] ?? null, 'sufixo' => $siglaVenda[$unidadeVenda], 'dica' => 'O que você tem hoje.',
                        // Nao e "required" no HTML: o campo fica escondido nas outras opcoes; o servidor confere.
                        'attrs' => ['inputmode' => 'decimal', 'data-mask' => 'quantity', 'placeholder' => 'Ex.: 10', 'autocomplete' => 'off', 'required' => false]]) ?>
                    <?= Campo::texto(['nome' => 'estoque_minimo_produto', 'rotulo' => 'Avisar quando chegar a', 'valor' => $v('estoque_minimo_produto'), 'icone' => 'bell',
                        'erro' => $erros['estoque_minimo_produto'] ?? null, 'opcional' => true, 'sufixo' => $siglaVenda[$unidadeVenda], 'dica' => 'Entra em "Precisa comprar".',
                        'attrs' => ['inputmode' => 'decimal', 'data-mask' => 'quantity', 'placeholder' => 'Ex.: 3', 'autocomplete' => 'off']]) ?>
                    <?= Campo::texto(['nome' => 'estoque_custo', 'rotulo' => 'Custo por unidade', 'valor' => $v('estoque_custo'), 'icone' => 'banknote',
                        'erro' => $erros['estoque_custo'] ?? null, 'opcional' => true, 'dica' => 'Mostra quanto sobra em cada venda.',
                        'attrs' => ['inputmode' => 'numeric', 'data-mask' => 'money', 'placeholder' => '0,00', 'autocomplete' => 'off']]) ?>
                </div>
                <p class="ficha-ajuda">Chegou mais? Use <strong>Somar</strong> na lista de produtos ou em <strong>Precisa comprar</strong>, no resumo do estoque.</p>
            </div>

            <div class="ficha-area" data-ficha-area<?= $controle === 'estoque' ? '' : ' hidden' ?>>
                <h3 class="ficha-titulo" id="campo-ficha">Ficha técnica: o que vai em <strong data-ficha-unidade-venda><?= $e($nomeUnidade) ?></strong> do produto</h3>
                <?php if ($insumos === []): ?>
                    <div class="notice notice-info">
                        <?= Icon::svg('info') ?>
                        <div><strong>Você ainda não tem insumos.</strong><p>Cadastre primeiro os insumos (pão, carne, bebidas...) e depois volte aqui. <a href="<?= $e($base . '/estoque/insumos/novo') ?>">Cadastrar insumo</a></p></div>
                    </div>
                <?php else: ?>
                    <p class="ficha-ajuda">Exemplo: um hambúrguer leva <strong>1 un</strong> de pão e <strong>0,080 kg</strong> de carne (80 gramas). Comprado pronto? Cadastre como insumo por unidade e use 1 un.</p>
                    <?php if (isset($erros['ficha'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['ficha']) ?></p><?php endif; ?>
                    <div class="ficha" data-ficha>
                        <?php foreach ($fichaInsumos as $i => $idInsumo): ?>
                            <?= $linhaFicha((string) $idInsumo, (string) ($fichaQtds[$i] ?? ''), (string) ($fichaFlags[$i] ?? '1')) ?>
                        <?php endforeach; ?>
                    </div>
                    <template data-ficha-modelo><?= $linhaFicha('', '') ?></template>
                    <button class="link-acao" type="button" data-ficha-adicionar><?= Icon::svg('plus', 'icon-sm') ?>Adicionar insumo</button>
                    <p class="ficha-resumo" data-ficha-resumo hidden aria-live="polite"></p>
                <?php endif; ?>
            </div>
            <?php if (!empty($agendamentosDisponiveis)): ?>
                <input type="hidden" name="agendamento_form" value="1">
                <div class="ficha-area">
                    <label class="opcao-modo">
                        <input type="checkbox" id="campo-permite_agendamento" name="permite_agendamento" value="1" data-permite-agendamento<?= $v('permite_agendamento') === '1' ? ' checked' : '' ?>>
                        <span><strong>Permitir agendamento</strong><small>Quando o estoque acabar, permita encomendar este produto para uma data futura.</small></span>
                    </label>
                    <?php if (isset($erros['permite_agendamento'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['permite_agendamento']) ?></p><?php endif; ?>
                    <div data-config-agendamento<?= $v('permite_agendamento') === '1' ? '' : ' hidden' ?>>
                        <h3 class="ficha-titulo">Configurações de agendamento</h3>
                        <div class="proprio-campos">
                            <?php foreach (['antecedencia' => ['Antecedência mínima', '24', 'horas'], 'prazo_maximo' => ['Prazo máximo para agendamento', '30', 'dias']] as $campo => [$rotulo, $padrao, $unidadePadrao]): ?>
                                <?= Campo::texto(['nome' => 'agendamento_' . $campo, 'rotulo' => $rotulo, 'valor' => $v('agendamento_' . $campo) !== '' ? $v('agendamento_' . $campo) : $padrao,
                                    'erro' => $erros['agendamento_' . $campo] ?? null, 'attrs' => ['inputmode' => 'numeric', 'autocomplete' => 'off', 'required' => false]]) ?>
                                <?= Campo::selecao(['nome' => 'agendamento_' . $campo . '_unidade', 'rotulo' => 'Unidade de tempo — ' . $rotulo, 'valor' => $v('agendamento_' . $campo . '_unidade') ?: $unidadePadrao],
                                    ['minutos' => 'Minutos', 'horas' => 'Horas', 'dias' => 'Dias']) ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <div class="form-acoes">
            <a class="btn btn-outline" href="<?= $e($base . '/estoque/produtos') ?>">Cancelar</a>
            <button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?><?= $novo ? 'Cadastrar produto' : 'Salvar alterações' ?></button>
        </div>
    </form>

    <?php if (!empty($fiscalProdutosDisponivel)): ?>
        <section class="bloco" aria-labelledby="titulo-dados-fiscais">
            <div class="bloco-cabecalho"><h2 id="titulo-dados-fiscais"><?= Icon::svg('receipt-text') ?> Dados fiscais</h2><p><?= $novo?'Cadastre o produto normalmente. Depois, configure os dados fiscais sem alterar o cadastro comercial.':'Configure a classificação e o perfil tributário separadamente do cadastro comercial.' ?></p></div>
            <?php if (!$novo): ?><a class="btn btn-outline" href="<?= $e($base.'/fiscal/produtos/'.(int)$produto['id']) ?>">Configurar dados fiscais</a><?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if (!$novo): ?>
        <section class="bloco bloco-perigo" aria-labelledby="titulo-excluir">
            <div class="bloco-cabecalho">
                <h2 id="titulo-excluir"><?= Icon::svg('trash') ?>Excluir produto</h2>
                <p>Prefere só tirar do cardápio por um tempo? Desligue "Disponível para venda".</p>
            </div>
            <form method="post" action="<?= $e($base . '/estoque/produtos/' . (int) $produto['id'] . '/excluir') ?>"
                  data-confirm="O produto e a ficha técnica dele serão apagados. Isso não pode ser desfeito."
                  data-confirm-titulo="Excluir &quot;<?= $e((string) $produto['nome']) ?>&quot;?" data-confirm-acao="Excluir produto" data-confirm-perigo="1">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-perigo btn-sm" type="submit"><?= Icon::svg('trash', 'icon-sm') ?>Excluir este produto</button>
            </form>
        </section>
    <?php endif; ?>
</div>
