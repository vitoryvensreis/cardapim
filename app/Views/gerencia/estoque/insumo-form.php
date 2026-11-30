<?php
/**
 * Cadastro/edicao de insumo. Espera: $insumo (null = novo), $valores, $erros, $usos (nomes de produtos), $base, $csrf.
 */
use Cardapim\Core\Icon;
use Cardapim\Modules\Inventory\UnidadeMedida;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $campo): string => is_string($valores[$campo] ?? null) ? $valores[$campo] : '';
$novo = $insumo === null;
$controleLiberado = !empty($controleInsumoLiberado);
$controla = $v('controla_estoque') !== '0';
$precisaConfirmar = !$novo && (int) ($insumo['controla_estoque'] ?? 1) === 1;
$acao = $novo ? $base . '/estoque/insumos' : $base . '/estoque/insumos/' . (int) $insumo['id'];
$unidadeAtual = UnidadeMedida::tryFrom($v('unidade'));
$sigla = $unidadeAtual?->sigla() ?? '';
$travada = !$novo && $usos !== [];
$exemplos = [
    'un' => ['Por unidade', 'Pão, lata de refrigerante, ovo, espetinho pronto', 'package'],
    'kg' => ['Por quilo (kg)', 'Carne, queijo, batata, farinha', 'scale'],
    'l' => ['Por litro (L)', 'Óleo, leite, chope, molho', 'coffee'],
];
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/estoque/insumos') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Insumos</a>
            <h1><?= $novo ? 'Novo insumo' : $e('Editar: ' . $insumo['nome']) ?></h1>
            <p>Insumo é tudo que você compra para preparar ou revender: ingredientes, bebidas, embalagens.</p>
        </div>
    </header>

    <?= Campo::resumoErros($erros) ?>

    <form method="post" action="<?= $e($acao) ?>" novalidate data-validate-form data-insumo-form>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

        <section class="bloco" aria-labelledby="titulo-insumo">
            <div class="bloco-cabecalho"><h2 id="titulo-insumo"><?= Icon::svg('wheat') ?>Dados do insumo</h2></div>
            <?= Campo::texto(['nome' => 'nome', 'rotulo' => 'Nome', 'valor' => $v('nome'), 'icone' => 'wheat', 'erro' => $erros['nome'] ?? null,
                'dica' => 'Exemplo: Carne de hambúrguer', 'attrs' => ['maxlength' => 120, 'data-validate' => 'required', 'autocomplete' => 'off']]) ?>

            <fieldset class="opcoes-modo opcoes-unidade" id="campo-unidade">
                <legend class="rotulo-grupo">Como você conta este insumo?</legend>
                <?php foreach ($exemplos as $valor => [$titulo, $exemplo, $icone]):
                    $marcado = $v('unidade') === $valor;
                ?>
                    <label class="opcao-modo">
                        <input type="radio" name="unidade" value="<?= $valor ?>"<?= $marcado ? ' checked' : '' ?><?= $travada && !$marcado ? ' disabled' : '' ?>
                               data-unidade="<?= $e(UnidadeMedida::from($valor)->sigla()) ?>">
                        <span><strong><?= $e($titulo) ?></strong><small><?= $e($exemplo) ?></small></span>
                    </label>
                <?php endforeach; ?>
                <?php if (isset($erros['unidade'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['unidade']) ?></p><?php endif; ?>
                <?php if ($travada): ?>
                    <p class="field-msg"><?= Icon::svg('lock', 'icon-sm') ?> A unidade não pode mudar porque o insumo está na ficha de: <?= $e(implode(', ', $usos)) ?>.</p>
                <?php endif; ?>
            </fieldset>
        </section>

        <section class="bloco" aria-labelledby="titulo-quantidade">
            <div class="bloco-cabecalho">
                <h2 id="titulo-quantidade"><?= Icon::svg('boxes') ?>Quantidade</h2>
                <p>Pode usar casas decimais em quilo e litro. Exemplo: 2,5 kg.</p>
            </div>
            <?php if ($controleLiberado): ?>
                <fieldset class="opcoes-modo">
                    <legend class="rotulo-grupo">Como controlar a quantidade?</legend>
                    <label class="opcao-modo">
                        <input type="radio" name="controla_estoque" value="1"<?= $controla ? ' checked' : '' ?> data-insumo-controle>
                        <span><strong>Controlar a quantidade</strong><small>Desconta o consumo nas vendas e avisa quando estiver acabando.</small></span>
                    </label>
                    <label class="opcao-modo">
                        <input type="radio" name="controla_estoque" value="0"<?= !$controla ? ' checked' : '' ?> data-insumo-controle>
                        <span><strong>Não controlar a quantidade</strong><small>Continua na ficha técnica sem baixa de estoque. Para bloquear a venda, use Pausar na lista.</small></span>
                    </label>
                    <?php if (isset($erros['controla_estoque'])): ?><p class="field-msg ficha-erro" role="alert"><?= $e($erros['controla_estoque']) ?></p><?php endif; ?>
                </fieldset>
                <?php if ($precisaConfirmar): ?>
                    <label class="opcao-modo" data-insumo-confirmacao>
                        <input type="checkbox" name="confirmar_zerar" value="1"<?= $v('confirmar_zerar') === '1' ? ' checked' : '' ?>>
                        <span><strong>Confirmo que a quantidade e o estoque mínimo serão zerados</strong><small>O histórico dos pedidos será mantido. Para voltar a controlar, informe o saldo atual.</small></span>
                    </label>
                <?php endif; ?>
            <?php endif; ?>
            <div class="form-grade" data-insumo-quantidades>
                <?= Campo::texto(['nome' => 'estoque_atual', 'rotulo' => 'Quanto tem agora', 'valor' => $v('estoque_atual'), 'icone' => 'package', 'erro' => $erros['estoque_atual'] ?? null,
                    'sufixo' => $sigla, 'dica' => 'O que está na prateleira hoje.', 'opcional' => true, 'attrs' => ['inputmode' => 'decimal', 'data-mask' => 'quantity', 'autocomplete' => 'off', 'placeholder' => '0']]) ?>
                <?= Campo::texto(['nome' => 'estoque_minimo', 'rotulo' => 'Estoque mínimo', 'valor' => $v('estoque_minimo'), 'icone' => 'bell', 'erro' => $erros['estoque_minimo'] ?? null,
                    'sufixo' => $sigla, 'dica' => 'Quando chegar nesse número, avisamos que é hora de comprar.', 'opcional' => true, 'attrs' => ['inputmode' => 'decimal', 'data-mask' => 'quantity', 'autocomplete' => 'off', 'placeholder' => '0']]) ?>
            </div>
            <div class="form-grade">
                <?= Campo::texto(['nome' => 'custo_unitario', 'rotulo' => 'Quanto você paga', 'valor' => $v('custo_unitario'), 'icone' => 'banknote', 'erro' => $erros['custo_unitario'] ?? null,
                    'sufixo' => $sigla !== '' ? 'por ' . $sigla : '', 'opcional' => true, 'dica' => 'Preço de compra de 1 unidade, 1 kg ou 1 litro. Ajuda a calcular o custo dos produtos.',
                    'attrs' => ['inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => 'R$ 0,00', 'data-custo']]) ?>
            </div>
            <?php if (!$controleLiberado): ?>
                <?= Campo::alternador('ativo', 'Insumo ativo', 'Desativado, ele some das listas e os produtos que usam ele saem de venda.', $v('ativo') === '1') ?>
            <?php endif; ?>
        </section>

        <div class="form-acoes">
            <a class="btn btn-outline" href="<?= $e($base . '/estoque/insumos') ?>">Cancelar</a>
            <button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?><?= $novo ? 'Cadastrar insumo' : 'Salvar alterações' ?></button>
        </div>
    </form>

    <?php if (!$novo): ?>
        <section class="bloco bloco-perigo" aria-labelledby="titulo-excluir">
            <div class="bloco-cabecalho">
                <h2 id="titulo-excluir"><?= Icon::svg('trash') ?>Excluir insumo</h2>
                <p><?= $usos === [] ? 'Remover da lista sem apagar o histórico de estoque.' : 'Este insumo ainda está em fichas técnicas. Se excluir, os produtos que o utilizam ficarão indisponíveis até atualizar suas fichas.' ?></p>
            </div>
            <form method="post" action="<?= $e($base . '/estoque/insumos/' . (int) $insumo['id'] . '/excluir') ?>"
                  data-confirm="O insumo será removido da lista, mas o histórico será preservado. Produtos e complementos que ainda o utilizam ficarão indisponíveis até você corrigir suas fichas técnicas."
                  data-confirm-titulo="Excluir &quot;<?= $e((string) $insumo['nome']) ?>&quot;?" data-confirm-acao="Excluir insumo" data-confirm-perigo="1">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-perigo btn-sm" type="submit"><?= Icon::svg('trash', 'icon-sm') ?>Excluir este insumo</button>
            </form>
        </section>
    <?php endif; ?>
</div>
