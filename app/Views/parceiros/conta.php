<?php
/** Dados, chave Pix e senha do influenciador. Espera: $conta, $erros, $erroGeral, $parte, $enviado, $codigoEnviado, $b, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $k): string => $parte === 'dados' && is_string($enviado[$k] ?? null) ? mb_substr($enviado[$k], 0, 200) : (string) ($conta[$k] ?? '');
$todos = $erros;
$aviso = static fn (string $p): string => $parte === $p && $erroGeral !== null ? '<div class="notice notice-warning" role="alert">' . Icon::svg('circle-x') . '<div><strong>' . $e($erroGeral) . '</strong></div></div>' : '';
$senha = static fn (string $nome, string $rotulo, ?string $erro, string $auto, string $id): string => Campo::texto(['nome' => $nome, 'rotulo' => $rotulo, 'tipo' => 'password', 'icone' => 'lock', 'erro' => $erro, 'id' => $id, 'attrs' => ['autocomplete' => $auto, 'maxlength' => 128]]);
?>
<div class="shell pc-pagina pc-conta auth-form">
    <header class="pc-topo"><h1>Minha conta</h1><p>Usuário <strong><?= $e((string) $conta['usuario']) ?></strong> · <?= $e((string) $conta['email']) ?> · CPF final <?= $e((string) $conta['cpf_final']) ?></p></header>

    <section class="pc-cartao" id="pix" aria-labelledby="pc-pix">
        <h2 id="pc-pix"><?= Icon::svg('qr-code') ?>Chave Pix</h2>
        <?= $aviso('pix') ?>
        <p><?= $conta['pix_cifrada'] !== null ? 'Chave atual: <strong>' . $e(Conta::PIX[$conta['pix_tipo']]) . ' ' . $e(Conta::pixMascarada((string) $conta['pix_cifrada'])) . '</strong>. ' : '' ?>A conta precisa estar no seu nome.<?= $conta['pix_cifrada'] !== null ? ' Trocar a chave segura os saques por ' . Conta::ESPERA_PIX . ' horas.' : '' ?></p>
        <?php if (!$codigoEnviado): ?>
            <form method="post" action="<?= $e($b) ?>/codigo"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="para" value="pix"><button class="btn pc-btn-escuro btn-sm" type="submit"><?= $conta['pix_cifrada'] !== null ? 'Trocar chave' : 'Cadastrar chave' ?></button></form>
        <?php else: $erros = $parte === 'pix' ? $todos : []; ?>
            <p>Enviamos um código para o seu e-mail.</p>
            <form method="post" action="<?= $e($b) ?>/conta/pix" novalidate>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <div class="pc-linha">
                    <?= Campo::selecao(['nome' => 'pix_tipo', 'rotulo' => 'Tipo da chave', 'valor' => (string) ($parte === 'pix' ? ($enviado['pix_tipo'] ?? 'cpf') : 'cpf')], array_diff_key(Conta::PIX, $conta['cnpj'] === null ? ['cnpj' => 1] : [])) ?>
                    <?= Campo::texto(['nome' => 'pix_chave', 'rotulo' => 'Chave', 'valor' => (string) ($parte === 'pix' && is_string($enviado['pix_chave'] ?? null) ? $enviado['pix_chave'] : ''), 'erro' => $erros['pix_chave'] ?? null, 'attrs' => ['autocomplete' => 'off', 'maxlength' => 80]]) ?>
                </div>
                <div class="pc-linha">
                    <?= $senha('senha_atual', 'Sua senha', $erros['pix_senha'] ?? null, 'current-password', 'campo-pix_senha') ?>
                    <?= Campo::texto(['nome' => 'codigo', 'rotulo' => 'Código do e-mail', 'erro' => $erros['codigo'] ?? null, 'attrs' => ['inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => 6]]) ?>
                </div>
                <button class="btn pc-btn-escuro" type="submit">Salvar chave</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="pc-cartao" aria-labelledby="pc-dados">
        <h2 id="pc-dados"><?= Icon::svg('id-card') ?>Meus dados</h2>
        <?= $aviso('dados') ?>
        <p>Nome, CPF, usuário e e-mail só mudam pelo suporte.</p>
        <form method="post" action="<?= $e($b) ?>/conta/dados" novalidate data-validate-form>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?php $erros = $parte === 'dados' ? $todos : []; $etapa = 1; require __DIR__ . '/_dados.php'; ?>
            <button class="btn pc-btn-escuro" type="submit">Salvar dados</button>
        </form>
    </section>

    <section class="pc-cartao" aria-labelledby="pc-trocar">
        <h2 id="pc-trocar"><?= Icon::svg('key-round') ?>Trocar senha</h2>
        <?php $erros = $parte === 'senha' ? $todos : []; ?><?= $aviso('senha') ?>
        <form method="post" action="<?= $e($b) ?>/conta/senha" novalidate>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?= $senha('senha_atual', 'Senha atual', $erros['senha_atual'] ?? null, 'current-password', 'campo-senha_atual') ?>
            <div class="pc-linha"><?= $senha('senha', 'Senha nova', $erros['senha'] ?? null, 'new-password', 'campo-senha') ?><?= $senha('senha_confirmacao', 'Repita a senha nova', $erros['senha_confirmacao'] ?? null, 'new-password', 'campo-senha_confirmacao') ?></div>
            <button class="btn pc-btn-escuro" type="submit">Trocar senha</button>
        </form>
    </section>
</div>
