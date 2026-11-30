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

    <section class="bloco" id="webhook">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('shield-check') ?>Webhook da Meta</h2><p>Receba os status de entrega dos códigos de acesso. Não altera o envio nem o WhatsApp das lojas.</p></div>
        <?php if (!$webhook['pronto']): ?>
            <p class="texto-suave">Monitoramento aguardando atualização do banco de dados.</p>
        <?php else: ?>
            <form method="post" action="<?= $e($url . '/webhook') ?>" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'waba_id', 'rotulo' => 'WhatsApp Business Account ID (WABA)', 'valor' => $webhook['waba_id'], 'attrs' => ['required' => true, 'maxlength' => 32, 'inputmode' => 'numeric']]) ?>
                <?= Campo::texto(['nome' => 'app_secret', 'rotulo' => 'Chave secreta do aplicativo Meta (App Secret)', 'tipo' => 'password', 'opcional' => $webhook['configurado'], 'dica' => $webhook['configurado'] ? 'Em branco mantém a chave atual.' : 'Meta for Developers > Configurações do app > Básico.', 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 32]]) ?>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit">Salvar webhook</button></div>
            </form>
            <?php if ($webhook['configurado']): ?>
                <div class="resumo-assinatura">
                    <?= Campo::texto(['nome' => 'callback_url', 'rotulo' => 'URL de callback', 'valor' => $webhook['url'], 'attrs' => ['readonly' => true]]) ?>
                    <?= Campo::texto(['nome' => 'verify_token', 'rotulo' => 'Token de verificação', 'valor' => $webhook['verify_token'], 'tipo' => 'password', 'senha' => true, 'attrs' => ['readonly' => true]]) ?>
                </div>
                <p>Copie os dois valores acima para a configuração de Webhooks no aplicativo Meta. Clique em Verificar e salvar e assine o campo <strong>messages</strong>. Confirme também a inscrição do aplicativo na conta WABA. Para eventos reais, publique o aplicativo conforme os requisitos da Meta.</p>
                <p class="texto-suave">O token de verificação não é o token de acesso. Não compartilhe nenhum dos segredos.</p>
                <form method="post" action="<?= $e($url . '/webhook/renovar') ?>" data-confirm="Renovar o token exige verificar novamente o callback na Meta. Continuar?" data-confirm-titulo="Renovar token?">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="waba_id" value="<?= $e($webhook['waba_id']) ?>">
                    <button class="btn btn-outline" type="submit">Renovar token de verificação</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php if ($webhook['historico'] !== null): ?>
        <section class="bloco" id="monitoramento">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('message-circle') ?>Monitoramento de códigos</h2><p>Últimos sete dias, por status mais recente. Inclui testes. Envio aceito não garante entrega.</p></div>
            <div class="resumo-assinatura">
                <?php foreach (\Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository::SITUACOES as $estado => $rotulo): ?>
                    <div class="resumo-linha"><span><?= $e($rotulo) ?></span><strong><?= (int) ($webhook['historico']['contagens'][$estado] ?? 0) ?></strong></div>
                <?php endforeach; ?>
            </div>
            <h3>Últimos envios</h3>
            <?php if ($webhook['historico']['recentes'] === []): ?>
                <p class="texto-suave">Nenhum envio registrado. Envie um código de teste após configurar o webhook.</p>
            <?php else: ?>
                <div class="resumo-assinatura">
                    <?php foreach ($webhook['historico']['recentes'] as $envio): ?>
                        <div class="resumo-linha"><span><?= $e($envio['tipo'] === 'teste' ? 'Teste' : 'Login') ?> · <?= $e((string) $envio['criado_em']) ?></span><strong><?= $e(\Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository::SITUACOES[(int) $envio['situacao']] ?? 'Desconhecido') ?></strong></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <p class="texto-suave">Não guardamos o código de acesso ou o telefone neste histórico. Se a Meta confirmar uma falha de entrega, o próximo pedido de código na mesma sessão prioriza SMS, quando disponível.</p>
            <a class="btn btn-outline" href="<?= $e($url . '#monitoramento') ?>">Atualizar histórico</a>
        </section>
    <?php endif; ?>
    <section class="bloco" id="restaurantes">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>WhatsApp oficial dos restaurantes</h2><p>Embedded Signup v5. Piloto restrito a uma loja para homologação. O canal de códigos de acesso não é alterado.</p></div>
        <form method="post" action="<?= $e($url . '/piloto') ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?= Campo::texto(['nome'=>'app_id','rotulo'=>'App ID do aplicativo Meta','valor'=>$piloto['app_id'],'attrs'=>['inputmode'=>'numeric','maxlength'=>32]]) ?>
            <?= Campo::texto(['nome'=>'config_id','rotulo'=>'Configuration ID — Facebook Login for Business','valor'=>$piloto['config_id'],'dica'=>'Selecione a variação WhatsApp Embedded Signup e o produto Cloud API. Use o mesmo app do webhook acima.','attrs'=>['inputmode'=>'numeric','maxlength'=>32]]) ?>
            <?= Campo::texto(['nome'=>'slug','rotulo'=>'Endereço do restaurante piloto (slug)','valor'=>$piloto['slug'],'dica'=>'Exemplo: pizzaria-teste, sem domínio ou barras.','attrs'=>['maxlength'=>100]]) ?>
            <?= Campo::alternador('piloto_ativo','Liberar piloto','Somente para testes autorizados da loja acima. Use um número exclusivo da API; não migre o número em uso.',$piloto['ativo']) ?>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit">Salvar piloto</button></div>
        </form>
        <p class="texto-suave">A liberação para outras empresas depende da análise de permissões pela Meta. Esta etapa permite conectar, registrar, consultar modelos e enviar testes; não troca o provedor dos avisos automáticos.</p>
    </section>
</div>
