<?php
/**
 * Criar/editar promocao. Espera: $promocao (null = nova), $planos (pagos), $valores, $erros, $link, $testePadrao, $base, $csrf.
 * A previa em linguagem simples (data-previa) e montada pelo promocoes.js com os campos do formulario.
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Gerencia\AssinaturaService;
use Cardapim\Services\Plataforma\PromocaoService;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $c): string => is_string($valores[$c] ?? null) ? (string) $valores[$c] : '';
$nova = $promocao === null;
$dias = $v('dias_gratis') !== '' ? $v('dias_gratis') : '0';
$tipo = in_array($v('desconto_tipo'), ['percentual', 'valor'], true) ? $v('desconto_tipo') : 'nenhum';
$escolher = $v('planos_modo') === 'escolher';
$marcados = array_map('strval', is_array($valores['planos'] ?? null) ? $valores['planos'] : []);
$opcoesDias = [
    '0' => ['Sem dias extras', $testePadrao > 0 ? 'Usa o padrão do sistema: ' . (int) $testePadrao . ' dias' : 'A 1ª cobrança vem logo após o cadastro'],
    '7' => ['7 dias grátis', 'Uma semana para testar'],
    '15' => ['15 dias grátis', 'Duas semanas'],
    '30' => ['1º mês grátis', '30 dias sem cobrança'],
    'outro' => ['Outro', 'Você escolhe quantos dias'],
];
$opcoesDesconto = [
    'nenhum' => ['Sem desconto', 'Paga o valor cheio do plano'],
    'percentual' => ['Desconto em %', 'Ex.: 50% nos 3 primeiros meses'],
    'valor' => ['Desconto em R$', 'Ex.: R$ 30 a menos no 1º mês'],
];
$erroEm = static fn (string $c): string => isset($erros[$c]) ? '<p class="field-msg ficha-erro" role="alert">' . $e($erros[$c]) . '</p>' : '';
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/promocoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Promoções</a>
            <h1><?= $nova ? 'Nova promoção' : $e((string) $promocao['nome']) ?></h1>
            <p><?= $nova ? 'Escolha o que o restaurante ganha. O resto já vem pronto.' : 'Mudanças valem para os próximos cadastros. Quem já usou mantém o que foi combinado.' ?></p>
        </div>
    </header>

    <?= Campo::resumoErros($erros) ?>

    <form method="post" action="<?= $e($base . '/promocoes' . ($nova ? '' : '/' . (int) $promocao['id'])) ?>" novalidate data-validate-form data-promocao-form>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

        <section class="bloco" aria-labelledby="titulo-nome">
            <div class="bloco-cabecalho"><h2 id="titulo-nome"><?= Icon::svg('ticket-percent') ?>Nome e código</h2></div>
            <div class="form-grade promocao-grade-2">
                <?= Campo::texto(['nome' => 'nome', 'rotulo' => 'Nome da promoção', 'valor' => $v('nome'), 'icone' => 'tag', 'erro' => $erros['nome'] ?? null,
                    'dica' => 'Só você vê. Ex.: Natal 2026, Parceiros Sunne.', 'attrs' => ['maxlength' => 80, 'autocomplete' => 'off', 'data-promocao-nome' => true]]) ?>
                <?= Campo::texto(['nome' => 'codigo', 'rotulo' => 'Código do cupom', 'valor' => $v('codigo'), 'icone' => 'ticket-percent', 'erro' => $erros['codigo'] ?? null,
                    'dica' => 'O restaurante digita este código. Deixe em branco para criar a partir do nome.', 'opcional' => true,
                    'attrs' => ['maxlength' => 30, 'autocomplete' => 'off', 'autocapitalize' => 'characters', 'spellcheck' => 'false', 'placeholder' => 'NATAL2026', 'data-promocao-codigo' => true]]) ?>
            </div>
        </section>

        <section class="bloco" aria-labelledby="titulo-beneficio">
            <div class="bloco-cabecalho">
                <h2 id="titulo-beneficio"><?= Icon::svg('gift') ?>O que o restaurante ganha</h2>
                <p>Escolha dias grátis, desconto nas primeiras cobranças ou os dois juntos.</p>
            </div>

            <h3 class="promocao-subtitulo">Dias grátis</h3>
            <fieldset class="opcoes-modo promocao-opcoes" id="campo-dias_gratis">
                <legend class="sr-only">Dias grátis</legend>
                <?php foreach ($opcoesDias as $valor => [$rotulo, $explica]): ?>
                    <label class="opcao-modo">
                        <input type="radio" name="dias_gratis" value="<?= $e((string) $valor) ?>"<?= $dias === (string) $valor ? ' checked' : '' ?> data-dias>
                        <span><strong><?= $e($rotulo) ?></strong><small><?= $e($explica) ?></small></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <div class="form-grade promocao-grade-2" data-dias-outro<?= $dias === 'outro' ? '' : ' hidden' ?>>
                <?= Campo::texto(['nome' => 'dias_outro', 'rotulo' => 'Quantos dias grátis', 'valor' => $v('dias_outro'), 'icone' => 'calendar', 'opcional' => true,
                    'sufixo' => 'dias', 'attrs' => ['inputmode' => 'numeric', 'maxlength' => 3, 'autocomplete' => 'off', 'data-dias-numero' => true]]) ?>
            </div>
            <?= $erroEm('dias_gratis') ?>

            <h3 class="promocao-subtitulo">Desconto nas primeiras cobranças</h3>
            <fieldset class="opcoes-modo promocao-opcoes" id="campo-desconto_tipo">
                <legend class="sr-only">Desconto</legend>
                <?php foreach ($opcoesDesconto as $valor => [$rotulo, $explica]): ?>
                    <label class="opcao-modo">
                        <input type="radio" name="desconto_tipo" value="<?= $e($valor) ?>"<?= $tipo === $valor ? ' checked' : '' ?> data-desconto-tipo>
                        <span><strong><?= $e($rotulo) ?></strong><small><?= $e($explica) ?></small></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <div class="form-grade promocao-grade-2" data-desconto-campos<?= $tipo === 'nenhum' ? ' hidden' : '' ?>>
                <div data-so-percentual<?= $tipo === 'percentual' ? '' : ' hidden' ?>>
                    <?= Campo::texto(['nome' => 'desconto_percentual', 'rotulo' => 'Desconto', 'valor' => $v('desconto_percentual'), 'icone' => 'percent', 'erro' => $erros['desconto_percentual'] ?? null,
                        'dica' => 'De 1% a ' . PromocaoService::PERCENTUAL_MAXIMO . '%.', 'opcional' => true, 'sufixo' => '%',
                        'attrs' => ['inputmode' => 'decimal', 'maxlength' => 5, 'autocomplete' => 'off', 'placeholder' => '50']]) ?>
                </div>
                <div data-so-valor<?= $tipo === 'valor' ? '' : ' hidden' ?>>
                    <?= Campo::texto(['nome' => 'desconto_reais', 'rotulo' => 'Desconto', 'valor' => $v('desconto_reais'), 'icone' => 'banknote', 'erro' => $erros['desconto_reais'] ?? null,
                        'dica' => 'Valor a menos em cada cobrança.', 'opcional' => true,
                        'attrs' => ['inputmode' => 'decimal', 'autocomplete' => 'off', 'data-mask' => 'money', 'placeholder' => '0,00']]) ?>
                </div>
                <?= Campo::texto(['nome' => 'desconto_faturas', 'rotulo' => 'Em quantas cobranças', 'valor' => $v('desconto_faturas'), 'icone' => 'repeat', 'erro' => $erros['desconto_faturas'] ?? null,
                    'dica' => 'As primeiras, de 1 a ' . PromocaoService::FATURAS_MAXIMO . '. Depois volta ao valor cheio.', 'opcional' => true, 'sufixo' => 'cobranças',
                    'attrs' => ['inputmode' => 'numeric', 'maxlength' => 2, 'autocomplete' => 'off']]) ?>
            </div>
            <p class="texto-suave" data-desconto-nota<?= $tipo === 'nenhum' ? ' hidden' : '' ?>><?= Icon::svg('info', 'icon-sm') ?>Nenhuma cobrança fica abaixo de R$ 5,00, o mínimo do Asaas.</p>
        </section>

        <section class="bloco" aria-labelledby="titulo-planos">
            <div class="bloco-cabecalho"><h2 id="titulo-planos"><?= Icon::svg('tags') ?>Vale para quais planos</h2></div>
            <fieldset class="opcoes-modo promocao-opcoes" id="campo-planos">
                <legend class="sr-only">Planos</legend>
                <label class="opcao-modo">
                    <input type="radio" name="planos_modo" value="todos"<?= $escolher ? '' : ' checked' ?> data-planos-modo>
                    <span><strong>Todos os planos pagos</strong><small>Inclui os planos criados depois.</small></span>
                </label>
                <label class="opcao-modo">
                    <input type="radio" name="planos_modo" value="escolher"<?= $escolher ? ' checked' : '' ?> data-planos-modo>
                    <span><strong>Escolher planos</strong><small>Só os planos marcados aceitam o cupom.</small></span>
                </label>
            </fieldset>
            <div class="promocao-planos" data-planos-lista<?= $escolher ? '' : ' hidden' ?>>
                <?php if ($planos === []): ?>
                    <p class="texto-suave"><?= Icon::svg('info', 'icon-sm') ?>Nenhum plano pago criado ainda.</p>
                <?php endif; ?>
                <?php foreach ($planos as $p): ?>
                    <label class="check-mini promocao-plano">
                        <input type="checkbox" name="planos[]" value="<?= (int) $p['id'] ?>"<?= in_array((string) $p['id'], $marcados, true) ? ' checked' : '' ?>>
                        <span><strong><?= $e((string) $p['nome']) ?></strong> · <?= $e(AssinaturaService::preco((string) $p['valor'], (string) $p['periodo'])) ?>
                            <?php if ((int) $p['visibilidade'] !== 1): ?><small class="texto-suave">(só com convite)</small><?php endif; ?>
                            <?php if ((int) $p['ativo'] !== 1): ?><small class="texto-suave">(pausado)</small><?php endif; ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?= $erroEm('planos') ?>
        </section>

        <section class="bloco" aria-labelledby="titulo-limites">
            <div class="bloco-cabecalho">
                <h2 id="titulo-limites"><?= Icon::svg('calendar') ?>Validade e limite</h2>
                <p>Opcional. Em branco: vale até você pausar, sem limite de usos.</p>
            </div>
            <div class="form-grade promocao-grade-2">
                <?= Campo::texto(['nome' => 'valida_ate', 'rotulo' => 'Vale até', 'valor' => $v('valida_ate'), 'icone' => 'calendar', 'erro' => $erros['valida_ate'] ?? null,
                    'tipo' => 'date', 'dica' => 'O cupom vale até o fim deste dia.', 'opcional' => true]) ?>
                <?= Campo::texto(['nome' => 'limite_usos', 'rotulo' => 'Limite de usos', 'valor' => $v('limite_usos'), 'icone' => 'store', 'erro' => $erros['limite_usos'] ?? null,
                    'dica' => 'Quantos restaurantes podem usar no total.', 'opcional' => true, 'sufixo' => 'restaurantes',
                    'attrs' => ['inputmode' => 'numeric', 'maxlength' => 7, 'autocomplete' => 'off']]) ?>
            </div>
            <?= Campo::alternador('ativo', 'Cupom valendo', 'Desligado: ninguém novo usa o cupom. Quem já usou continua com o benefício.', $v('ativo') !== '') ?>
        </section>

        <div class="notice notice-info promocao-previa" role="status" aria-live="polite">
            <?= Icon::svg('info') ?>
            <div><strong>Como fica para o restaurante</strong><p data-previa data-teste-padrao="<?= (int) $testePadrao ?>">Escolha os benefícios acima.</p></div>
        </div>

        <?php if ($link !== null): ?>
            <div class="convite-caixa">
                <span class="convite-rotulo"><?= Icon::svg('link', 'icon-sm') ?>Link com o cupom aplicado</span>
                <code class="convite-link"><?= $e($link) ?></code>
                <div class="convite-acoes"><button class="btn btn-wine btn-sm" type="button" data-copiar="<?= $e($link) ?>"><?= Icon::svg('copy', 'icon-sm') ?>Copiar link</button></div>
                <span class="texto-suave" data-copiado role="status"></span>
            </div>
        <?php endif; ?>

        <div class="form-acoes">
            <a class="btn btn-outline" href="<?= $e($base . '/promocoes') ?>">Cancelar</a>
            <button class="btn btn-primary" type="submit"><?= Icon::svg('check', 'icon-sm') ?><span><?= $nova ? 'Criar promoção' : 'Salvar promoção' ?></span></button>
        </div>
    </form>
</div>
