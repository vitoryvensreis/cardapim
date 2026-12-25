<?php
/** Bot do WhatsApp da loja. Espera: $bot (config), $whatsappConectado, $whatsapps (conexoes em uso), $resumo (null = nao liberado), $restaurante, $base, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Validation\Documento;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = $base . '/integracoes/whatsapp/bot';
$oculto = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
?>
<div class="painel-page integracao-page">
    <?php $topo = ['bot', 'sparkles', 'Bot do WhatsApp', 'Atende os clientes no WhatsApp da loja e ajuda a vender.']; $topoEtiqueta = '<span class="etiqueta ' . ($bot['ativo'] ? 'etiqueta-ok' : 'etiqueta-neutra') . '">' . Icon::svg($bot['ativo'] ? 'circle-check' : ($bot['liberado'] ? 'power' : 'lock')) . ($bot['ativo'] ? 'Ativo' : ($bot['liberado'] ? 'Desativado' : 'Não contratado')) . '</span>'; require __DIR__ . '/_topo.php'; ?>

    <section class="bloco">
        <div class="bloco-cabecalho"><h2>Atendimento</h2><p>Manda o cardápio, tira dúvidas e fecha o pedido na conversa.</p></div>
        <?php if (!$bot['liberado']): ?>
            <div class="notice notice-info"><?= Icon::svg('lock') ?><div><p>O bot é um serviço adicional e ainda não foi liberado para o seu restaurante. Fale com o suporte para contratar.</p></div></div>
        <?php elseif (!$whatsappConectado && !$bot['ativo']): ?>
            <div class="notice notice-warning"><?= Icon::svg('message-circle') ?><div><p>Conecte o WhatsApp da loja para ativar o bot.</p></div></div>
            <div class="bloco-rodape"><a class="btn btn-primary" href="<?= $e($base . '/integracoes/whatsapp') ?>"><?= Icon::svg('link', 'icon-sm') ?>Conectar WhatsApp</a></div>
        <?php else: ?>
            <div class="integracao-conta-linha">
                <p class="integracao-conta-nome"><strong><?= $bot['ativo'] ? 'Atendendo os clientes' : 'Desligado' ?></strong><small><?= $bot['ativo']
                    ? ($resumo !== null ? (int) $resumo['conversas'] . ' conversas e ' . (int) $resumo['respostas'] . ' respostas nos últimos 7 dias.' : 'Responde pelo WhatsApp da loja.')
                    : 'Ao ativar, o WhatsApp reinicia por alguns segundos e o cumprimento do bot substitui as boas-vindas.' ?></small></p>
                <form method="post" action="<?= $e($url . '/ativo') ?>">
                    <?= $oculto ?>
                    <input type="hidden" name="ativo" value="<?= $bot['ativo'] ? '0' : '1' ?>">
                    <button class="btn <?= $bot['ativo'] ? 'btn-outline' : 'btn-primary' ?>" type="submit" data-submit-label="<?= $bot['ativo'] ? 'Desativando...' : 'Ativando...' ?>"><?= Icon::svg('power', 'icon-sm') ?><?= $bot['ativo'] ? 'Desativar o bot' : 'Ativar o bot' ?></button>
                </form>
            </div>
        <?php endif; ?>
        <details class="integracao-mais"<?= $bot['ativo'] ? '' : ' open' ?>>
            <summary>Como o bot atende<?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
        <ol class="passos-2fa bot-passos">
            <li><strong>Primeiro o cardápio.</strong> O bot cumprimenta e manda o link da loja.</li>
            <li><strong>Se o cliente preferir conversar,</strong> ele tira dúvidas, monta o pedido, pede o endereço e o pagamento e mostra o total com a entrega.</li>
            <li><strong>O cliente confirma o resumo</strong> e o pedido chega no caixa como sempre. Se algo falhar, ele recebe o link com a sacola pronta.</li>
            <li><strong>Pix pelo Asaas ligado?</strong> O bot pede o CPF, manda o QR Code e o código copia e cola na conversa, e avisa quando o pagamento cair.</li>
            <li><strong>Mandaram áudio?</strong> Ele ouve, repete o que entendeu e segue o pedido. Se não entender, pede para escrever.</li>
            <li><strong>Loja fechada?</strong> Ele manda uma única mensagem avisando quando abre e só volta a responder no horário do Perfil.</li>
            <li><strong>Alguém da loja respondeu pelo celular?</strong> O bot sai da conversa por <?= BotWhatsApp::PAUSA_MINUTOS ?> minutos.</li>
        </ol>
        </details>
    </section>

    <?php if ($bot['ativo'] && $bot['canais'] !== 'todos' && !isset($whatsapps[$bot['canais']])): ?>
        <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p>O número escolhido em "Onde o bot atende" não está conectado, então o bot não responde ninguém. Conecte o número ou mude a escolha abaixo.</p></div></div>
    <?php endif; ?>
    <?php if ($resumo !== null): ?>
        <?php if ($resumo['esperando'] !== []): ?>
            <section class="bloco" id="esperando">
                <div class="bloco-cabecalho"><h2>Esperando uma pessoa</h2><p>Responda pelo WhatsApp da loja. Quando terminar, devolva a conversa para o bot.</p></div>
                <ul class="avisos-recentes">
                    <?php foreach ($resumo['esperando'] as $c): ?>
                        <li>
                            <span class="avisos-pedido"><strong><?= $c['telefone'] !== null ? $e(Documento::formatarTelefone((string) $c['telefone'])) : 'Contato sem número visível' ?></strong> · <?= $e((string) $c['motivo_pausa']) ?><?= count($whatsapps) === 2 ? ' · ' . ($c['canal'] === 'whatsapp' ? 'QR Code' : 'Oficial') : '' ?></span>
                            <form method="post" action="<?= $e($url . '/devolver') ?>"><?= $oculto ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('undo-2', 'icon-sm') ?>Devolver ao bot</button></form>
                            <small>Última mensagem às <?= $e(date('H:i', (int) strtotime((string) $c['ultima_em']))) ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <section class="bloco" id="duvidas">
            <div class="bloco-cabecalho"><h2>O que o bot não soube responder</h2><p>Responda uma vez e ele passa a saber.</p></div>
            <?php if ($resumo['duvidas'] === []): ?>
                <p class="texto-suave">Nada por aqui. As perguntas que ele não souber aparecem nesta lista.</p>
            <?php else: foreach ($resumo['duvidas'] as $d): ?>
                <form method="post" action="<?= $e($url . '/duvida') ?>">
                    <?= $oculto ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                    <?= Campo::texto(['nome' => 'resposta', 'id' => 'resposta-' . (int) $d['id'], 'rotulo' => (string) $d['duvida'], 'opcional' => true, 'dica' => 'Em branco, a pergunta só sai da lista.', 'attrs' => ['maxlength' => 400, 'placeholder' => 'Escreva a resposta']]) ?>
                    <div class="bloco-rodape"><button class="btn btn-primary btn-sm" type="submit"><?= Icon::svg('check', 'icon-sm') ?>Salvar resposta</button></div>
                </form>
            <?php endforeach; endif; ?>
        </section>

        <section class="bloco" id="informacoes">
            <div class="bloco-cabecalho"><h2>O que o bot precisa saber</h2><p>Cardápio, preços, horários e taxas ele já consulta sozinho. Escreva aqui o resto.</p></div>
            <form method="post" action="<?= $e($url) ?>">
                <?= $oculto ?>
                <?= Campo::texto(['nome' => 'nome', 'rotulo' => 'Como o bot se apresenta', 'valor' => (string) $bot['nome'], 'opcional' => true, 'attrs' => ['maxlength' => 60, 'placeholder' => 'o Assistente da ' . $restaurante['nome']], 'dica' => 'Em branco: "Sou o Assistente da ' . $restaurante['nome'] . '".']) ?>
                <?php if (count($whatsapps) === 2 || $bot['canais'] !== 'todos'):
                    $numeroDe = static fn (string $canal): string => isset($whatsapps[$canal]) ? ' · ' . Documento::formatarTelefone((string) ($whatsapps[$canal]['dados']['numero'] ?? '')) : ' · não conectado'; ?>
                    <?= Campo::selecao(['nome' => 'canais', 'rotulo' => 'Onde o bot atende', 'valor' => $bot['canais'], 'icone' => 'message-circle',
                        'dica' => 'Ele sempre responde pelo número em que o cliente escreveu.'], ['todos' => BotWhatsApp::CANAIS['todos'],
                        'whatsapp' => BotWhatsApp::CANAIS['whatsapp'] . $numeroDe('whatsapp'), 'whatsapp_oficial' => BotWhatsApp::CANAIS['whatsapp_oficial'] . $numeroDe('whatsapp_oficial')]) ?>
                <?php endif; ?>
                <?= Campo::selecao(['nome' => 'espera_max', 'rotulo' => 'Tempo para ver e responder', 'valor' => (string) $bot['espera_max'], 'icone' => 'clock',
                    'dica' => 'Varia a cada mensagem, até esse máximo. Com a conversa em andamento, responde em até 25 segundos para não perder a venda.'], BotWhatsApp::ESPERAS) ?>
                <?= Campo::alternador('ouvir_audio', 'Ouvir áudios', 'O bot transforma o áudio em texto e responde. O áudio não fica guardado. Se não entender, pede para o cliente escrever.', $bot['ouvir_audio']) ?>
                <?= Campo::areaTexto(['nome' => 'informacoes', 'rotulo' => 'Informações da loja', 'valor' => (string) $bot['informacoes'], 'opcional' => true, 'attrs' => ['maxlength' => 4000, 'rows' => 7], 'dica' => 'Uma por linha. Ex.: Temos estacionamento grátis. Aceitamos reservas para mais de 10 pessoas. Não coloque preços: eles vêm do cardápio.']) ?>
                <?= Campo::areaTexto(['nome' => 'ignorar', 'rotulo' => 'Contatos que o bot não atende', 'valor' => (string) $bot['ignorar'], 'opcional' => true, 'attrs' => ['maxlength' => 4000, 'rows' => 4], 'dica' => 'Um número com DDD por linha: fornecedores, equipe e contatos pessoais.']) ?>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar informações</button></div>
            </form>
        </section>
        <p class="texto-suave">As conversas ficam guardadas por <?= BotWhatsApp::DIAS_GUARDA ?> dias.</p>
    <?php endif; ?>
</div>
