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
        <p>Conexão do próprio restaurante, direto com a Meta. Você escolhe quando ela passa a cuidar dos avisos e do bot.</p>
    </div></header>
    <?php if (!$liberado): ?>
        <section class="bloco"><h2>Integração em homologação</h2><p>A conexão oficial está em fase de testes. A integração atual do restaurante continua disponível.</p></section>
    <?php else: ?>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('link') ?>Conectar sua conta</h2><p><?= $cfg['aplicativo'] ? 'Se o número já está no aplicativo WhatsApp Business, você continua usando no celular normalmente.' : 'Use um número exclusivo para a API oficial. Não migre seu WhatsApp Business em uso.' ?> O faturamento é da sua conta Meta.</p></div>
            <?php if ($conta && !empty($conta['alerta'])): ?><div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p><?= $e((string) $conta['alerta']) ?></p></div></div><?php endif; ?>
            <form method="post" action="<?= $e($url . '/conectar') ?>" data-meta-signup data-aplicativo="<?= $cfg['aplicativo'] ? '1' : '0' ?>" data-app-id="<?= $e($cfg['app_id']) ?>" data-config-id="<?= $e($cfg['config_id']) ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="code">
                <input type="hidden" name="waba_id">
                <input type="hidden" name="phone_id">
                <input type="hidden" name="aplicativo">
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
            <?php if ($conta['registrado'] && $conta['inscrito'] && $podeUsar): ?>
                <section class="bloco" id="uso">
                    <div class="bloco-cabecalho">
                        <h2><?= Icon::svg('bell') ?>Avisos de pedido e bot</h2>
                        <?php if ($emUso): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Em uso</span><?php endif; ?>
                        <p><?= $emUso ? 'Este número está disponível para os avisos, as boas-vindas e o bot.' : 'Use este número para avisar os clientes e atender com o bot. Ele funciona junto com o WhatsApp por QR Code, em outro número.' ?></p>
                    </div>
                    <?php if ($emUso): ?>
                        <p>Se o cliente falou com a loja nas últimas 24 horas, o aviso sai com o seu texto. Depois disso, a Meta só aceita um modelo aprovado e cobra o envio na sua conta.</p>
                        <?php foreach ($avisos as $evento => $situacao):
                            [$classe, $texto] = match ($situacao) {
                                'APPROVED' => ['etiqueta-ok', 'Aprovado'],
                                'PENDING', 'IN_APPEAL' => ['etiqueta-atencao', 'Em análise'],
                                null => ['etiqueta-neutra', 'Não criado'],
                                default => ['etiqueta-alerta', 'Recusado ou pausado'],
                            }; ?>
                            <div class="resumo-linha"><span><?= $e(\Cardapim\Services\Pedidos\AvisosWhatsApp::EVENTOS[$evento][0]) ?></span><span class="etiqueta <?= $classe ?>"><?= $e($texto) ?></span></div>
                        <?php endforeach; ?>
                        <div class="bloco-rodape">
                            <?php if (in_array(null, $avisos, true)): ?>
                                <form method="post" action="<?= $e($url . '/usar') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn btn-primary" type="submit" data-submit-label="Enviando...">Criar os modelos que faltam</button></form>
                            <?php endif; ?>
                            <a class="btn btn-outline" href="<?= $e($base . '/integracoes/whatsapp#avisos') ?>"><?= Icon::svg('settings','icon-sm') ?>Escolher os avisos</a>
                            <a class="btn btn-outline" href="<?= $e($base . '/integracoes/whatsapp/bot') ?>"><?= Icon::svg('sparkles','icon-sm') ?>Configurar o bot</a>
                            <form method="post" action="<?= $e($url . '/parar') ?>" data-confirm="Os avisos e o bot param de sair por este número. O WhatsApp por QR Code, se houver, continua." data-confirm-titulo="Parar de usar o número oficial?" data-confirm-acao="Parar" data-confirm-perigo="1">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <button class="btn btn-outline link-perigo" type="submit">Parar de usar</button>
                            </form>
                        </div>
                    <?php else: ?>
                        <form class="bloco-rodape" method="post" action="<?= $e($url . '/usar') ?>" data-confirm="O bot passa a atender também neste número. Se a loja já usa o QR Code, os avisos continuam por ele até você mudar." data-confirm-titulo="Usar o número oficial?" data-confirm-acao="Usar">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button class="btn btn-primary" type="submit" data-submit-label="Preparando..."><?= Icon::svg('check','icon-sm') ?>Usar nos avisos e no bot</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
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
                            <p>O envio é real e pode gerar cobrança.</p>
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
            <section class="bloco"><h2>Desconectar</h2><p>Remove a credencial local, sem excluir seu número da Meta.<?= $emUso ? ' Os avisos e o bot param de usar este número.' : '' ?></p>
                <form method="post" action="<?= $e($url . '/desconectar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-outline" type="submit">Desconectar do Deliveryzim</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
