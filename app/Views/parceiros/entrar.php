<?php
/** Entrar no site dos parceiros. Espera: $b, $csrf, $erroGeral, $enviado. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$asideTitle = 'Seu cupom vendendo';
$asideTitleEm = 'enquanto você posta.';
$asideItems = [['ticket-percent', 'Código, link e QR Code', 'Prontos para divulgar.'], ['chart-line', 'Vendas na hora', 'Cada pedido aparece no seu extrato.'], ['banknote', 'Saque no Pix', 'Uma vez por mês, direto na sua chave.']];
?>
<section class="auth" aria-labelledby="pc-entrar">
    <div class="shell auth-layout">
        <?php require __DIR__ . '/../partials/auth-aside.php'; ?>
        <div class="auth-card">
            <h1 id="pc-entrar">Entre no seu<br> <em>painel de parceiro.</em></h1>
            <p class="auth-lead">Use seu usuário ou e-mail.</p>
            <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
            <form class="auth-form" method="post" action="<?= $e($b) ?>/entrar" novalidate data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'identificacao', 'rotulo' => 'Usuário ou e-mail', 'valor' => (string) ($enviado['identificacao'] ?? ''), 'icone' => 'user', 'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'maxlength' => 190]]) ?>
                <?= str_replace('<div class="strength" data-strength aria-hidden="true"><span></span><span></span><span></span><span></span></div>', '', Campo::texto(['nome' => 'senha', 'rotulo' => 'Senha', 'tipo' => 'password', 'icone' => 'lock', 'senha' => true, 'attrs' => ['autocomplete' => 'current-password', 'maxlength' => 1024]])) ?>
                <p class="auth-esqueci"><a href="<?= $e($b) ?>/recuperar-senha">Esqueci minha senha</a></p>
                <label class="check check-remember">
                    <input type="checkbox" name="lembrar" value="1"<?= ($enviado['lembrar'] ?? '') === '1' ? ' checked' : '' ?> aria-describedby="lembrar-ajuda">
                    <span class="check-box" aria-hidden="true"><?= Icon::svg('check') ?></span>
                    <span><strong>Manter conectado neste aparelho</strong><small id="lembrar-ajuda">Por 30 dias. Não marque em aparelho compartilhado.</small></span>
                </label>
                <button class="btn btn-wine btn-lg btn-block" type="submit" data-submit-label="Entrando..."><?= Icon::svg('log-in') ?><span>Entrar</span></button>
            </form>
            <p class="auth-switch">Ainda não é parceiro? <a href="<?= $e($b) ?>/cadastro">Faça seu cadastro</a></p>
        </div>
    </div>
</section>
