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
$celular = $plataforma ? 'celular da plataforma' : 'celular do restaurante';
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Integrações</a>
            <h1>WhatsApp</h1>
            <p><?= $plataforma
                ? 'Número da plataforma ' . marca() . ': envia os códigos de verificação para os clientes entrarem só com o telefone. É separado do WhatsApp de cada restaurante.'
                : 'Conecte o WhatsApp do restaurante para enviar avisos aos clientes e, depois, atender por ele.' ?></p>
        </div>
        <?php require __DIR__ . '/_status.php'; ?>
    </header>

    <?php if ($plataforma && isset($otpConfig, $otpResumo)): ?>
        <section class="bloco" id="otp" aria-labelledby="titulo-otp">
            <div class="bloco-cabecalho">
                <h2 id="titulo-otp"><?= Icon::svg('shield-check') ?>Autenticação dos clientes</h2>
                <p>Escolha a distribuição dos códigos solicitados pelos clientes. SMS é contingência. A Meta continua com seu modelo aprovado.</p>
            </div>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/otp') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <label><input type="checkbox" name="ativo" value="1"<?= !empty($otpConfig['ativo']) ? ' checked' : '' ?>> Ativar distribuição de canais</label>
                <?= Campo::texto(['nome' => 'peso_waha', 'rotulo' => 'Percentual inicial pelo WhatsApp auxiliar (0 a 100)', 'valor' => (string) $otpConfig['peso_waha'], 'attrs' => ['inputmode' => 'numeric', 'required' => true], 'dica' => 'O restante segue pela Meta. Se o WhatsApp auxiliar estiver offline, SMS primeiro.']) ?>
                <label for="otp-modelo">Modelo utilizado no WhatsApp auxiliar</label>
                <select id="otp-modelo" name="modelo">
                    <?php foreach ($otpConfig['modelos'] as $id => $texto): ?>
                        <option value="<?= $e((string) $id) ?>"<?= $id === $otpConfig['modelo'] ? ' selected' : '' ?>><?= $e(mb_substr($texto, 0, 90)) ?></option>
                    <?php endforeach; ?>
                    <option value="novo">Cadastrar novo modelo</option>
                </select>
                <?= Campo::areaTexto(['nome' => 'texto_modelo', 'rotulo' => 'Novo texto ou edição do modelo escolhido', 'valor' => '', 'attrs' => ['maxlength' => 300, 'rows' => 3], 'dica' => 'Use {{codigo}} e {{marca}}. Deixe vazio para manter o texto. A validade e o aviso de segurança são acrescentados automaticamente.']) ?>
                <p class="texto-suave">Um modelo ativo por vez. Não use a integração auxiliar para contornar restrições da conta.</p>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit">Salvar autenticação</button></div>
            </form>
            <h3 class="avisos-titulo">Solicitações de hoje</h3>
            <dl>
                <?php foreach (['waha' => 'WhatsApp auxiliar', 'meta' => 'Meta oficial', 'sms' => 'SMS'] as $nome => $rotulo): ?>
                    <dt><?= $e($rotulo) ?></dt>
                    <dd><?= (int) $otpResumo[$nome]['aceito'] ?> aceitas · <?= (int) $otpResumo[$nome]['falha'] ?> falhas · <?= (int) $otpResumo[$nome]['incerto'] ?> incertas</dd>
                <?php endforeach; ?>
            </dl>
            <p class="texto-suave">Aceitação pelo provedor não confirma entrega ao aparelho. O SMS não possui confirmação de entrega nesta integração.</p>
        </section>
    <?php endif; ?>

    <?php if (!$disponivel): ?>
        <section class="bloco">
            <div class="lista-vazia">
                <?= Icon::svg('clock') ?>
                <strong>O WhatsApp ainda não foi liberado neste servidor</strong>
                <p><?= $plataforma ? 'Configure WAHA_URL e WAHA_API_KEY no .env do servidor (docs/deploy/waha.md).' : 'A equipe do ' . marca() . ' está preparando o servidor do WhatsApp. Assim que estiver pronto, o botão de conectar aparece aqui.' ?></p>
            </div>
        </section>
    <?php elseif ($statusIntegracao === 'desconectado'): ?>
        <section class="bloco" aria-labelledby="titulo-como">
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
        <section class="bloco whatsapp-conexao" aria-labelledby="titulo-conexao" aria-live="polite"
                 data-whatsapp-estado="<?= $e($base . '/integracoes/whatsapp/estado') ?>" data-estado-inicial="<?= $e($statusIntegracao) ?>">
            <div class="bloco-cabecalho"><h2 id="titulo-conexao"><?= Icon::svg('message-circle') ?>Conexão</h2></div>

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
                            'attrs' => ['inputmode' => 'tel', 'data-mask' => 'phone', 'autocomplete' => 'off', 'placeholder' => '(00) 00000-0000']]) ?>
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
                <div class="resumo-assinatura">
                    <div class="resumo-linha"><span>Situação</span><strong><span class="etiqueta etiqueta-ok"><?= Icon::svg('circle-check') ?>Conectado</span></strong></div>
                    <div class="resumo-linha"><span>Número</span><strong data-numero><?= $numero !== '' ? $e(Documento::formatarTelefone($numero)) : 'Conectado' ?></strong></div>
                    <div class="resumo-linha"><span>Conectado em</span><strong><?= $e($data($integracao['conectado_em'])) ?></strong></div>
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

        <?php if (!$plataforma && isset($avisosLigados)): ?>
        <section class="bloco" id="avisos" aria-labelledby="titulo-avisos">
            <div class="bloco-cabecalho">
                <h2 id="titulo-avisos"><?= Icon::svg('bell') ?>Avisos automáticos para os clientes</h2>
                <p>Quando o pedido do cardápio online muda de etapa, o cliente recebe uma mensagem deste WhatsApp, com o link para acompanhar. Escolha quais avisos mandar.</p>
            </div>
            <?php if ($statusIntegracao !== 'conectado'): ?>
                <p class="avisos-nota"><?= Icon::svg('info', 'icon-sm') ?>Os avisos só saem com o WhatsApp conectado. Se ele cair, os avisos esperam e são enviados quando voltar (por até 1 hora).</p>
            <?php endif; ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/avisos') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="opcoes-modo avisos-grade">
                    <legend class="sr-only">Avisos que o cliente recebe</legend>
                    <?php foreach (\Cardapim\Services\Pedidos\AvisosWhatsApp::EVENTOS as $chave => [$rotulo, $explica]): ?>
                        <label class="opcao-modo">
                            <input type="checkbox" name="avisos[]" value="<?= $e($chave) ?>"<?= in_array($chave, $avisosLigados, true) ? ' checked' : '' ?>>
                            <span><strong><?= $e($rotulo) ?></strong><small><?= $e($explica) ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="bloco-rodape">
                    <button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar avisos</button>
                </div>
            </form>

            <h3 class="avisos-titulo">Últimos avisos</h3>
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
        </section>

        <?php if (isset($saudacao)): ?>
        <section class="bloco" id="saudacao" aria-labelledby="titulo-saudacao">
            <div class="bloco-cabecalho">
                <h2 id="titulo-saudacao"><?= Icon::svg('message-circle') ?>Mensagem de boas-vindas</h2>
                <p>Quando alguém conversar com o WhatsApp da loja durante o horário de funcionamento, responda automaticamente apenas à primeira mensagem do dia desse número.</p>
            </div>
            <?php if (empty($webhookConfigurado)): ?>
                <div class="notice notice-warning"><?= Icon::svg('info') ?><p>O recebimento de mensagens ainda precisa ser habilitado no servidor. O suporte deve configurar o webhook antes de ativar as boas-vindas.</p></div>
            <?php endif; ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/saudacao') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <label class="opcao-modo">
                    <input type="checkbox" name="saudacao_ativo" value="1"<?= $saudacao['ativo'] ? ' checked' : '' ?>>
                    <span>
                        <strong>Ativar mensagem automática de boas-vindas</strong>
                        <small>Uma resposta por dia, por número e por restaurante. Fora do expediente não envia.</small>
                    </span>
                </label>
                <?= Campo::areaTexto([
                    'nome' => 'saudacao_mensagem',
                    'rotulo' => 'Mensagem enviada ao cliente',
                    'valor' => (string) $saudacao['mensagem'],
                    'attrs' => ['maxlength' => 1500, 'rows' => 5, 'required' => true],
                    'dica' => 'Use {{restaurante}} para o nome e {{cardapio}} para o link. O link é incluído mesmo se você apagar a variável.',
                ]) ?>
                <p class="texto-suave">O horário é o cadastrado em <strong>Restaurante &gt; Perfil</strong>, inclusive turnos que passam da meia-noite. Não responde grupos nem mensagens enviadas pela própria loja.</p>
                <div class="bloco-rodape">
                    <button type="submit" class="btn btn-primary" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar boas-vindas</button>
                </div>
            </form>

            <div class="saudacao-diagnostico" id="saudacao-diagnostico">
                <h3 class="avisos-titulo">As boas-vindas estão funcionando?</h3>
                <?php $situacaoWebhook = $saudacaoWebhook ?? null; ?>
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
            </div>
        </section>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($plataforma): ?>
            <section class="bloco" aria-labelledby="titulo-monitoramento-whatsapp">
                <div class="bloco-cabecalho">
                    <h2 id="titulo-monitoramento-whatsapp"><?= Icon::svg('shield-check') ?>Monitoramento de conexão</h2>
                    <p>O vigia confere as sessões sem enviar mensagens de teste automáticas. Cada loja pode consultar a configuração do webhook e a atividade real na tela de boas-vindas.</p>
                    <?php if (isset($filaWhatsApp)): ?>
                        <?php if (!empty($filaWhatsApp['indisponivel'])): ?>
                            <p>Não foi possível consultar as filas agora.</p>
                        <?php else: ?>
                            <p><strong><?= (int) $filaWhatsApp['workers'] ?> de 4 workers ativos</strong> — <?= $filaWhatsApp['workers'] === 4 ? 'Processamento dedicado' : 'Contingência disponível' ?></p>
                            <dl>
                                <dt>Avisos de pedidos pendentes</dt><dd><?= (int) $filaWhatsApp['pedidos'] ?></dd>
                                <dt>Saudações pendentes</dt><dd><?= (int) $filaWhatsApp['saudacoes'] ?></dd>
                                <dt>Falhas em mensagens criadas nas últimas 24 horas</dt><dd><?= (int) $filaWhatsApp['falhas'] ?></dd>
                            </dl>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="bloco" id="teste" aria-labelledby="titulo-teste" data-so-conectado<?= $statusIntegracao === 'conectado' ? '' : ' hidden' ?>>
            <div class="bloco-cabecalho">
                <h2 id="titulo-teste"><?= Icon::svg('send') ?>Enviar mensagem de teste</h2>
                <p>Envie somente para um número próprio ou autorizado e confira se chegou. Até 10 testes por hora.</p>
            </div>
            <?= Campo::resumoErros($erros) ?>
            <form method="post" action="<?= $e($base . '/integracoes/whatsapp/teste') ?>" novalidate data-validate-form>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <?= Campo::texto(['nome' => 'telefone', 'rotulo' => 'Número que vai receber', 'valor' => $valores['telefone'] ?? '', 'icone' => 'phone', 'erro' => $erros['telefone'] ?? null,
                    'dica' => 'Com DDD. Exemplo: (85) 99999-0000', 'attrs' => ['inputmode' => 'tel', 'data-mask' => 'phone', 'data-validate' => 'phone', 'autocomplete' => 'off', 'placeholder' => '(00) 00000-0000']]) ?>
                <?= Campo::areaTexto(['nome' => 'mensagem', 'rotulo' => 'Mensagem', 'valor' => $valores['mensagem'] ?? '', 'erro' => $erros['mensagem'] ?? null,
                    'attrs' => ['maxlength' => 1000, 'rows' => 3, 'required' => true]]) ?>
                <div class="bloco-rodape">
                    <button class="btn btn-primary" type="submit" data-submit-label="Enviando..."><?= Icon::svg('send', 'icon-sm') ?>Enviar teste</button>
                </div>
            </form>
        </section>
    <?php endif; ?>
</div>
