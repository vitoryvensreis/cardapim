<?php
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = $base . '/integracoes/meta';
?>
<div class="painel-page painel-page-form integracoes-comunicacao">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Integrações</a>
            <h1>WhatsApp oficial — Meta</h1>
            <p>Envio de códigos de acesso dos clientes. O WhatsApp de cada restaurante continua independente.</p>
        </div>
        <span class="etiqueta <?= $meta['ativo'] ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $meta['ativo'] ? 'Ativo' : 'Desligado' ?></span>
    </header>
    <nav class="comunicacao-nav" aria-label="Seções da integração">
        <a href="#credenciais">Credenciais</a>
        <?php if ($meta['configurado']): ?><a href="#teste">Teste e ativação</a><?php endif; ?>
        <?php if ($webhook['historico'] !== null): ?><a href="#monitoramento">Monitoramento</a><?php endif; ?>
        <a href="#webhook">Webhook</a><a href="#restaurantes">Piloto</a>
        <a href="<?= $e($base . '/integracoes/whatsapp') ?>">WhatsApp auxiliar</a>
    </nav>
    <?php if ($webhook['historico'] !== null): ?>
        <section class="bloco" id="monitoramento">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('message-circle') ?>Monitoramento de códigos</h2><p>Últimos sete dias, por status mais recente. Inclui testes. Envio aceito não garante entrega.</p></div>
            <div class="comunicacao-metricas">
                <?php foreach ([4, 5, 3, 0, 1, 2] as $estado):
                    $rotulo = \Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository::SITUACOES[$estado];
                    [$icone, $classe] = match ($estado) {4 => ['circle-check', 'ok'], 5 => ['eye', 'ok'], 3 => ['circle-x', 'erro'], 0 => ['clock', 'atencao'], default => ['send', 'neutro']};
                    ?>
                    <article class="comunicacao-canal comunicacao-metrica-<?= $classe ?>"><h3><?= Icon::svg($icone, 'icon-sm') ?><?= $e($rotulo) ?></h3><strong class="comunicacao-numero"><?= (int) ($webhook['historico']['contagens'][$estado] ?? 0) ?></strong></article>
                <?php endforeach; ?>
            </div>
            <div class="comunicacao-subsecao">
                <h3>Últimos envios</h3>
                <?php if ($webhook['historico']['recentes'] === []): ?>
                    <p class="texto-suave">Nenhum envio registrado. Envie um código de teste após configurar o webhook.</p>
                <?php else: ?>
                    <ul class="comunicacao-historico">
                        <?php foreach ($webhook['historico']['recentes'] as $envio):
                            $estado = (int) $envio['situacao'];
                            $classe = match ($estado) {4, 5 => 'etiqueta-ok', 3 => 'etiqueta-alerta', 0 => 'etiqueta-atencao', default => 'etiqueta-neutra'};
                            ?>
                            <li><div><strong><?= $e($envio['tipo'] === 'teste' ? 'Teste' : 'Login') ?></strong><time datetime="<?= $e(str_replace(' ', 'T', (string) $envio['criado_em'])) ?>"><?= $e(date('d/m/Y H:i:s', strtotime((string) $envio['criado_em']))) ?></time></div><span class="etiqueta <?= $classe ?>"><?= $e(\Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository::SITUACOES[$estado] ?? 'Desconhecido') ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <p class="comunicacao-nota"><?= Icon::svg('shield-check', 'icon-sm') ?><span>O histórico não guarda telefones nem códigos. O próximo pedido segue as regras de contingência configuradas na central de autenticação.</span></p>
            <div class="comunicacao-acoes"><a class="btn btn-outline" href="<?= $e($url . '#monitoramento') ?>"><?= Icon::svg('refresh-cw', 'icon-sm') ?>Atualizar histórico</a></div>
        </section>
    <?php endif; ?>
    <section class="bloco" id="credenciais">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('key-round') ?>Credenciais</h2><p>Use um modelo de autenticação aprovado em português (Brasil), com botão de copiar código e validade de 10 minutos.</p></div>
        <form method="post" action="<?= $e($url) ?>" autocomplete="off" data-validate-form novalidate>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?= Campo::texto(['nome' => 'phone_id', 'rotulo' => 'Phone Number ID', 'valor' => $meta['phone_id'], 'attrs' => ['required' => true, 'maxlength' => 32, 'inputmode' => 'numeric']]) ?>
            <?= Campo::texto(['nome' => 'modelo', 'rotulo' => 'Nome do modelo de autenticação', 'valor' => $meta['modelo'], 'attrs' => ['required' => true, 'maxlength' => 512]]) ?>
            <?= Campo::texto(['nome' => 'token', 'rotulo' => 'Token de acesso', 'tipo' => 'password', 'senha' => true, 'opcional' => $meta['configurado'], 'dica' => $meta['configurado'] ? 'Em branco mantém o token protegido.' : 'O token será armazenado criptografado.', 'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 4096]]) ?>
            <div class="notice notice-warning"><?= Icon::svg('info') ?><p>Salvar as credenciais desativa a integração até um novo teste. API v25.0; idioma pt_BR.</p></div>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit"><?= Icon::svg('save', 'icon-sm') ?>Salvar configuração</button></div>
        </form>
    </section>
    <?php if ($meta['configurado']): ?>
        <section class="bloco" id="teste">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('message-circle') ?>Enviar código de teste</h2><p>O teste envia uma mensagem real, que pode gerar cobrança. O código de teste não permite acessar contas.</p></div>
            <form method="post" action="<?= $e($url . '/testar') ?>" data-validate-form novalidate>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'telefone', 'rotulo' => 'Celular com DDD', 'icone' => 'phone', 'dica' => 'Digite o DDD e o número. Exemplo: (85) 99999-0000.', 'attrs' => ['required' => true, 'maxlength' => 15, 'inputmode' => 'tel', 'data-mask' => 'phone', 'data-validate' => 'phone', 'autocomplete' => 'tel-national', 'placeholder' => '(85) 99999-0000']]) ?>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Enviando..."><?= Icon::svg('send', 'icon-sm') ?>Enviar teste</button></div>
            </form>
            <div class="comunicacao-nota"><?= Icon::svg('clock', 'icon-sm') ?><span>Último envio aceito: <strong><?= $meta['testado_em'] ? $e(date('d/m/Y H:i', strtotime($meta['testado_em']))) : 'Ainda não testado' ?></strong></span></div>
        </section>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('shield-check') ?>Canal de autenticação</h2><p>Ative a Meta para disponibilizar o canal oficial de autenticação. A distribuição entre canais é configurada no WhatsApp auxiliar.</p></div>
            <div class="comunicacao-acoes"><a class="btn btn-outline btn-sm" href="<?= $e($base . '/integracoes/whatsapp#otp') ?>">Configurar distribuição</a></div>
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
    <section class="bloco" id="restaurantes">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>WhatsApp oficial dos restaurantes</h2><p>Cada loja conecta o próprio número. O canal de códigos de acesso não é alterado.</p></div>
        <form method="post" action="<?= $e($url . '/piloto') ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <?= Campo::texto(['nome'=>'app_id','rotulo'=>'App ID do aplicativo Meta','valor'=>$piloto['app_id'],'attrs'=>['inputmode'=>'numeric','maxlength'=>32]]) ?>
            <?= Campo::texto(['nome'=>'config_id','rotulo'=>'Configuration ID — Facebook Login for Business','valor'=>$piloto['config_id'],'dica'=>'Selecione a variação WhatsApp Embedded Signup e o produto Cloud API. Use o mesmo app do webhook acima.','attrs'=>['inputmode'=>'numeric','maxlength'=>32]]) ?>
            <?= Campo::texto(['nome'=>'slug','rotulo'=>'Endereço da loja de testes','valor'=>$piloto['slug'],'dica'=>'Exemplo: pizzaria-teste, sem domínio ou barras.','attrs'=>['maxlength'=>100]]) ?>
            <?= Campo::alternador('piloto_ativo','Ligar a conexão oficial','Ligada, a loja de testes acima já pode conectar.',$piloto['ativo']) ?>
            <?= Campo::alternador('todas','Liberar para todas as lojas','Ligue só depois que a Meta aprovar as permissões do aplicativo. Antes disso, a conexão das lojas é recusada por ela.',$piloto['todas']) ?>
            <?= Campo::alternador('aplicativo','Aceitar número em uso no WhatsApp Business','A loja conecta sem sair do aplicativo do celular. Antes, assine o campo smb_message_echoes no webhook da Meta: é por ele que o bot para quando alguém da loja responde.',$piloto['aplicativo']) ?>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit">Salvar</button></div>
        </form>
        <p class="texto-suave">Depois de conectar, a loja escolhe se o número oficial cuida dos avisos de pedido e do bot. A autorização é conferida todo dia e renovada antes de vencer.</p>
    </section>
</div>
