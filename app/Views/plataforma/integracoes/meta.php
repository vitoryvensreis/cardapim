<?php
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = $base . '/integracoes/meta';
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Integrações</a>
            <h1>WhatsApp oficial — Meta</h1>
            <p>Envio de códigos de acesso dos clientes. O WhatsApp de cada restaurante continua independente.</p>
        </div>
        <span class="etiqueta <?= $meta['ativo'] ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $meta['ativo'] ? 'Ativo' : 'Desligado' ?></span>
    </header>
    <section class="bloco">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('key-round') ?>Credenciais</h2><p>Use um modelo de autenticação aprovado em português (Brasil), com botão de copiar código e validade de 10 minutos.</p></div>
        <form method="post" action="<?= $e($url) ?>" autocomplete="off">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?= Campo::texto(['nome' => 'phone_id', 'rotulo' => 'Phone Number ID', 'valor' => $meta['phone_id'], 'attrs' => ['required' => true, 'maxlength' => 32, 'inputmode' => 'numeric']]) ?>
            <?= Campo::texto(['nome' => 'modelo', 'rotulo' => 'Nome do modelo de autenticação', 'valor' => $meta['modelo'], 'attrs' => ['required' => true, 'maxlength' => 512]]) ?>
            <?= Campo::texto(['nome' => 'token', 'rotulo' => 'Token de acesso', 'tipo' => 'password', 'senha' => true, 'opcional' => $meta['configurado'], 'dica' => $meta['configurado'] ? 'Em branco mantém o token protegido.' : 'O token será armazenado criptografado.', 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 4096]]) ?>
            <p class="texto-suave">Salvar desativa a integração até um novo teste. API v25.0; idioma pt_BR.</p>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit"><?= Icon::svg('save', 'icon-sm') ?>Salvar configuração</button></div>
        </form>
    </section>
    <?php if ($meta['configurado']): ?>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('message-circle') ?>Enviar código de teste</h2><p>O teste envia uma mensagem real, que pode gerar cobrança. O código de teste não permite acessar contas.</p></div>
            <form method="post" action="<?= $e($url . '/testar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'telefone', 'rotulo' => 'Celular com DDD', 'tipo' => 'tel', 'attrs' => ['required' => true, 'maxlength' => 20, 'autocomplete' => 'tel-national']]) ?>
                <div class="bloco-rodape"><button class="btn btn-outline" type="submit">Enviar teste</button></div>
            </form>
            <p class="texto-suave">Último envio aceito: <?= $e($meta['testado_em'] ?: 'Ainda não testado') ?>.</p>
        </section>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('shield-check') ?>Canal de autenticação</h2><p>Ativado: Meta primeiro, SMS como reserva em caso de falha no envio. Desligado: WhatsApp da plataforma e SMS como antes.</p></div>
            <form method="post" action="<?= $e($url . ($meta['ativo'] ? '/desativar' : '/ativar')) ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn <?= $meta['ativo'] ? 'btn-outline' : 'btn-primary' ?>" type="submit" <?= !$meta['ativo'] && $meta['testado_em'] === '' ? 'disabled' : '' ?>><?= $meta['ativo'] ? 'Desativar Meta' : 'Ativar Meta' ?></button>
            </form>
            <?php if (!$meta['ativo'] && $meta['testado_em'] !== ''): ?><p class="texto-suave">Confirme que recebeu o código no WhatsApp antes de ativar.</p><?php endif; ?>
        </section>
    <?php endif; ?>
</div>
