<?php
/**
 * WhatsApp (WAHA). Espera: $integracao, $disponivel, $erros, $valores, $base, $csrf.
 * Opcional: $plataforma (true = WhatsApp da administracao do Cardapim, separado dos restaurantes).
 */
use Cardapim\Core\Icon;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Validation\Documento;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$data = static fn (?string $v): string => $v ? date('d/m/Y H:i', (int) strtotime($v)) : '-';
$statusIntegracao = $integracao['status'];
$numero = (string) ($integracao['dados']['numero'] ?? '');
$plataforma = !empty($plataforma);
$whatsapps ??= []; // conexoes em uso: QR Code e oficial
$oficial = $whatsapps['whatsapp_oficial'] ?? null;
$mostrarQr = $plataforma || !empty($qrPermitido);
$conectado = in_array('conectado', array_column($whatsapps, 'status'), true);
$celular = $plataforma ? 'celular da plataforma' : 'celular do restaurante';
?>
<div class="painel-page integracao-page<?= $plataforma ? ' integracoes-comunicacao' : '' ?>">
    <?php
    $statusQr = $statusIntegracao;
    $statusIntegracao = $mostrarQr ? $statusQr : ($oficial['status'] ?? 'desconectado');
    $topo = ['whatsapp', 'message-circle', $plataforma ? 'WhatsApp auxiliar' : 'WhatsApp', $plataforma
        ? 'Número auxiliar da plataforma, códigos de acesso e filas. As conexões das lojas são independentes.'
        : 'Avisa o cliente sobre o pedido e recebe quem chama a loja.'];
    require __DIR__ . '/_topo.php';
    $statusIntegracao = $statusQr;
    ?>

    <?php if ($plataforma && isset($otpConfig, $otpResumo)): ?>
        <nav class="comunicacao-nav" aria-label="Seções da integração">
            <a href="#otp"><?= Icon::svg('shield-check', 'icon-sm') ?>Autenticação</a>
            <a href="#modelos-otp">Modelos</a>
            <?php if ($disponivel): ?><a href="#conexao"><?= Icon::svg('message-circle', 'icon-sm') ?>Conexão</a><?php endif; ?>
            <a href="#monitoramento-whatsapp"><?= Icon::svg('activity', 'icon-sm') ?>Monitoramento</a>
            <a href="<?= $e($base . '/integracoes/meta') ?>">Meta oficial</a>
            <a href="<?= $e($base . '/integracoes/sms') ?>">SMS</a>
        </nav>
        <section class="bloco" id="otp" aria-labelledby="titulo-otp" data-otp-config data-otp-marca="<?= $e(marca()) ?>">
            <div class="bloco-cabecalho">
                <h2 id="titulo-otp"><?= Icon::svg('shield-check') ?>Autenticação dos clientes</h2>
                <span class="etiqueta <?= !empty($otpConfig['ativo']) ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= !empty($otpConfig['ativo']) ? 'Distribuição ativa' : 'Distribuição desligada' ?></span>
                <p>Defina como os códigos de acesso são enviados. O SMS fica como contingência.</p>
            </div>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/otp') ?>" data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::alternador('ativo', 'Distribuir códigos entre os canais', 'Desligado mantém a ordem anterior dos canais. O sorteio de textos continua.', !empty($otpConfig['ativo'])) ?>
                <?php $pesoOtp = max(0, min(100, (int) $otpConfig['peso_waha'])); ?>
                <div class="comunicacao-subsecao">
                    <h3>Distribuição inicial</h3>
                    <div class="comunicacao-distribuicao">
                        <div class="comunicacao-percentual"><span>WhatsApp auxiliar</span><strong data-otp-waha><?= $pesoOtp ?>%</strong></div>
                        <div class="comunicacao-percentual comunicacao-percentual-meta"><span>Meta oficial</span><strong data-otp-meta><?= 100 - $pesoOtp ?>%</strong></div>
                        <progress class="comunicacao-barra" max="100" value="<?= $pesoOtp ?>" data-otp-barra aria-label="Percentual de códigos pelo WhatsApp auxiliar"></progress>
                    </div>
                    <?= Campo::texto(['nome' => 'peso_waha', 'rotulo' => 'Percentual pelo WhatsApp auxiliar', 'tipo' => 'number', 'valor' => (string) $pesoOtp, 'sufixo' => '%', 'attrs' => ['inputmode' => 'numeric', 'min' => 0, 'max' => 100, 'step' => 1, 'required' => true, 'data-otp-peso' => true], 'dica' => 'Informe um número de 0 a 100. O restante segue pela Meta.']) ?>
                    <div class="comunicacao-nota"><?= Icon::svg('info', 'icon-sm') ?><span>Se o WhatsApp auxiliar estiver offline, o sistema tenta SMS primeiro. Após SMS, o reenvio prioriza a Meta.</span></div>
                </div>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar autenticação</button></div>
            </form>
        </section>
        <section class="bloco" id="modelos-otp" aria-labelledby="titulo-modelos-otp" data-otp-catalogo data-otp-marca="<?= $e(marca()) ?>">
            <div class="bloco-cabecalho"><h2 id="titulo-modelos-otp"><?= Icon::svg('message-circle') ?>Modelos de autenticação</h2><p>A cada pedido de código, um texto elegível é escolhido automaticamente. A Meta mantém seu modelo aprovado.</p></div>
            <div class="comunicacao-editor">
                <form method="post" action="<?= $e($base . '/integracoes/whatsapp/otp/modelos') ?>" data-otp-adicionar>
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="acao" value="adicionar">
                    <?= Campo::areaTexto(['nome' => 'texto_modelo', 'rotulo' => 'Novo modelo', 'valor' => '', 'attrs' => ['maxlength' => 300, 'rows' => 4, 'required' => true, 'data-otp-texto' => true], 'dica' => 'Cole um modelo completo com {{codigo}} e {{marca}} para cadastrar automaticamente. Se digitar, use Adicionar modelo.']) ?>
                    <div class="comunicacao-preview"><span class="comunicacao-kicker">Prévia</span><p data-otp-preview>Digite ou cole um texto.</p><small>Vale por 10 minutos. Não compartilhe este código com ninguém.</small></div>
                    <div class="comunicacao-acoes"><button class="btn btn-primary" type="submit"><?= Icon::svg('plus', 'icon-sm') ?>Adicionar modelo</button></div>
                    <p class="texto-suave" role="status" aria-live="polite" data-otp-feedback></p>
                </form>
                <div data-otp-lista>
                    <div class="comunicacao-lista-titulo"><h3>Modelos cadastrados</h3><span class="etiqueta etiqueta-neutra"><?= count($otpConfig['modelos']) ?> / 100</span></div>
                    <?php if ($otpConfig['modelos'] === []): ?><p class="texto-suave">Nenhum modelo cadastrado. O texto padrão será usado até você adicionar um.</p><?php endif; ?>
                    <div class="comunicacao-modelos" tabindex="0" aria-label="Modelos, do mais recente ao mais antigo">
                        <?php foreach (array_reverse($otpConfig['modelos'], true) as $id => $texto):
                            $smsValido = \Cardapim\Services\Cliente\SmsPlataforma::renderizarModelo($texto, '482915') !== null;
                        ?>
                            <article class="comunicacao-modelo">
                                <div class="comunicacao-lista-titulo"><strong>Modelo disponível</strong><span class="etiqueta etiqueta-ok">WhatsApp</span><?php if ($smsValido): ?><span class="etiqueta etiqueta-ok">SMS</span><?php endif; ?></div>
                                <p><?= $e(strtr($texto, ['{{codigo}}' => '482915', '{{marca}}' => marca()])) ?></p>
                                <small class="texto-suave"><?= $smsValido ? 'Elegível para WhatsApp e SMS' : 'Elegível apenas para WhatsApp (SMS excede o limite)' ?></small>
                                <div class="comunicacao-acoes">
                                    <form method="post" action="<?= $e($base . '/integracoes/whatsapp/otp/modelos') ?>" data-otp-acao><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="<?= $e((string) $id) ?>"><button class="btn btn-outline btn-sm link-perigo" type="submit"><?= Icon::svg('trash', 'icon-sm') ?>Excluir</button></form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="comunicacao-subsecao" data-otp-uso>
                <h3>Uso dos modelos</h3><p class="texto-suave">Solicitações aceitas por canal desde a implantação deste monitoramento, não confirmações de entrega.</p>
                <?php $modelosUso = $otpConfig['modelos'] + ['fallback' => 'Texto padrão do sistema (sem modelo elegível)']; $maxUso = 1; foreach ($modelosUso as $id => $_) { $maxUso = max($maxUso, (int) ($otpUso[$id]['waha']['total'] ?? 0), (int) ($otpUso[$id]['sms']['total'] ?? 0)); } ?>
                <div class="comunicacao-uso">
                    <?php foreach (array_reverse($modelosUso, true) as $id => $texto): ?>
                        <article class="comunicacao-modelo">
                            <h4><?= $e(mb_strimwidth(strtr($texto, ['{{codigo}}' => '482915', '{{marca}}' => marca()]), 0, 95, '…')) ?></h4>
                            <?php foreach (['waha' => 'WhatsApp auxiliar', 'sms' => 'SMS'] as $canal => $rotulo):
                                $total = (int) ($otpUso[$id][$canal]['total'] ?? 0); $ultimo = $otpUso[$id][$canal]['ultimo'] ?? null;
                            ?>
                                <div class="comunicacao-uso-linha"><span><?= $rotulo ?></span><progress class="comunicacao-uso-<?= $canal ?>" max="<?= $maxUso ?>" value="<?= $total ?>" aria-label="<?= $rotulo ?>: <?= $total ?>"></progress><strong><?= $total ?></strong><small><?= $ultimo ? 'Último: ' . $e($data($ultimo)) : 'Ainda não utilizado' ?></small></div>
                            <?php endforeach; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <section class="bloco" aria-labelledby="titulo-otp-resumo">
            <div class="bloco-cabecalho"><h2 id="titulo-otp-resumo"><?= Icon::svg('activity') ?>Solicitações de hoje</h2><p>Acompanhe o retorno de cada provedor, sem expor números ou códigos.</p></div>
            <div class="comunicacao-canais">
                <?php foreach (['waha' => ['WhatsApp auxiliar', 'message-circle'], 'meta' => ['Meta oficial', 'shield-check'], 'sms' => ['SMS', 'smartphone']] as $nome => [$rotulo, $icone]): ?>
                    <article class="comunicacao-canal">
                        <h3><?= Icon::svg($icone, 'icon-sm') ?><?= $e($rotulo) ?></h3>
                        <strong class="comunicacao-numero"><?= (int) $otpResumo[$nome]['aceito'] ?></strong><span class="texto-suave">Solicitações aceitas</span>
                        <div class="comunicacao-canal-rodape"><span>Falhas <strong><?= (int) $otpResumo[$nome]['falha'] ?></strong></span><span>Incertas <strong><?= (int) $otpResumo[$nome]['incerto'] ?></strong></span></div>
                    </article>
                <?php endforeach; ?>
            </div>
            <p class="comunicacao-nota"><?= Icon::svg('info', 'icon-sm') ?> <span>Aceito pelo provedor não significa entregue ao aparelho. O SMS não possui confirmação de entrega nesta integração.</span></p>
        </section>
    <?php endif; ?>

        <?php if ($oficial): ?>
        <section class="bloco" id="oficial" aria-labelledby="titulo-oficial">
            <div class="bloco-cabecalho"><h2 id="titulo-oficial"><?= Icon::svg('shield-check') ?>WhatsApp oficial</h2></div>
            <?php if ($oficial['ultimo_erro']): ?><div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p><?= $e((string) $oficial['ultimo_erro']) ?></p></div></div><?php endif; ?>
            <div class="resumo-linha"><span>Número</span><strong><?= $e(Documento::formatarTelefone((string) ($oficial['dados']['numero'] ?? ''))) ?></strong></div>
            <div class="bloco-rodape"><a class="btn btn-outline" href="<?= $e($base . '/integracoes/meta') ?>"><?= Icon::svg('settings', 'icon-sm') ?>Abrir WhatsApp oficial</a></div>
        </section>
        <?php endif; ?>

    <?php if (!$mostrarQr): ?>
        <?php // a administracao deixou so o oficial nesta loja ?>
    <?php elseif (!$disponivel): ?>
        <section class="bloco">
            <div class="lista-vazia">
                <?= Icon::svg('clock') ?>
                <strong>O WhatsApp ainda não foi liberado neste servidor</strong>
                <p><?= $plataforma ? 'Configure WAHA_URL e WAHA_API_KEY no .env do servidor (docs/deploy/waha.md).' : 'A equipe do ' . marca() . ' está preparando o servidor do WhatsApp. Assim que estiver pronto, o botão de conectar aparece aqui.' ?></p>
            </div>
        </section>
    <?php elseif ($statusIntegracao === 'desconectado'): ?>
        <section class="bloco" id="conexao" aria-labelledby="titulo-como">
            <div class="bloco-cabecalho"><h2 id="titulo-como"><?= Icon::svg('info') ?>Como funciona</h2></div>
            <ol class="passos-2fa">
                <li><strong>Toque em "Conectar WhatsApp".</strong> Vai aparecer um QR Code.</li>
                <li><strong>No <?= $e($celular) ?></strong>, abra o WhatsApp &gt; <strong>Aparelhos conectados</strong> &gt; <strong>Conectar um aparelho</strong>.</li>
                <li><strong>Aponte a câmera para o QR Code.</strong> Pronto: o <?= marca_html() ?> passa a usar esse WhatsApp.</li>
            </ol>
            <p class="texto-suave"><?= $plataforma
                ? 'Use um número exclusivo da plataforma (de preferência WhatsApp Business), diferente dos números dos restaurantes. O celular precisa ficar com internet.'
                : 'Use de preferência um número só do restaurante (WhatsApp ou WhatsApp Business). O celular precisa ficar com internet.' ?></p>
            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/whatsapp/conectar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-primary" type="submit" data-submit-label="Preparando..."><?= Icon::svg('qr-code', 'icon-sm') ?>Conectar WhatsApp</button>
            </form>
        </section>
    <?php else: ?>
        <section class="bloco whatsapp-conexao" id="conexao" aria-labelledby="titulo-conexao" aria-live="polite"
                 data-whatsapp-estado="<?= $e($base . '/integracoes/whatsapp/estado') ?>" data-estado-inicial="<?= $e($statusIntegracao) ?>">
            <div class="bloco-cabecalho"><h2 id="titulo-conexao"><?= $oficial ? 'WhatsApp por QR Code' : 'Conexão' ?></h2><p>O número que fala com os clientes.</p></div>

            <div class="whatsapp-painel" data-painel="carregando"<?= $statusIntegracao === 'conectado' ? ' hidden' : '' ?>>
                <span class="whatsapp-carregando" aria-hidden="true"><?= Icon::svg('loader-circle', 'icon-lg') ?></span>
                <p data-texto-estado>Preparando o WhatsApp...</p>
            </div>

            <div class="whatsapp-painel whatsapp-qr" data-painel="qrcode" hidden>
                <div class="qr-codigo"><img alt="QR Code para conectar o WhatsApp" data-qr-imagem width="220" height="220"></div>
                <ol class="passos-2fa">
                    <li>Abra o <strong>WhatsApp</strong> no <?= $e($celular) ?>.</li>
                    <li>Toque em <strong>Mais opções</strong> ou <strong>Configurações</strong> &gt; <strong>Aparelhos conectados</strong>.</li>
                    <li>Toque em <strong>Conectar um aparelho</strong> e aponte para este código.</li>
                </ol>
                <p class="texto-suave">O código muda sozinho de tempos em tempos. Deixe esta tela aberta.</p>

                <div class="whatsapp-codigo" data-codigo-area hidden>
                    <button class="btn btn-outline btn-sm" type="button" data-codigo-abrir aria-expanded="false" aria-controls="whatsapp-codigo-form">
                        <?= Icon::svg('smartphone', 'icon-sm') ?>Não consegue ler o QR Code? Conectar com código
                    </button>
                    <form class="whatsapp-codigo-form" id="whatsapp-codigo-form" method="post" action="<?= $e($base . '/integracoes/whatsapp/codigo') ?>" data-codigo-form hidden novalidate>
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <?= Campo::texto(['nome' => 'telefone', 'id' => 'whatsapp-codigo-telefone', 'rotulo' => 'Número do WhatsApp que vai conectar', 'icone' => 'phone',
                            'dica' => 'O mesmo número do celular onde você vai digitar o código.',
                            'attrs' => ['inputmode' => 'tel', 'data-mask' => 'phone', 'autocomplete' => 'tel-national', 'maxlength' => 15, 'placeholder' => '(85) 99999-0000']]) ?>
                        <button class="btn btn-primary btn-sm" type="submit" data-codigo-enviar><?= Icon::svg('hash', 'icon-sm') ?>Gerar código</button>
                    </form>
                    <div class="whatsapp-codigo-resultado" data-codigo-resultado hidden>
                        <p class="texto-suave">Digite este código no celular:</p>
                        <strong class="codigo-grande" data-codigo-valor aria-live="assertive"></strong>
                        <ol class="passos-2fa">
                            <li>No WhatsApp do <?= $e($celular) ?>, vá em <strong>Aparelhos conectados</strong> &gt; <strong>Conectar um aparelho</strong>.</li>
                            <li>Toque em <strong>Conectar com número de telefone</strong> (embaixo da câmera).</li>
                            <li>Digite o código acima. Ele vale por poucos minutos.</li>
                        </ol>
                    </div>
                </div>
            </div>

            <div class="whatsapp-painel" data-painel="passkey" hidden>
                <div class="notice notice-info"><?= Icon::svg('shield-check') ?><div><p data-texto-estado>O WhatsApp pediu uma confirmação no celular.</p></div></div>
                <p class="texto-suave">Depois de confirmar no celular, esta tela atualiza sozinha.</p>
            </div>

            <div class="whatsapp-painel" data-painel="expirado" hidden>
                <p data-texto-estado>O QR Code venceu.</p>
                <form method="post" action="<?= $e($base . '/integracoes/whatsapp/conectar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-primary btn-sm" type="submit" data-submit-label="Gerando..."><?= Icon::svg('refresh-cw', 'icon-sm') ?>Gerar novo QR Code</button>
                </form>
            </div>

            <div class="whatsapp-painel" data-painel="conectado"<?= $statusIntegracao === 'conectado' ? '' : ' hidden' ?>>
                <div class="integracao-conta-nome">
                    <strong data-numero><?= $numero !== '' ? $e(Documento::formatarTelefone($numero)) : 'Conectado' ?></strong>
                    <small><?= $integracao['conectado_em'] ? 'Conectado desde ' . $e($data($integracao['conectado_em'])) : 'Conectado' ?></small>
                </div>
            </div>

            <div class="whatsapp-painel" data-painel="erro" hidden>
                <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p data-texto-estado><?= $e((string) ($integracao['ultimo_erro'] ?? 'Não foi possível falar com o WhatsApp.')) ?></p></div></div>
                <form method="post" action="<?= $e($base . '/integracoes/whatsapp/conectar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-primary btn-sm" type="submit" data-submit-label="Preparando..."><?= Icon::svg('qr-code', 'icon-sm') ?>Conectar de novo</button>
                </form>
            </div>

            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/whatsapp/desconectar') ?>"
                  data-confirm="O celular sai do <?= marca_html() ?>. Para voltar, será preciso ler um novo QR Code." data-confirm-titulo="Desconectar o WhatsApp?" data-confirm-acao="Desconectar" data-confirm-perigo="1">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-outline btn-sm link-perigo" type="submit"><?= Icon::svg('unplug', 'icon-sm') ?><?= $statusIntegracao === 'conectado' ? 'Desconectar' : 'Cancelar conexão' ?></button>
            </form>
        </section>
    <?php endif; ?>

        <?php if ($whatsapps !== [] || (!$plataforma && $mostrarQr && $statusIntegracao !== 'desconectado')): ?>
        <section class="bloco" id="avisos" aria-labelledby="titulo-avisos">
            <div class="bloco-cabecalho">
                <h2 id="titulo-avisos">Avisos automáticos para os clientes</h2>
                <p>O cliente recebe uma mensagem quando o pedido online muda de etapa. Escolha quais mandar.</p>
            </div>
            <?php foreach ($whatsapps as $w): if (($ate = \Cardapim\Services\Pedidos\AvisosWhatsApp::freio($w)) !== null): ?>
                <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p>Vários avisos seguidos falharam, então os envios pausaram até <?= $e(date('H:i', (int) strtotime($ate))) ?> para proteger o número. Confira se o WhatsApp funciona no celular da loja.</p></div></div>
            <?php endif; endforeach; ?>
            <?php if (!$conectado): ?>
                <p class="avisos-nota"><?= Icon::svg('info', 'icon-sm') ?>Os avisos só saem com o WhatsApp conectado. Se ele cair, os avisos esperam e são enviados quando voltar (por até 1 hora).</p>
            <?php endif; ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/avisos') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="opcoes-modo avisos-grade is-chaves">
                    <legend class="sr-only">Avisos que o cliente recebe</legend>
                    <?php foreach (\Cardapim\Services\Pedidos\AvisosWhatsApp::EVENTOS as $chave => [$rotulo, $explica]): ?>
                        <label class="opcao-modo">
                            <input type="checkbox" name="avisos[]" value="<?= $e($chave) ?>"<?= in_array($chave, $avisosLigados, true) ? ' checked' : '' ?>>
                            <span><strong><?= $e($rotulo) ?></strong><small><?= $e($explica) ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?= Campo::alternador('pronto_so_retirada', 'Na entrega, não mandar o aviso "Pronto"', 'O cliente já recebe "Saiu para entrega" em seguida. Menos mensagens, menos chance de o número ser bloqueado.', !empty($prontoSoRetirada)) ?>
                <?php if (count($whatsapps) === 2): ?>
                    <?= Campo::selecao(['nome' => 'avisos_canal', 'rotulo' => 'Por qual número avisar', 'valor' => $avisosCanal, 'icone' => 'message-circle',
                        'dica' => 'Pedido fechado com o bot continua na mesma conversa. Pelo oficial, a Meta pode cobrar o aviso.'],
                        array_map(static fn (string $c): string => \Cardapim\Repositories\Gerencia\IntegracaoRepository::WHATSAPPS[$c] . ' · ' . Documento::formatarTelefone((string) ($whatsapps[$c]['dados']['numero'] ?? '')), array_combine(array_keys($whatsapps), array_keys($whatsapps)))) ?>
                <?php endif; ?>
                <div class="bloco-rodape">
                    <button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar avisos</button>
                </div>
            </form>

            <p class="texto-suave">Quem responde PARAR não recebe mais mensagens automáticas até escrever VOLTAR.<?php if ($sairam > 0): ?> Até agora: <?= $sairam === 1 ? '1 cliente' : (int) $sairam . ' clientes' ?>.<?php endif; ?></p>
            <?php $falhasAvisos = count(array_filter($avisosRecentes ?? [], static fn (array $a): bool => !in_array($a['status'], ['enviado', 'pendente', 'ignorado'], true))); ?>
            <details class="integracao-mais"<?= $falhasAvisos > 0 ? ' open' : '' ?>>
                <summary>Últimos avisos<?php if ($falhasAvisos > 0): ?><span class="etiqueta etiqueta-alerta"><?= Icon::svg('circle-x') ?><?= $falhasAvisos === 1 ? '1 não enviado' : $falhasAvisos . ' não enviados' ?></span><?php elseif (($avisosRecentes ?? []) !== []): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Sem falhas</span><?php endif; ?><?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
            <?php if (($avisosRecentes ?? []) === []): ?>
                <p class="texto-suave">Nenhum aviso ainda. Eles aparecem aqui assim que chegar o próximo pedido pelo cardápio online.</p>
            <?php else: ?>
                <ul class="avisos-recentes">
                    <?php foreach ($avisosRecentes as $a):
                        [$classe, $icone, $texto] = match ($a['status']) {
                            'enviado' => ['etiqueta-ok', 'circle-check', 'Enviado'],
                            'pendente' => ['etiqueta-atencao', 'clock', 'Na fila'],
                            'ignorado' => ['etiqueta-neutra', 'minus', 'Não precisou'],
                            default => ['etiqueta-alerta', 'circle-x', 'Não enviado'],
                        }; ?>
                        <li>
                            <span class="avisos-pedido"><strong>Pedido #<?= \Cardapim\Services\Pedidos\NumeroDoDia::de($a) ?></strong> · <?= $e(\Cardapim\Services\Pedidos\AvisosWhatsApp::EVENTOS[$a['evento']][0] ?? $a['evento']) ?></span>
                            <span class="etiqueta <?= $classe ?>"><?= Icon::svg($icone) ?><?= $texto ?></span>
                            <small><?= $e($data($a['enviado_em'] ?? $a['criado_em'])) ?><?= $a['status'] !== 'enviado' && !empty($a['ultimo_erro']) ? ' · ' . $e((string) $a['ultimo_erro']) : '' ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            </details>
        </section>

        <?php if (isset($saudacao)): ?>
        <section class="bloco" id="saudacao" aria-labelledby="titulo-saudacao">
            <div class="bloco-cabecalho">
                <h2 id="titulo-saudacao">Mensagem de boas-vindas</h2>
                <p>Responde sozinho à primeira mensagem do dia de cada cliente, com o link do cardápio.</p>
            </div>
            <?php if (empty($webhookConfigurado)): ?>
                <div class="notice notice-warning"><?= Icon::svg('info') ?><p>O recebimento de mensagens ainda precisa ser habilitado no servidor. O suporte deve configurar o webhook antes de ativar as boas-vindas.</p></div>
            <?php endif; ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/saudacao') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <div class="opcoes-modo is-chaves">
                <label class="opcao-modo">
                    <input type="checkbox" name="saudacao_ativo" value="1"<?= $saudacao['ativo'] ? ' checked' : '' ?>>
                    <span>
                        <strong>Enviar boas-vindas</strong>
                        <small>Uma vez por dia para cada número, só com a loja aberta. Não responde grupos.</small>
                    </span>
                </label>
                </div>
                <div class="saudacao-edicao">
                <?= Campo::areaTexto([
                    'nome' => 'saudacao_mensagem',
                    'rotulo' => 'Mensagem enviada ao cliente',
                    'valor' => (string) $saudacao['mensagem'],
                    'attrs' => ['maxlength' => 1500, 'rows' => 8, 'required' => true, 'data-previa-origem' => true],
                    'dica' => '{{restaurante}} vira o nome da loja e {{cardapio}} vira o link.',
                ]) ?>
                <div class="saudacao-previa">
                    <span class="saudacao-previa-rotulo">Como o cliente vê</span>
                    <p class="saudacao-balao" data-previa-saudacao data-nome="<?= $e((string) ($restaurante['nome'] ?? '')) ?>" data-link="<?= $e((string) ($linkCardapio ?? '')) ?>"><?= $e(str_replace(['*{{restaurante}}*', '{{restaurante}}', '{{cardapio}}'], [(string) ($restaurante['nome'] ?? ''), (string) ($restaurante['nome'] ?? ''), (string) ($linkCardapio ?? '')], (string) $saudacao['mensagem'])) ?></p>
                </div>
                </div>
                <div class="bloco-rodape">
                    <button type="submit" class="btn btn-primary" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar boas-vindas</button>
                </div>
            </form>

            <?php $situacaoWebhook = $saudacaoWebhook ?? null; ?>
            <details class="integracao-mais" id="saudacao-diagnostico"<?= $situacaoWebhook === 'errado' ? ' open' : '' ?>>
                <summary>As boas-vindas estão funcionando?<?php if ($situacaoWebhook === 'errado'): ?><span class="etiqueta etiqueta-alerta"><?= Icon::svg('circle-x') ?>Precisa corrigir</span><?php elseif ($situacaoWebhook === 'ok'): ?><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Recebendo mensagens</span><?php endif; ?><?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
                <?php if ($situacaoWebhook === 'errado'): ?>
                    <div class="notice notice-warning"><?= Icon::svg('info') ?><p>Este WhatsApp não está avisando o sistema quando chega mensagem, por isso as boas-vindas não saem. Toque em <strong>Corrigir recebimento</strong>.</p></div>
                <?php elseif ($situacaoWebhook === 'ok'): ?>
                    <p class="saudacao-situacao"><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Webhook configurado</span> Confira a atividade real abaixo para confirmar o recebimento.</p>
                <?php elseif ($situacaoWebhook === 'desconhecido'): ?>
                    <p class="saudacao-situacao"><span class="etiqueta etiqueta-neutra"><?= Icon::svg('info') ?>Sem resposta do servidor</span> Não deu para conferir agora se o WhatsApp avisa o sistema.</p>
                <?php endif; ?>
                <?php if ($situacaoWebhook !== null): ?>
                    <form method="post" action="<?= $e($base . '/integracoes/whatsapp/saudacao/webhook') ?>" class="saudacao-corrigir">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="btn <?= $situacaoWebhook === 'errado' ? 'btn-primary' : 'btn-outline btn-sm' ?>" data-submit-label="Ajustando..."><?= Icon::svg('refresh-cw', 'icon-sm') ?>Corrigir recebimento</button>
                    </form>
                <?php endif; ?>

                <h4 class="saudacao-subtitulo">Últimas mensagens recebidas</h4>
                <?php if (($saudacaoEventos ?? []) === []): ?>
                    <p class="texto-suave">Nenhuma mensagem chegou ao sistema ainda. Peça para alguém mandar um "oi" para o WhatsApp da loja e atualize a página. Se continuar vazio, toque em Corrigir recebimento.</p>
                <?php else: ?>
                    <ul class="avisos-recentes">
                        <?php foreach ($saudacaoEventos as $ev):
                            $icone = match ($ev['tipo']) { 'ok' => 'circle-check', 'alerta' => 'circle-x', 'atencao' => 'clock', default => 'minus' }; ?>
                            <li>
                                <span class="avisos-pedido"><strong><?= $e($data($ev['em'])) ?></strong><?= $ev['contato'] === 'lid' ? ' · contato sem número visível' : '' ?></span>
                                <span class="etiqueta etiqueta-<?= $e($ev['tipo']) ?>"><?= Icon::svg($icone) ?><?= $e($ev['texto']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if (($saudacaoEnvios ?? []) !== []): ?>
                    <h4 class="saudacao-subtitulo">Últimas boas-vindas</h4>
                    <ul class="avisos-recentes">
                        <?php foreach ($saudacaoEnvios as $en):
                            [$classe, $icone, $texto] = match ($en['status']) {
                                'enviado' => ['etiqueta-ok', 'circle-check', 'Enviada'],
                                'pendente', 'enviando' => ['etiqueta-atencao', 'clock', 'Na fila'],
                                default => ['etiqueta-alerta', 'circle-x', 'Não enviada'],
                            }; ?>
                            <li>
                                <span class="avisos-pedido"><strong><?= $e($en['contato']) ?></strong></span>
                                <span class="etiqueta <?= $classe ?>"><?= Icon::svg($icone) ?><?= $texto ?></span>
                                <small><?= $e($data($en['em'])) ?><?= $en['status'] !== 'enviado' && $en['erro'] !== null ? ' · ' . $e($en['erro']) : '' ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </details>
        </section>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($mostrarQr && $disponivel && $statusIntegracao !== 'desconectado'): ?>
        <section class="bloco" id="teste" aria-labelledby="titulo-teste" data-so-conectado<?= $statusIntegracao === 'conectado' ? '' : ' hidden' ?>>
            <div class="bloco-cabecalho">
                <h2 id="titulo-teste">Enviar mensagem de teste</h2>
                <p>Confira se está chegando. Use um número seu, até 10 por hora.</p>
            </div>
            <?= Campo::resumoErros($erros) ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/teste') ?>" novalidate data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'telefone', 'rotulo' => 'Número que vai receber', 'valor' => $valores['telefone'] ?? '', 'icone' => 'phone', 'erro' => $erros['telefone'] ?? null,
                    'dica' => 'Com DDD. Exemplo: (85) 99999-0000', 'attrs' => ['inputmode' => 'tel', 'data-mask' => 'phone', 'data-validate' => 'phone', 'autocomplete' => 'tel-national', 'maxlength' => 15, 'placeholder' => '(85) 99999-0000']]) ?>
                <?= Campo::areaTexto(['nome' => 'mensagem', 'rotulo' => 'Mensagem', 'valor' => $valores['mensagem'] ?? '', 'erro' => $erros['mensagem'] ?? null,
                    'attrs' => ['maxlength' => 1000, 'rows' => 2, 'required' => true]]) ?>
                <div class="bloco-rodape">
                    <button class="btn btn-primary" type="submit" data-submit-label="Enviando..."><?= Icon::svg('send', 'icon-sm') ?>Enviar teste</button>
                </div>
            </form>
        </section>
        <?php endif; ?>
    <?php if ($plataforma && isset($filaWhatsApp)): ?>
        <section class="bloco" id="monitoramento-whatsapp" aria-labelledby="titulo-monitoramento-whatsapp">
            <div class="bloco-cabecalho"><h2 id="titulo-monitoramento-whatsapp"><?= Icon::svg('shield-check') ?>Monitoramento de conexão</h2><p>O sistema acompanha as sessões sem enviar mensagens de teste automáticas.</p></div>
            <?php if (!empty($filaWhatsApp['indisponivel'])): ?>
                <div class="notice notice-warning"><?= Icon::svg('info') ?><p>Não foi possível consultar as filas agora.</p></div>
            <?php else: ?>
                <div class="comunicacao-worker">
                    <div><span class="comunicacao-kicker">Processamento das mensagens</span><strong><?= (int) $filaWhatsApp['workers'] ?> de 4 workers ativos</strong><span class="texto-suave"><?= $filaWhatsApp['workers'] === 4 ? 'Processamento dedicado' : 'Contingência disponível' ?></span></div>
                    <span class="etiqueta <?= $filaWhatsApp['workers'] === 4 ? 'etiqueta-ok' : 'etiqueta-atencao' ?>"><?= $filaWhatsApp['workers'] === 4 ? 'Operacional' : 'Atenção' ?></span>
                    <progress max="4" value="<?= (int) $filaWhatsApp['workers'] ?>" aria-label="Workers ativos"></progress>
                </div>
                <div class="comunicacao-canais">
                    <?php foreach (['pedidos' => ['Avisos de pedidos pendentes', 'bell'], 'saudacoes' => ['Saudações pendentes', 'message-circle'], 'falhas' => ['Falhas nas últimas 24 horas', 'circle-x']] as $chave => [$rotulo, $icone]): ?>
                        <article class="comunicacao-canal"><h3><?= Icon::svg($icone, 'icon-sm') ?><?= $rotulo ?></h3><strong class="comunicacao-numero"><?= (int) $filaWhatsApp[$chave] ?></strong></article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="comunicacao-acoes"><a class="btn btn-outline btn-sm" href="<?= $e($base . '/integracoes/whatsapp#monitoramento-whatsapp') ?>"><?= Icon::svg('refresh-cw', 'icon-sm') ?>Atualizar indicadores</a></div>
        </section>
    <?php endif; ?>
</div>
