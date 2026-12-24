<?php
/** Cadastro do influenciador. Espera: $b, $csrf, $erros, $erroGeral, $enviado. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $k): string => is_string($enviado[$k] ?? null) ? mb_substr($enviado[$k], 0, 200) : '';
$asideTitle = 'Cadastro grátis.';
$asideTitleEm = 'Comissão de verdade.';
$asideItems = [['badge-check', 'Análise rápida', 'Conferimos seus dados e avisamos por e-mail.'], ['shield-check', 'Dados protegidos', 'Seu CPF e sua chave Pix ficam cifrados.'], ['store', 'Você escolhe', 'Só divulga os restaurantes que quiser.']];
?>
<section class="auth" aria-labelledby="pc-cadastro">
    <div class="shell auth-layout">
        <?php require __DIR__ . '/../partials/auth-aside.php'; ?>
        <div class="auth-card auth-card-wide">
            <h1 id="pc-cadastro">Seja um<br> <em>parceiro.</em></h1>
            <p class="auth-lead">Use seus dados reais. O Pix das comissões precisa estar no seu CPF ou CNPJ.</p>
            <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
            <form class="auth-form" method="post" action="<?= $e($b) ?>/cadastro" novalidate data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="form-group">
                    <legend><span>1</span>Quem é você</legend>
                    <?= Campo::texto(['nome' => 'nome', 'rotulo' => 'Nome completo', 'valor' => $v('nome'), 'icone' => 'user', 'erro' => $erros['nome'] ?? null, 'dica' => 'Como está no seu documento.', 'attrs' => ['autocomplete' => 'name', 'maxlength' => 120]]) ?>
                    <div class="pc-linha">
                        <?= Campo::texto(['nome' => 'cpf', 'rotulo' => 'CPF', 'valor' => $v('cpf'), 'icone' => 'id-card', 'erro' => $erros['cpf'] ?? null, 'attrs' => ['inputmode' => 'numeric', 'data-mask' => 'cpf', 'data-validate' => 'cpf', 'maxlength' => 14, 'autocomplete' => 'off']]) ?>
                        <?= Campo::texto(['nome' => 'nascimento', 'rotulo' => 'Nascimento', 'tipo' => 'date', 'valor' => $v('nascimento'), 'erro' => $erros['nascimento'] ?? null, 'attrs' => ['max' => date('Y-m-d', strtotime('-18 years')), 'autocomplete' => 'bday']]) ?>
                    </div>
                </fieldset>
                <?php $etapa = 2; require __DIR__ . '/_dados.php'; ?>
                <fieldset class="form-group">
                    <legend><span>4</span>Seu acesso</legend>
                    <div class="pc-linha">
                        <?= Campo::texto(['nome' => 'usuario', 'rotulo' => 'Usuário', 'valor' => $v('usuario'), 'icone' => 'at-sign', 'erro' => $erros['usuario'] ?? null, 'attrs' => ['data-mask' => 'username', 'autocomplete' => 'username', 'autocapitalize' => 'none', 'maxlength' => 30]]) ?>
                        <?= Campo::texto(['nome' => 'email', 'rotulo' => 'E-mail', 'tipo' => 'email', 'valor' => $v('email'), 'icone' => 'mail', 'erro' => $erros['email'] ?? null, 'attrs' => ['data-validate' => 'email', 'autocomplete' => 'email', 'maxlength' => 190]]) ?>
                    </div>
                    <div class="pc-linha">
                        <?= Campo::texto(['nome' => 'senha', 'rotulo' => 'Senha', 'tipo' => 'password', 'icone' => 'lock', 'senha' => true, 'erro' => $erros['senha'] ?? null, 'dica' => 'Pelo menos 8 caracteres.', 'attrs' => ['data-validate' => 'password', 'autocomplete' => 'new-password', 'maxlength' => 128]]) ?>
                        <?= Campo::texto(['nome' => 'senha_confirmacao', 'rotulo' => 'Repita a senha', 'tipo' => 'password', 'icone' => 'lock', 'erro' => $erros['senha_confirmacao'] ?? null, 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 128]]) ?>
                    </div>
                </fieldset>
                <label class="check" id="campo-termos"><input type="checkbox" name="termos" value="1"<?= $v('termos') === '1' ? ' checked' : '' ?>><span class="check-box" aria-hidden="true"><?= Icon::svg('check') ?></span>
                    <span>Tenho 18 anos ou mais e aceito os <a href="<?= $e($b) ?>/termos" target="_blank" rel="noopener">termos do programa</a>.</span></label>
                <?php if (isset($erros['termos'])): ?><p class="field-msg cadastro-erro" role="alert"><?= $e($erros['termos']) ?></p><?php endif; ?>
                <button class="btn btn-wine btn-lg btn-block" type="submit" data-submit-label="Enviando..."><?= Icon::svg('user-plus') ?><span>Criar meu cadastro</span></button>
            </form>
            <p class="auth-switch">Já é parceiro? <a href="<?= $e($b) ?>/entrar">Entrar</a></p>
        </div>
    </div>
</section>
