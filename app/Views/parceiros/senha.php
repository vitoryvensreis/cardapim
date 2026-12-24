<?php
/** Esqueci minha senha: pedir o link e criar a senha nova. Espera: $etapa ('pedir'|'nova'), $b, $csrf, $erros, $erroGeral. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="auth" aria-labelledby="pc-senha">
    <div class="shell auth-layout pc-so-um">
        <div class="auth-card">
            <h1 id="pc-senha"><?= $etapa === 'nova' ? 'Crie sua<br> <em>senha nova.</em>' : 'Esqueceu<br> <em>a senha?</em>' ?></h1>
            <p class="auth-lead"><?= $etapa === 'nova' ? 'Use pelo menos 8 caracteres.' : 'Digite seu usuário ou e-mail. Enviamos um link para criar outra.' ?></p>
            <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
            <form class="auth-form" method="post" action="<?= $e($b . ($etapa === 'nova' ? '/nova-senha' : '/recuperar-senha')) ?>" novalidate data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?php if ($etapa === 'nova'): ?>
                    <?= Campo::texto(['nome' => 'senha', 'rotulo' => 'Senha nova', 'tipo' => 'password', 'icone' => 'lock', 'senha' => true, 'erro' => $erros['senha'] ?? null, 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 128, 'data-validate' => 'password']]) ?>
                    <?= Campo::texto(['nome' => 'senha_confirmacao', 'rotulo' => 'Repita a senha', 'tipo' => 'password', 'icone' => 'lock', 'erro' => $erros['senha_confirmacao'] ?? null, 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 128]]) ?>
                <?php else: ?>
                    <?= Campo::texto(['nome' => 'identificacao', 'rotulo' => 'Usuário ou e-mail', 'icone' => 'user', 'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'maxlength' => 190]]) ?>
                <?php endif; ?>
                <button class="btn btn-wine btn-lg btn-block" type="submit"><?= Icon::svg('check') ?><span><?= $etapa === 'nova' ? 'Salvar senha' : 'Enviar link' ?></span></button>
            </form>
            <p class="auth-switch"><a href="<?= $e($b) ?>/entrar">Voltar para entrar</a></p>
        </div>
    </div>
</section>
