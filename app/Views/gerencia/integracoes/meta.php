<?php
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;
$e = static fn (string $v): string => htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url = $base . '/integracoes/meta';
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho"><div>
        <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left','icon-sm') ?>Integrações</a>
        <h1>WhatsApp oficial — Meta</h1>
        <p>Conexão do próprio restaurante. Não altera o WhatsApp já conectado nem os códigos de acesso da plataforma.</p>
    </div></header>
    <?php if (!$liberado): ?>
        <section class="bloco"><h2>Integração em homologação</h2><p>A conexão oficial está em fase de testes. A integração atual do restaurante continua disponível.</p></section>
    <?php else: ?>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('link') ?>Conectar sua conta</h2><p>Use um número exclusivo para a API oficial nesta fase piloto. Não migre seu WhatsApp Business em uso. O faturamento é da sua conta Meta.</p></div>
            <form method="post" action="<?= $e($url . '/conectar') ?>" data-meta-signup data-app-id="<?= $e($cfg['app_id']) ?>" data-config-id="<?= $e($cfg['config_id']) ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="code">
                <input type="hidden" name="waba_id">
                <input type="hidden" name="phone_id">
                <button class="btn btn-primary" type="button" data-meta-connect disabled><?= Icon::svg('link','icon-sm') ?>Conectar com a Meta</button>
                <p data-meta-feedback role="status" class="texto-suave">Carregando conexão oficial…</p>
            </form>
            <?php if ($conta && $conta['conectado']): ?><p>Número autorizado: <strong><?= $e($conta['numero']) ?></strong></p><?php endif; ?>
        </section>
        <?php if ($conta && $conta['conectado']): ?>
            <section class="bloco">
                <div class="bloco-cabecalho"><h2>Preparar o número</h2></div>
                <?php if (!$conta['registrado']): ?>
                    <form method="post" action="<?= $e($url . '/registrar') ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <?= Campo::texto(['nome'=>'pin','rotulo'=>'PIN de verificação em duas etapas','tipo'=>'password','dica'=>'Defina e guarde seis dígitos. Não use o código recebido por SMS.','attrs'=>['inputmode'=>'numeric','pattern'=>'[0-9]{6}','maxlength'=>6,'autocomplete'=>'new-password']]) ?>
                        <button class="btn btn-primary" type="submit">Registrar número</button>
                    </form>
                <?php else: ?><p>Número registrado.</p><?php endif; ?>
                <?php if ($conta['registrado'] && !$conta['inscrito']): ?>
                    <form method="post" action="<?= $e($url . '/inscrever') ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="btn btn-primary" type="submit">Inscrever eventos da Meta</button>
                    </form>
                <?php elseif ($conta['inscrito']): ?><p>Inscrição do webhook confirmada.</p><?php endif; ?>
            </section>
            <?php if ($conta['registrado'] && $conta['inscrito']): ?>
                <section class="bloco">
                    <div class="bloco-cabecalho"><h2>Modelos aprovados e mensagem de teste</h2><p>Cadastre um modelo de utilidade em português do Brasil, sem variáveis, mídia ou botões, no Gerenciador do WhatsApp. Configure também a forma de pagamento da sua conta.</p></div>
                    <a href="https://business.facebook.com/wa/manage/" target="_blank" rel="noopener noreferrer">Abrir Gerenciador do WhatsApp</a>
                    <?php if ($erro !== ''): ?><p class="texto-alerta"><?= $e($erro) ?></p><?php endif; ?>
                    <?php if ($modelos === []): ?><p>Nenhum modelo compatível aprovado disponível.</p><?php else: ?>
                        <?php foreach ($modelos as $nome=>$texto): ?><p><strong><?= $e($nome) ?></strong> — <?= $e($texto) ?></p><?php endforeach; ?>
                        <form method="post" action="<?= $e($url . '/testar') ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <?= Campo::selecao(['nome'=>'modelo','rotulo'=>'Modelo aprovado'],array_combine(array_keys($modelos),array_keys($modelos))) ?>
                            <?= Campo::texto(['nome'=>'telefone','rotulo'=>'Celular de teste com DDD','tipo'=>'tel','attrs'=>['maxlength'=>20]]) ?>
                            <label><input type="checkbox" name="consentimento" value="1" required> O destinatário autorizou este teste.</label>
                            <p>O envio é real e pode gerar cobrança. Os avisos automáticos de pedidos ainda usam a integração anterior.</p>
                            <button class="btn btn-primary" type="submit">Enviar mensagem de teste</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <section class="bloco"><h2>Histórico de testes</h2>
                <?php foreach ($envios as $envio): ?><div class="resumo-linha"><span><?= $e($envio['criado_em']) ?></span><strong><?= $e(\Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository::SITUACOES[(int)$envio['situacao']] ?? 'Desconhecido') ?></strong></div><?php endforeach; ?>
                <?php if ($envios === []): ?><p>Nenhum envio registrado.</p><?php endif; ?>
                <a class="btn btn-outline" href="<?= $e($url) ?>">Atualizar</a>
            </section>
            <section class="bloco"><h2>Desconectar</h2><p>Remove a credencial local, sem excluir seu número da Meta. O número permanece reservado a esta loja.</p>
                <form method="post" action="<?= $e($url . '/desconectar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-outline" type="submit">Desconectar do Deliveryzim</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
