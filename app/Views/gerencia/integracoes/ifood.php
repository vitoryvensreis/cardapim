<?php
/** Integracao iFood com navegacao por rotas independentes (abaIfood). */
use Cardapim\Core\Icon;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$data = static fn (?string $v): string => $v ? date('d/m/Y H:i', (int) strtotime($v)) : '-';
$statusIntegracao = $integracao['status'];
$d = $integracao['dados'];
$lojas = is_array($d['lojas'] ?? null) ? $d['lojas'] : [];
$expira = (int) ($d['expira'] ?? 0);
$codigoValido = $expira > time();
$opcoes ??= ['aceitar_automatico' => false, 'sincronizar_estoque' => true, 'chat_widget' => true];
$chatWidgetPlataforma ??= false;
$resumoCardapio ??= ['locais' => 0, 'total' => 0, 'ligados' => 0, 'arquivados' => 0, 'erros' => 0, 'confirmado' => false];
$ultimaConsulta = $integracao['verificado_em'] ? time() - (int) strtotime((string) $integracao['verificado_em']) : null;
$rotinaParada = $statusIntegracao !== 'desconectado' && $statusIntegracao !== 'pendente' && ($ultimaConsulta === null || $ultimaConsulta > 180);
?>
<div class="painel-page painel-page-form ifood-dashboard-page">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Integrações</a>
            <h1>iFood</h1>
            <p><?= $statusIntegracao === 'conectado' ? 'Loja, cardápio e configurações do iFood num lugar só.' : 'Conecte sua loja para gerenciar tudo por aqui.' ?></p>
        </div>
        <?php require __DIR__ . '/_status.php'; ?>
    </header>
    <nav class="ifood-abas" aria-label="Seções da integração iFood">
        <?php foreach (['status' => ['activity', 'Hoje'], 'cardapio' => ['utensils', 'Cardápio'], 'configuracoes' => ['settings', 'Configurações']] as $chave => [$icone, $rotulo]): ?>
            <a class="ifood-aba<?= $abaIfood === $chave ? ' is-active' : '' ?>" href="<?= $e($base . '/integracoes/ifood/' . $chave) ?>"<?= $abaIfood === $chave ? ' aria-current="page"' : '' ?>>
                <?= Icon::svg($icone, 'icon-sm') ?><?= $e($rotulo) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$disponivel): ?>
        <section class="bloco">
            <div class="lista-vazia">
                <?= Icon::svg('clock') ?>
                <strong>A integração com o iFood ainda não foi liberada</strong>
                <p>O <?= marca_html() ?> está concluindo o cadastro como parceiro do iFood. Quando estiver liberado, você conecta a sua loja por aqui em poucos passos.</p>
            </div>
        </section>
    <?php elseif ($statusIntegracao === 'desconectado'): ?>
        <section class="bloco" aria-labelledby="titulo-como">
            <div class="bloco-cabecalho"><h2 id="titulo-como"><?= Icon::svg('info') ?>Como funciona</h2></div>
            <ol class="passos-2fa">
                <li><strong>Gere um código de vínculo</strong> aqui no <?= marca_html() ?>.</li>
                <li><strong>Entre no Portal do Parceiro iFood</strong> com a conta da loja e digite o código para autorizar o <?= marca_html() ?>.</li>
                <li><strong>Copie o código de autorização</strong> que o iFood mostrar e cole aqui.</li>
            </ol>
            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/ifood/iniciar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-primary" type="submit" data-submit-label="Gerando..."><?= Icon::svg('link', 'icon-sm') ?>Gerar código de vínculo</button>
            </form>
        </section>
    <?php elseif ($statusIntegracao === 'pendente' && $lojas !== []): ?>
        <section class="bloco" aria-labelledby="titulo-loja">
            <div class="bloco-cabecalho">
                <h2 id="titulo-loja"><?= Icon::svg('store') ?>Qual loja é deste restaurante?</h2>
                <p>A sua conta do iFood tem mais de uma loja. Escolha a que corresponde a este restaurante.</p>
            </div>
            <form method="post" action="<?= $e($base . '/integracoes/ifood/loja') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="opcoes-modo">
                    <legend class="sr-only">Lojas do iFood</legend>
                    <?php foreach ($lojas as $i => $loja): ?>
                        <label class="opcao-modo">
                            <input type="radio" name="loja" value="<?= $e((string) $loja['id']) ?>"<?= $i === 0 ? ' checked' : '' ?>>
                            <span><strong><?= $e((string) $loja['nome']) ?></strong><small>Código no iFood: <?= $e((string) $loja['id']) ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit"><?= Icon::svg('check', 'icon-sm') ?>Usar esta loja</button></div>
            </form>
        </section>
    <?php elseif ($statusIntegracao === 'pendente'): ?>
        <section class="bloco" aria-labelledby="titulo-vinculo">
            <div class="bloco-cabecalho"><h2 id="titulo-vinculo"><?= Icon::svg('link') ?>Autorize o <?= marca_html() ?> no iFood</h2></div>
            <?php if (!$codigoValido): ?>
                <div class="notice notice-warning"><?= Icon::svg('clock') ?><div><strong>O código de vínculo venceu.</strong><p>Ele vale 10 minutos. Gere um novo para continuar.</p></div></div>
                <form method="post" action="<?= $e($base . '/integracoes/ifood/iniciar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-primary btn-sm" type="submit"><?= Icon::svg('refresh-cw', 'icon-sm') ?>Gerar novo código</button>
                </form>
            <?php else: ?>
                <ol class="passos-2fa">
                    <li>
                        <strong>Seu código de vínculo:</strong>
                        <p><span class="codigo-grande" data-codigo-vinculo><?= $e((string) ($d['codigo'] ?? '')) ?></span>
                            <button class="link-acao" type="button" data-copiar="<?= $e((string) ($d['codigo'] ?? '')) ?>"><?= Icon::svg('copy', 'icon-sm') ?>Copiar</button>
                            <span class="texto-suave" data-copiado role="status"></span></p>
                        <p class="texto-suave" data-expira="<?= $expira ?>">Vale até <?= $e(date('H:i', $expira)) ?>.</p>
                    </li>
                    <li>
                        <strong>Abra o Portal do Parceiro iFood</strong>, entre com a conta da loja e autorize o <?= marca_html() ?> com esse código.
                        <p><a class="btn btn-wine btn-sm" href="<?= $e((string) ($d['url'] ?? 'https://portal.ifood.com.br/apps/code')) ?>" target="_blank" rel="noopener noreferrer"><?= Icon::svg('arrow-up-right', 'icon-sm') ?>Abrir Portal do Parceiro</a></p>
                    </li>
                    <li>
                        <strong>Cole aqui o código de autorização</strong> que o iFood mostrar no final (vale 5 minutos).
                        <form class="form-codigo" method="post" action="<?= $e($base . '/integracoes/ifood/concluir') ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <label class="sr-only" for="codigo-autorizacao">Código de autorização do iFood</label>
                            <input class="campo-simples campo-codigo" id="codigo-autorizacao" name="codigo" maxlength="40" required autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="ABCD-EFGH">
                            <button class="btn btn-primary" type="submit" data-submit-label="Conectando..."><?= Icon::svg('check', 'icon-sm') ?>Concluir conexão</button>
                        </form>
                    </li>
                </ol>
            <?php endif; ?>
            <?php if ($integracao['ultimo_erro']): ?><p class="texto-alerta"><?= $e((string) $integracao['ultimo_erro']) ?></p><?php endif; ?>
            <form class="bloco-rodape" method="post" action="<?= $e($base . '/integracoes/ifood/cancelar') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button class="btn btn-outline btn-sm" type="submit">Cancelar</button>
            </form>
        </section>
    <?php else: ?>
        <?php if (is_array($painel ?? null)): ?>
            <?php require __DIR__ . '/_ifood-variaveis.php'; ?>
        <?php endif; ?>
        <?php if ($rotinaParada): ?>
            <div class="notice notice-warning"><?= Icon::svg('triangle-exclamation-point') ?><div><strong>Os pedidos do iFood não estão chegando agora.</strong>
                <p>A consulta automática ao iFood não rodou nos últimos minutos<?= $ultimaConsulta !== null ? ' (última às ' . $e(date('H:i', (int) strtotime((string) $integracao['verificado_em']))) . ')' : '' ?>. Use o Gestor de Pedidos do iFood enquanto isso e avise o suporte do <?= marca_html() ?>.</p></div></div>
        <?php endif; ?>

        <?php if ($abaIfood === 'status'): ?>
        <section class="ifood-dashboard-section" id="secao-status" aria-labelledby="ifood-grupo-status">
            <header class="ifood-dashboard-heading">
                <div><h2 id="ifood-grupo-status"><?= Icon::svg('activity', 'icon-sm') ?> Hoje</h2><p>Veja se a loja está recebendo pedidos e pause quando precisar.</p></div>
                <div class="ifood-dashboard-metricas">
                    <div><small>Pedidos do iFood hoje</small><strong><?= (int) $pedidosHoje ?></strong></div>
                    <div><small>Última consulta</small><strong><?= $ultimaConsulta === null ? '-' : ($ultimaConsulta < 60 ? 'Agora há pouco' : $e($data($integracao['verificado_em']))) ?></strong></div>
                </div>
            </header>
            <?php if (($naoImportados ?? 0) > 0): ?>
                <div class="notice notice-warning" role="alert"><?= Icon::svg('triangle-exclamation-point') ?><div>
                    <strong><?= (int) $naoImportados === 1 ? '1 pedido do iFood não entrou aqui' : (int) $naoImportados . ' pedidos do iFood não entraram aqui' ?> nas últimas 24 horas.</strong>
                    <p>Confira no Gestor de Pedidos do iFood para não deixar o cliente esperando.</p>
                </div></div>
            <?php endif; ?>
            <?php if (is_array($painel ?? null)): ?>
                <?php require __DIR__ . '/ifood-loja.php'; ?>
            <?php else: ?>
                <div class="bloco" role="status">
                    <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div>
                        <strong>Não foi possível consultar a disponibilidade do iFood agora.</strong>
                        <p>O histórico de pedidos continua disponível. Teste a conexão na seção Loja ou use o Portal do Parceiro para acompanhar o atendimento.</p>
                    </div></div>
                </div>
            <?php endif; ?>
        </section>

        <?php endif; ?>
        <?php if ($abaIfood === 'configuracoes'): ?>
        <section class="ifood-dashboard-section" id="secao-configuracoes" aria-labelledby="ifood-grupo-configuracoes">
            <header class="ifood-dashboard-heading">
                <div><h2 id="ifood-grupo-configuracoes"><?= Icon::svg('settings', 'icon-sm') ?> Configurações</h2><p>Conta, horários e como os pedidos do iFood funcionam aqui.</p></div>
            </header>
            <div class="ifood-dashboard-grid ifood-dashboard-grid-loja">
        <section class="bloco" aria-labelledby="titulo-conectado">
            <div class="bloco-cabecalho"><h2 id="titulo-conectado"><?= Icon::svg('shopping-bag') ?>Conta vinculada</h2></div>
            <?php if ($integracao['ultimo_erro']): ?>
                <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p><?= $e((string) $integracao['ultimo_erro']) ?></p></div></div>
            <?php endif; ?>
            <div class="resumo-assinatura">
                <div class="resumo-linha"><span>Loja no iFood</span><strong><?= $e((string) ($d['loja_nome'] ?? '-')) ?></strong></div>
            </div>
            <p class="texto-suave">Os pedidos chegam automaticamente no Delivery do caixa, onde você também pode aceitar e acompanhar o preparo.</p>
            <div class="acoes-2fa">
                <form method="post" action="<?= $e($base . '/integracoes/ifood/testar') ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('refresh-cw', 'icon-sm') ?>Testar conexão</button>
                </form>
                <form method="post" action="<?= $e($base . '/integracoes/ifood/desconectar') ?>"
                      data-confirm="Os pedidos do iFood param de chegar aqui. Para remover de vez, tire a autorização também no Portal do Parceiro." data-confirm-titulo="Desconectar o iFood?" data-confirm-acao="Desconectar" data-confirm-perigo="1">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-outline btn-sm link-perigo" type="submit"><?= Icon::svg('unplug', 'icon-sm') ?>Desconectar</button>
                </form>
            </div>
        </section>


                <?php if (is_array($painel ?? null)): ?>
                    <?php require __DIR__ . '/_ifood-horarios.php'; ?>
                <?php endif; ?>

        <section class="bloco" id="opcoes" aria-labelledby="titulo-opcoes-ifood">
            <div class="bloco-cabecalho"><h2 id="titulo-opcoes-ifood"><?= Icon::svg('circle-check') ?>Pedidos e estoque</h2></div>
            <form method="post" action="<?= $e($base . '/integracoes/ifood/opcoes') ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="opcoes-modo">
                    <legend class="sr-only">Opções do iFood</legend>
                    <label class="opcao-modo">
                        <input type="checkbox" name="aceitar_automatico" value="1"<?= $opcoes['aceitar_automatico'] ? ' checked' : '' ?>>
                        <span><strong>Aceitar pedidos do iFood sozinho</strong><small>O pedido já entra em preparo e o iFood é avisado na hora. Desligado, alguém aceita no caixa (o iFood cancela pedidos não aceitos em poucos minutos).</small></span>
                    </label>
                    <label class="opcao-modo">
                        <input type="checkbox" name="sincronizar_estoque" value="1"<?= $opcoes['sincronizar_estoque'] ? ' checked' : '' ?>>
                        <span><strong>Atualizar a disponibilidade no iFood pelo estoque</strong><small>Produto sem estoque, pausado ou arquivado aqui fica indisponível no iFood; quando voltar, volta a vender.</small></span>
                    </label>
                    <?php if ($chatWidgetPlataforma): ?>
                        <label class="opcao-modo">
                            <input type="checkbox" name="chat_widget" value="1"<?= ($opcoes['chat_widget'] ?? true) ? ' checked' : '' ?>>
                            <span><strong>Mostrar o chat do iFood no caixa e na gerência</strong><small>Botão do iFood no canto da tela para conversar com o cliente do pedido, ver avisos e acompanhar a entrega, sem abrir o Gestor de Pedidos.</small></span>
                        </label>
                    <?php else: ?>
                        <input type="hidden" name="chat_widget" value="1"<?= ($opcoes['chat_widget'] ?? true) ? '' : ' disabled' ?>>
                    <?php endif; ?>
                </fieldset>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit"><?= Icon::svg('check', 'icon-sm') ?>Salvar opções</button></div>
            </form>
        </section>
            </div>
            <details class="bloco ifood-detalhes-tecnicos" id="detalhes">
                <summary><?= Icon::svg('info', 'icon-sm') ?>Detalhes técnicos <small>dados da loja no iFood e diagnóstico da comunicação</small></summary>
                <?php if (is_array($painel ?? null)): ?>
                    <div class="ifood-dados-cards">
                        <?php require __DIR__ . '/_ifood-diagnosticos.php'; ?>
                    </div>
                <?php else: ?>
                    <p>Não foi possível consultar os dados do iFood agora. Tente novamente em instantes.</p>
                <?php endif; ?>
            </details>
        </section>

        <?php endif; ?>
        <?php if ($abaIfood === 'cardapio'): ?>
        <section class="ifood-dashboard-section" id="secao-cardapio" aria-labelledby="ifood-grupo-cardapio">
            <header class="ifood-dashboard-heading">
                <div><h2 id="ifood-grupo-cardapio"><?= Icon::svg('utensils', 'icon-sm') ?> Cardápio</h2><p>Produtos, estoque e recebimento de pedidos.</p></div>
            </header>
            <div class="ifood-dashboard-grid ifood-dashboard-grid-cardapio">
        <section class="bloco" aria-labelledby="titulo-cardapio-ifood">
            <div class="bloco-cabecalho">
                <h2 id="titulo-cardapio-ifood"><?= Icon::svg('list-checks') ?>Cardápio e estoque</h2>
                <p>Publique o cardápio daqui no iFood (com fotos e complementos) e ligue os itens montados no Portal do iFood, tudo na mesma tela. A venda no iFood baixa o estoque, e o produto que acabar ou for pausado aqui fica indisponível no iFood sozinho.</p>
            </div>
            <?php if ($erroCatalogo !== null): ?>
                <div class="notice notice-warning" role="status"><?= Icon::svg('circle-exclamation-point') ?><div>
                    <strong>Não foi possível conferir o cardápio do iFood agora.</strong>
                    <p>Os números do iFood não serão mostrados como atuais. Os produtos daqui continuam atualizados. <?= $e((string) $erroCatalogo) ?></p>
                    <p><a href="<?= $e($base . '/integracoes/ifood/cardapio') ?>">Tentar consultar novamente</a></p>
                </div></div>
            <?php endif; ?>
            <div class="resumo-assinatura">
                <div class="resumo-linha"><span>Produtos ativos no Deliveryzim</span><strong><?= (int) $resumoCardapio['locais'] ?></strong></div>
                <div class="resumo-linha"><span>Itens no cardápio do iFood</span><strong><?= $resumoCardapio['confirmado'] ? (int) $resumoCardapio['total'] : 'Não confirmado' ?></strong></div>
                <div class="resumo-linha"><span>Itens do iFood ligados a produtos ativos</span><strong><?= $resumoCardapio['confirmado'] ? (int) $resumoCardapio['ligados'] . ' de ' . (int) $resumoCardapio['total'] : 'Não confirmado' ?></strong></div>
                <?php if ($resumoCardapio['confirmado'] && $resumoCardapio['arquivados'] > 0): ?>
                    <div class="resumo-linha"><span>Itens ligados a produtos excluídos aqui</span><strong class="texto-alerta"><?= (int) $resumoCardapio['arquivados'] ?></strong></div>
                <?php endif; ?>
                <?php if ($resumoCardapio['confirmado'] && $resumoCardapio['erros'] > 0): ?><div class="resumo-linha"><span>Itens com erro ao enviar</span><strong class="texto-alerta"><?= (int) $resumoCardapio['erros'] ?></strong></div><?php endif; ?>
            </div>
            <?php if ($resumoCardapio['confirmado']): ?>
                <p class="texto-suave"><?= $resumoCardapio['total'] === 0 ? 'Nenhum item encontrado no iFood. Você pode publicar os produtos daqui.' : 'Contagens conferidas ao abrir esta aba. Itens sem produto ativo ligado não baixam estoque do Deliveryzim.' ?></p>
            <?php endif; ?>
            <div class="bloco-rodape">
                <a class="btn btn-primary" href="<?= $e($base . '/integracoes/ifood/publicar') ?>"><?= Icon::svg('list-checks', 'icon-sm') ?>Abrir cardápio no iFood</a>
                <a class="btn btn-outline" href="<?= $e($base . '/integracoes/ifood/cardapio/vinculos') ?>"><?= Icon::svg('link', 'icon-sm') ?>Ver todas as ligações</a>
            </div>
        </section>

        <?php $rp = $regraPreco ?? ['tipo' => 'igual', 'valor' => 0.0, 'arredondar' => 'nao']; ?>
        <section class="bloco" id="preco-ifood" aria-labelledby="titulo-preco-ifood">
            <div class="bloco-cabecalho">
                <h2 id="titulo-preco-ifood"><?= Icon::svg('tag') ?>Preço no iFood</h2>
                <p>Muitas lojas cobram um pouco mais no iFood para cobrir a comissão. Vale para os produtos publicados por aqui. O preço no caixa, no balcão e no seu cardápio não muda.</p>
            </div>
            <form method="post" action="<?= $e($base . '/integracoes/ifood/cardapio/precos') ?>" data-preco-ifood>
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <fieldset class="opcoes-modo">
                    <legend class="sr-only">Como fica o preço no iFood</legend>
                    <?php foreach (['igual' => ['Igual ao daqui', 'O iFood mostra o mesmo preço do cadastro.'], 'percentual' => ['Mais uma porcentagem', 'Produtos, complementos, sabores e bordas.'], 'valor' => ['Mais um valor em reais', 'Só no produto. Complementos ficam com o preço daqui.']] as $tipo => [$titulo, $ajuda]): ?>
                        <label class="opcao-modo">
                            <input type="radio" name="preco_tipo" value="<?= $e($tipo) ?>"<?= $rp['tipo'] === $tipo ? ' checked' : '' ?>>
                            <span><strong><?= $e($titulo) ?></strong><small><?= $e($ajuda) ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="ifood-preco-campos" data-preco-campos<?= $rp['tipo'] === 'igual' ? ' hidden' : '' ?>>
                    <div class="campo">
                        <label for="preco-valor" data-preco-rotulo><?= $rp['tipo'] === 'valor' ? 'Quanto a mais (R$)' : 'Quanto a mais (%)' ?></label>
                        <input class="campo-simples" id="preco-valor" name="preco_valor" inputmode="decimal" maxlength="8" autocomplete="off"
                               value="<?= $rp['tipo'] === 'igual' ? '' : $e(number_format($rp['valor'], 2, ',', '')) ?>" placeholder="Ex.: 15">
                        <?php if (isset($erros['preco_valor'])): ?><p class="texto-alerta"><?= $e((string) $erros['preco_valor']) ?></p><?php endif; ?>
                    </div>
                    <div class="campo">
                        <label for="preco-arredondar">Arredondar</label>
                        <select class="campo-simples" id="preco-arredondar" name="preco_arredondar">
                            <?php foreach (['nao' => 'Não arredondar', '90' => 'Final ,90 (ex.: R$ 45,90)', '99' => 'Final ,99 (ex.: R$ 45,99)'] as $v => $r): ?>
                                <option value="<?= $e((string) $v) ?>"<?= $rp['arredondar'] === (string) $v ? ' selected' : '' ?>><?= $e($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="texto-suave" data-preco-exemplo aria-live="polite"></p>
                </div>
                <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('check', 'icon-sm') ?>Salvar preço no iFood</button></div>
            </form>
        </section>




            </div>
        </section>

        <?php endif; ?>
        <?php if ($abaIfood === 'status' && is_array($painel ?? null)): ?>
            <div class="ifood-aguardando" data-ifood-overlay hidden role="status" aria-live="polite" aria-busy="true">
                <div class="ifood-aguardando-conteudo">
                    <?= Icon::svg('loader-circle', 'icon-lg') ?>
                    <strong>Aguardando iFood</strong>
                    <p>Enviando a solicitação. Não feche esta página.</p>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>