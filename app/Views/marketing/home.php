<?php
/**
 * Pagina inicial (landing). Layout: layouts/home.php; estilo: css/home.css; animacoes: js/home-*.js.
 * Dados das animacoes (Restaurante Modelo, pedidos, clientes) sao ilustrativos e ficam so no navegador.
 * @var list<array<string, mixed>> $planos
 * @var bool $planosIndisponiveis
 */
use Cardapim\Core\AssetUrl;
use Cardapim\Core\Icon;
use Cardapim\Services\Configuracoes;

$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$logoPreta = Configuracoes::logoOuPadrao('logo_preta');
$logoBrancaDemo = Configuracoes::logoOuPadrao('logo_branca');
$iconeDemo = Configuracoes::logoOuPadrao('icone');
$sprite = AssetUrl::asset('icons/lucide.svg');
?>
<section class="hero" aria-labelledby="hero-title">
    <div class="hero-bg" aria-hidden="true">
        <span class="hero-grid-lines"></span>
    </div>

    <div class="shell hero-layout">
        <div class="hero-copy">
            <h1 id="hero-title" class="hero-title">
                <span class="hero-line">Seu restaurante cresce.</span>
                <em class="hero-line"><?= marca_html() ?> acompanha.</em>
            </h1>
            <p class="hero-lead">Pedidos, mesas, caixa, cozinha e delivery no mesmo ritmo. O <?= marca_html() ?> está chegando para deixar a operação mais simples, do primeiro pedido ao último fechamento.</p>
            <div class="hero-actions">
                <a class="btn btn-primary btn-lg" href="/cadastro">Quero conhecer <?= Icon::svg('arrow-up-right', 'icon-move') ?></a>
                <a class="hero-link" href="#como-funciona">Como funciona <?= Icon::svg('arrow-down', 'icon-move-y') ?></a>
            </div>
        </div>

        <div class="impressora" data-impressora aria-label="Simulação de pedidos por canal">
            <div class="impressora-saida">
                <article class="impressora-papel" id="comanda-exemplo" aria-label="Comanda de demonstração">
                    <img class="impressora-logo" src="<?= $e($logoPreta) ?>" width="128" height="40" alt="<?= marca_html() ?>">
                    <div class="impressora-pedido">
                        <span>Pedido <strong data-pedido-numero>#042</strong></span>
                        <span data-pedido-canal>iFood</span>
                    </div>
                    <ul class="impressora-itens" data-pedido-itens>
                        <li><span>1× Smash duplo</span><span>R$ 32,00</span></li>
                        <li><span>1× Batata</span><span>R$ 14,00</span></li>
                    </ul>
                    <div class="impressora-total"><span>Total</span><strong data-pedido-total>R$ 46,00</strong></div>
                </article>
            </div>
            <div class="impressora-frente">
                <span class="impressora-fenda" aria-hidden="true"></span>
                <div class="impressora-painel">
                    <div class="impressora-canais" role="group" aria-label="Canal do próximo pedido" hidden>
                        <button type="button" data-canal="ifood" aria-pressed="true">iFood</button>
                        <button type="button" data-canal="online" aria-pressed="false">Cardápio online</button>
                        <button type="button" data-canal="salao" aria-pressed="false">Salão</button>
                    </div>
                    <span class="impressora-luz" aria-hidden="true"></span>
                </div>
            </div>
            <p class="sr-only" id="dica-corte">Puxe o papel para cima para destacar. Quanto antes puxar, menor o cupom.</p>
            <p class="sr-only" role="status" data-pedido-aviso></p>
        </div>
    </div>
</section>

<section class="section canais" aria-labelledby="canais-titulo">
    <div class="shell canais-layout">
        <h2 id="canais-titulo">Uma operação,<br><em>vários canais.</em></h2>
        <ul class="canais-lista">
            <li class="canal-card">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('utensils-crossed') ?></span>
                <strong>Salão e mesas</strong>
            </li>
            <li class="canal-card">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('store') ?></span>
                <strong>Balcão e retirada</strong>
            </li>
            <li class="canal-card">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('bike') ?></span>
                <strong>Delivery próprio</strong>
            </li>
            <li class="canal-card">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('message-circle') ?></span>
                <strong>WhatsApp</strong>
                <span class="canal-selo">API oficial da Meta</span>
            </li>
            <li class="canal-card">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('shopping-bag') ?></span>
                <strong>iFood</strong>
            </li>
            <li class="canal-card is-breve">
                <span class="canal-icone" aria-hidden="true"><?= Icon::svg('utensils') ?></span>
                <strong>99Food</strong>
                <span class="canal-selo is-breve">Em breve</span>
            </li>
        </ul>
    </div>
</section>
<section class="section tempo-real" id="recursos" aria-labelledby="tempo-real-titulo">
    <div class="shell tempo-real-layout">
        <header class="tempo-real-texto">
            <h2 id="tempo-real-titulo">Acompanhamento<br><em>em tempo real.</em></h2>
            <p>Cada mesa aberta aparece na hora para toda a equipe. Toque em uma mesa e veja a comanda: o que foi pedido, quando e por quem.</p>
            <ul class="tr-pontos">
                <li><?= Icon::svg('armchair', 'icon-sm') ?>Mapa do salão com mesas livres e ocupadas</li>
                <li><?= Icon::svg('user', 'icon-sm') ?>Quem lançou cada item e em que horário</li>
                <li><?= Icon::svg('receipt', 'icon-sm') ?>Total da mesa atualizado a cada lançamento</li>
            </ul>
        </header>

        <div class="tr-demo" data-tempo-real>
            <p class="sr-only">Demonstração: escolha uma mesa do salão para ver a comanda dela.</p>
            <div class="tr-salao" role="group" aria-label="Mesas do salão. Escolha uma mesa para ver a comanda.">
                <div class="tr-painel-topo"><strong>Salão</strong><span data-salao-resumo>Toque em uma mesa</span></div>
                <ul class="tr-mesas">
                    <li><button type="button" class="tr-mesa" data-mesa="1" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>1</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="2" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>2</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="3" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>3</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="4" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>4</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="5" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>5</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="6" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>6</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="7" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>7</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                    <li><button type="button" class="tr-mesa" data-mesa="8" aria-pressed="false">
                        <span class="tr-tampo" aria-hidden="true"><span class="tr-cadeira tr-cadeira-c"></span><span class="tr-cadeira tr-cadeira-e"></span><span class="tr-cadeira tr-cadeira-d"></span><span class="tr-cadeira tr-cadeira-b"></span><strong>8</strong><small data-mesa-total></small></span>
                        <span class="tr-status" data-mesa-status>Livre</span>
                        <span class="tr-cliente" data-mesa-cliente></span>
                    </button></li>
                </ul>
            </div>
            <div class="tr-comanda" aria-live="polite">
                <div class="tr-painel-topo">
                    <strong><?= Icon::svg('receipt', 'icon-sm') ?><span data-comanda-titulo>Mesa 5</span></strong>
                    <span data-comanda-cliente>Rafa</span>
                </div>
                <ul class="tr-itens" data-comanda-itens></ul>
                <div class="tr-comanda-total"><span data-comanda-qtd>Itens (0)</span><strong data-comanda-total>R$ 0,00</strong></div>
            </div>
        </div>
    </div>
</section>
<section class="section link-pedido" id="como-funciona" aria-labelledby="titulo-link-pedido">
    <div class="shell link-pedido-layout">
        <div class="section-head link-pedido-head">
            <h2 id="titulo-link-pedido">Seu link. Seu pedido.<br><em>Sem taxa por venda.</em></h2>
            <p>Compartilhe o link do seu cardápio no WhatsApp, no Instagram e no Google. O cliente escolhe, paga no Pix e o pedido cai direto no painel, pronto para aceitar.</p>
            <ul class="link-pedido-pontos">
                <li><?= Icon::svg('link', 'icon-sm') ?>Cardápio com a marca da sua loja</li>
                <li><?= Icon::svg('message-circle', 'icon-sm') ?>Cliente entra pelo WhatsApp, sem senha</li>
                <li><?= Icon::svg('bell-ring', 'icon-sm') ?>Pedido chega no painel na hora</li>
            </ul>
        </div>

        <div class="ld-escala">
        <div class="ld-palco" data-link-demo>
            <p class="sr-only">Demonstração animada: um cliente faz o pedido pelo link do cardápio no celular e o pedido aparece no painel da loja, onde é aceito e enviado ao preparo.</p>

            <?php // Painel da loja (atrás, à direita) ?>
            <div class="ld-sistema" aria-hidden="true">
                <div class="ld-janela-barra"><span></span><span></span><span></span><em>deliveryzim.com.br/restaurante-modelo/caixa/delivery</em></div>
                <div class="ld-sistema-corpo">
                    <aside class="ld-lateral">
                        <img class="ld-lateral-logo" src="<?= $e($logoBrancaDemo) ?>" alt="" width="110" height="26">
                        <div class="ld-modo"><?= Icon::svg('monitor', 'icon-sm') ?><span><small>Modo caixa</small>Restaurante Modelo</span></div>
                        <ul class="ld-menu">
                            <li><?= Icon::svg('wallet', 'icon-sm') ?>Caixa<em>Aberto</em></li>
                            <li class="ld-menu-titulo">Atendimento</li>
                            <li><?= Icon::svg('armchair', 'icon-sm') ?>Mesas e comandas</li>
                            <li class="is-ativo"><?= Icon::svg('bike', 'icon-sm') ?>Delivery</li>
                            <li><?= Icon::svg('calendar', 'icon-sm') ?>Agendamentos</li>
                        </ul>
                        <div class="ld-fila">
                            <div class="ld-fila-topo"><?= Icon::svg('bike', 'icon-sm') ?>Pedidos de delivery<b data-ld-contagem>2</b></div>
                            <div class="ld-fila-card is-novo" data-ld-fila-novo hidden><span><strong>#43</strong><em>Novo</em></span><small>Vitor · Cardápio online</small><small>R$ 35,00</small></div>
                            <div class="ld-fila-card"><span><strong>#42</strong><em class="is-saiu">Saiu</em></span><small>Graziela · iFood</small><small>R$ 49,44</small></div>
                            <div class="ld-fila-card"><span><strong>#41</strong><em class="is-pronto">Pronto</em></span><small>Maria · Balcão</small><small>R$ 11,00</small></div>
                        </div>
                    </aside>
                    <div class="ld-principal">
                        <div class="ld-topo">Caixa <span>›</span> <strong>Delivery</strong><em><?= Icon::svg('bell', 'icon-sm') ?>Som ligado</em></div>
                        <div class="ld-alerta" data-ld-alerta hidden><?= Icon::svg('bell-ring', 'icon-sm') ?><strong>Novo pedido #43</strong> · Cardápio online</div>

                        <div class="ld-vazio" data-ld-vazio>
                            <?= Icon::svg('inbox') ?>
                            <strong>Nenhum pedido novo</strong>
                            <span>Os pedidos do cardápio online aparecem aqui na hora.</span>
                        </div>

                        <div class="ld-pedido" data-ld-pedido hidden>
                            <div class="ld-pedido-cabeca">
                                <div><h3>Pedido #43</h3><p>Entrega · Cardápio online · feito às 20:25</p></div>
                                <span class="ld-botao-claro"><?= Icon::svg('printer', 'icon-sm') ?>Imprimir</span>
                            </div>
                            <ol class="ld-etapas" data-ld-etapas>
                                <li class="is-feita">Recebido</li><li>Em preparo</li><li>Pronto</li><li>Saiu</li><li>Entregue</li>
                            </ol>
                            <div class="ld-pedido-grade">
                                <div class="ld-cartao">
                                    <p class="ld-entregador" data-ld-entregador hidden><?= Icon::svg('bike', 'icon-sm') ?>Saiu com <strong>Diel</strong> às 20:41</p>
                                    <span class="ld-acao" data-ld-alvo="aceitar" data-ld-acao><?= Icon::svg('check', 'icon-sm') ?><span data-ld-acao-texto>Aceitar e preparar</span></span>
                                    <div class="ld-pagamento">
                                        <strong><?= Icon::svg('qr-code', 'icon-sm') ?>Pagamento</strong>
                                        <span>Pix · pago agora</span>
                                        <b>R$ 35,00</b>
                                        <small data-ld-comprovante>Comprovante enviado pelo WhatsApp</small>
                                    </div>
                                </div>
                                <div class="ld-cartao">
                                    <p class="ld-linha"><?= Icon::svg('user', 'icon-sm') ?><strong>Vitor</strong></p>
                                    <p class="ld-linha ld-sub"><?= Icon::svg('phone', 'icon-sm') ?>(85) 99999-1234</p>
                                    <p class="ld-linha"><?= Icon::svg('map-pin', 'icon-sm') ?><span>Rua das Flores, 120 · Aldeota · 1,2 km</span></p>
                                    <div class="ld-itens">
                                        <p><b>1x</b><span>Smash duplo<em>Obs.: sem cebola</em></span><strong>R$ 32,00</strong></p>
                                        <p class="ld-sub"><span>Taxa de entrega</span><strong>R$ 3,00</strong></p>
                                        <p class="ld-total"><span>Total</span><strong>R$ 35,00</strong></p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php // Celular do cliente (na frente) ?>
            <div class="ld-celular" aria-hidden="true">
                <div class="ld-tela">
                    <div class="ld-url"><?= Icon::svg('lock', 'icon-sm') ?>deliveryzim.com.br/restaurante-modelo</div>

                    <?php // 1. Cardápio ?>
                    <div class="ld-camada ld-cardapio is-ativa" data-ld-tela="cardapio">
                        <div class="ld-capa"></div>
                        <div class="ld-loja">
                            <img src="<?= $e($iconeDemo) ?>" alt="" width="54" height="54">
                            <div><strong>Restaurante Modelo</strong><span class="ld-aberto"><?= Icon::svg('circle-check', 'icon-sm') ?>Aberto agora</span><small><?= Icon::svg('map-pin', 'icon-sm') ?>Aldeota · Fortaleza/CE</small></div>
                        </div>
                        <div class="ld-busca"><?= Icon::svg('search', 'icon-sm') ?>Buscar no cardápio</div>
                        <div class="ld-chips"><span class="is-ativo">Lanches</span><span>Porções</span><span>Bebidas</span></div>
                        <p class="ld-categoria">Lanches <small>3</small></p>
                        <div class="ld-lista">
                                <div class="ld-item" data-ld-item="smash">
                                    <span class="ld-item-foto"><?= Icon::svg('hamburger') ?></span>
                                    <span class="ld-item-texto"><strong>Smash duplo</strong><small>Pão brioche, dois blends e cheddar</small><b>R$ 32,00</b></span>
                                    <span class="ld-item-qtd" data-ld-badge hidden>1x</span>
                                    <span class="ld-mais" data-ld-alvo="mais-smash"><?= Icon::svg('plus') ?></span>
                                </div>
                                <div class="ld-item" data-ld-item="batata">
                                    <span class="ld-item-foto"><?= Icon::svg('utensils') ?></span>
                                    <span class="ld-item-texto"><strong>Batata frita</strong><small>Porção média com cheddar</small><b>R$ 14,00</b></span>
                                    <span class="ld-item-qtd" data-ld-badge hidden>1x</span>
                                    <span class="ld-mais" data-ld-alvo="mais-batata"><?= Icon::svg('plus') ?></span>
                                </div>
                                <div class="ld-item" data-ld-item="coca">
                                    <span class="ld-item-foto"><?= Icon::svg('coffee') ?></span>
                                    <span class="ld-item-texto"><strong>Coca-Cola lata 350ml</strong><b>R$ 6,00</b></span>
                                    <span class="ld-item-qtd" data-ld-badge hidden>1x</span>
                                    <span class="ld-mais" data-ld-alvo="mais-coca"><?= Icon::svg('plus') ?></span>
                                </div>
                        </div>
                        <div class="ld-toast" data-ld-toast hidden>1x Smash duplo na sacola.</div>
                        <div class="ld-barra-sacola" data-ld-alvo="sacola" data-ld-barra hidden><b>1</b>Ver sacola<strong>R$ 32,00</strong></div>
                    </div>

                    <?php // 2. Produto ?>
                    <div class="ld-folha" data-ld-tela="produto">
                        <div class="ld-folha-caixa">
                            <span class="ld-pegador"></span>
                            <span class="ld-fechar"><?= Icon::svg('x', 'icon-sm') ?></span>
                            <h4>Smash duplo</h4>
                            <p class="ld-preco">R$ 32,00</p>
                            <div class="ld-foto-grande"><?= Icon::svg('hamburger') ?></div>
                            <p class="ld-rotulo"><?= Icon::svg('pencil', 'icon-sm') ?>Alguma observação? <small>(opcional)</small></p>
                            <div class="ld-campo ld-campo-alto"><span data-ld-obs></span><i class="ld-cursor"></i></div>
                            <div class="ld-folha-rodape">
                                <span class="ld-qtd"><?= Icon::svg('minus', 'icon-sm') ?><b>1</b><?= Icon::svg('plus', 'icon-sm') ?></span>
                                <span class="ld-botao" data-ld-alvo="adicionar">Adicionar<strong>R$ 32,00</strong></span>
                            </div>
                        </div>
                    </div>

                    <?php // 3. Sacola ?>
                    <div class="ld-folha" data-ld-tela="sacola">
                        <div class="ld-folha-caixa">
                            <span class="ld-pegador"></span>
                            <h4 class="ld-titulo-icone"><?= Icon::svg('shopping-bag', 'icon-sm') ?>Sua sacola</h4>
                            <div class="ld-sacola-item"><span><strong>Smash duplo</strong><small>Sem cebola</small><b>R$ 32,00</b></span><span class="ld-qtd"><?= Icon::svg('trash', 'icon-sm') ?><b>1</b><?= Icon::svg('plus', 'icon-sm') ?></span></div>
                            <p class="ld-resumo"><span>Subtotal</span><span>R$ 32,00</span></p>
                            <p class="ld-resumo"><span>Entrega</span><span>Calculada na próxima etapa</span></p>
                            <p class="ld-resumo ld-resumo-total"><span>Total</span><strong>R$ 32,00</strong></p>
                            <span class="ld-botao ld-botao-largo" data-ld-alvo="continuar">Continuar<strong>R$ 32,00</strong></span>
                        </div>
                    </div>

                    <?php // 4. Entrar com WhatsApp ?>
                    <div class="ld-folha" data-ld-tela="login">
                        <div class="ld-folha-caixa">
                            <span class="ld-pegador"></span>
                            <span class="ld-zap"><?= Icon::svg('message-circle', 'icon-sm') ?></span>
                            <h4>Entre com seu WhatsApp</h4>
                            <p class="ld-texto">Sem senha: enviamos um código para o seu WhatsApp.</p>
                            <p class="ld-rotulo">Número do WhatsApp</p>
                            <div class="ld-campo"><em>+55</em><span data-ld-fone></span><i class="ld-cursor"></i></div>
                            <span class="ld-botao ld-botao-largo" data-ld-alvo="codigo"><?= Icon::svg('send', 'icon-sm') ?>Receber código no WhatsApp</span>
                        </div>
                    </div>

                    <?php // 5. Finalizar pedido ?>
                    <div class="ld-camada ld-finalizar" data-ld-tela="finalizar">
                        <div class="ld-cabeca"><?= Icon::svg('arrow-left', 'icon-sm') ?><strong>Restaurante Modelo</strong><em><?= Icon::svg('circle-user', 'icon-sm') ?>Vitor</em></div>
                        <h4>Finalizar pedido</h4>
                        <div class="ld-bloco">
                            <p class="ld-bloco-titulo"><b>1</b>Como você quer receber?</p>
                            <div class="ld-opcoes">
                                <span class="ld-opcao" data-ld-alvo="entrega" data-ld-opcao="entrega"><?= Icon::svg('truck', 'icon-sm') ?><strong>Entrega</strong><small>R$ 3,00 · 30–40 min</small><i></i></span>
                                <span class="ld-opcao"><?= Icon::svg('store', 'icon-sm') ?><strong>Retirar no local</strong><small>Sem taxa</small><i></i></span>
                            </div>
                        </div>
                        <div class="ld-bloco">
                            <p class="ld-bloco-titulo"><b>2</b>Pagamento</p>
                            <p class="ld-grupo">Pagar agora</p>
                            <span class="ld-opcao ld-opcao-linha" data-ld-alvo="pix" data-ld-opcao="pix"><?= Icon::svg('qr-code', 'icon-sm') ?><span><strong>Pix</strong><small>Pague com o QR Code e envie o comprovante pelo WhatsApp.</small></span><i></i></span>
                            <p class="ld-grupo">Pagar na entrega</p>
                            <div class="ld-opcoes">
                                <span class="ld-opcao"><?= Icon::svg('credit-card', 'icon-sm') ?><strong>Cartão</strong><small>Débito ou crédito</small><i></i></span>
                                <span class="ld-opcao"><?= Icon::svg('banknote', 'icon-sm') ?><strong>Dinheiro</strong><small>Com troco</small><i></i></span>
                            </div>
                        </div>
                        <div class="ld-rodape-fixo"><span><small>Total</small><strong data-ld-total>R$ 32,00</strong></span><span class="ld-botao" data-ld-alvo="fazer">Fazer pedido</span></div>
                    </div>

                    <?php // 7. Saiu para entrega (mapa) ?>
                    <div class="ld-camada ld-recebido ld-entrega" data-ld-tela="entrega">
                        <div class="ld-cabeca"><?= Icon::svg('arrow-left', 'icon-sm') ?><strong>Restaurante Modelo</strong><em><?= Icon::svg('circle-user', 'icon-sm') ?>Vitor</em></div>
                        <div class="ld-bloco ld-confirmacao">
                            <span class="ld-ok ld-ok-moto" data-ld-entrega-icone><?= Icon::svg('bike') ?></span>
                            <small>Pedido #43 · feito às 20:25</small>
                            <h4 data-ld-entrega-titulo>Saiu para entrega</h4>
                            <p data-ld-entrega-texto>O entregador está a caminho.</p>
                        </div>
                        <div class="ld-bloco ld-mapa-bloco">
                            <p class="ld-mapa-info"><span data-ld-eta>Chega em 8 min</span><small>Diel · moto</small></p>
                            <svg class="ld-mapa" viewBox="0 0 260 200" role="presentation" aria-hidden="true">
                                <rect width="260" height="200" fill="#eceee6"/>
                                <path d="M228 0 h32 v80 q-18 -6 -24 -30 q-6 -26 -8 -50z" fill="#bfe3ee"/>
                                <g fill="#dfe2d8"><rect x="8" y="8" width="46" height="30" rx="3"/><rect x="62" y="8" width="40" height="30" rx="3"/><rect x="110" y="8" width="52" height="30" rx="3"/><rect x="8" y="46" width="30" height="40" rx="3"/><rect x="46" y="46" width="56" height="40" rx="3"/><rect x="110" y="46" width="24" height="40" rx="3"/><rect x="142" y="46" width="40" height="40" rx="3"/><rect x="8" y="94" width="46" height="44" rx="3"/><rect x="62" y="94" width="40" height="44" rx="3"/><rect x="110" y="94" width="52" height="44" rx="3"/><rect x="170" y="94" width="40" height="44" rx="3"/><rect x="8" y="146" width="30" height="46" rx="3"/><rect x="46" y="146" width="56" height="46" rx="3"/><rect x="110" y="146" width="52" height="46" rx="3"/><rect x="170" y="146" width="40" height="46" rx="3"/><rect x="218" y="146" width="34" height="46" rx="3"/><rect x="190" y="8" width="30" height="30" rx="3"/><rect x="190" y="46" width="30" height="40" rx="3"/></g>
                                <rect x="120" y="150" width="34" height="30" rx="3" fill="#cfe8cf"/>
                                <path class="ld-rota-fundo" d="M34 178 V90 H106 V42 H186 V20 H238"/>
                                <path class="ld-rota" data-ld-rota d="M34 178 V90 H106 V42 H186 V20 H238"/>
                                <g transform="translate(34 178)"><circle r="11" fill="#1b1210"/><use class="ld-mapa-ic-claro" href="<?= $sprite ?>#store" x="-6" y="-6" width="12" height="12"/></g>
                                <g transform="translate(238 20)"><circle r="11" fill="#fff" stroke="#1b1210" stroke-width="2"/><use class="ld-mapa-ic-escuro" href="<?= $sprite ?>#house" x="-6" y="-6" width="12" height="12"/></g>
                                <g class="ld-moto" data-ld-moto transform="translate(34 178)"><circle r="12" fill="#ff4a1c" stroke="#fff" stroke-width="2.5"/><use class="ld-mapa-ic-claro" href="<?= $sprite ?>#bike" x="-7" y="-7" width="14" height="14"/></g>
                            </svg>
                        </div>
                    </div>

                    <?php // 6. Pedido recebido ?>
                    <div class="ld-camada ld-recebido" data-ld-tela="recebido">
                        <div class="ld-cabeca"><?= Icon::svg('arrow-left', 'icon-sm') ?><strong>Restaurante Modelo</strong><em><?= Icon::svg('circle-user', 'icon-sm') ?>Vitor</em></div>
                        <div class="ld-bloco ld-confirmacao">
                            <span class="ld-ok"><?= Icon::svg('circle-check') ?></span>
                            <small>Pedido #43 · feito às 20:25</small>
                            <h4 data-ld-status-titulo>Pedido recebido</h4>
                            <p data-ld-status-texto>O restaurante já recebeu seu pedido.</p>
                        </div>
                        <ol class="ld-linha-tempo" data-ld-linha-tempo>
                            <li class="is-feita"><span>Pedido recebido</span><small>20:25</small></li>
                            <li><span>Em preparo</span><small></small></li>
                            <li><span>Saiu para entrega</span><small></small></li>
                            <li><span>Entregue</span><small></small></li>
                        </ol>
                    </div>
                </div>
            </div>

            <?php // Celular/tablet: aviso do painel abaixo do celular ?>
            <div class="ld-aviso-painel" aria-hidden="true">
                <span class="ld-aviso-icone"><?= Icon::svg('monitor', 'icon-sm') ?></span>
                <span><small>Painel da loja</small><strong data-ld-aviso-texto>Aguardando pedidos</strong></span>
                <em data-ld-aviso-status hidden>Novo</em>
            </div>

        </div>
        </div>
    </div>
</section>

<?php // Parceria Sunne: beneficio de energia para clientes (dez/2026). Logo servida pelo site da Sunne. ?>
<section class="section parceria-sunne" id="parceria-sunne" aria-labelledby="parceria-sunne-titulo">
    <div class="shell parceria-layout">
        <div class="parceria-numero" aria-hidden="true">
            <small>até</small>
            <strong data-contador="20">20%</strong>
        </div>
        <div class="parceria-texto">
            <p class="parceria-selo"><?= Icon::svg('zap', 'icon-sm') ?>Benefício exclusivo</p>
            <h2 id="parceria-sunne-titulo">Cliente <?= marca_html() ?> paga menos<br><em>na conta de energia.</em></h2>
            <p>Em parceria com a Sunne, seu restaurante tem até 20% de desconto na conta de luz com energia solar por assinatura. Sem obra e sem instalar placas.</p>
            <div class="parceria-rodape">
                <span class="parceria-logo">
                    <small>Parceiro</small>
                    <img src="https://sunne.com.br/wp-content/uploads/2024/06/Sunne-nova-logo-19.webp" width="148" height="31" alt="Sunne" loading="lazy" decoding="async">
                </span>
                <a class="btn btn-primary" href="/cadastro">Quero economizar <?= Icon::svg('arrow-up-right', 'icon-move') ?></a>
            </div>
        </div>
    </div>
</section>

<section class="section oferta" id="planos" aria-labelledby="oferta-title">
<div class="shell">
<header class="section-head"><h2 id="oferta-title">Escolha seu plano.</h2></header>
<p class="oferta-descricao">Todos os planos têm as mesmas funções. Só muda a forma de pagar: por mês, a cada 6 meses ou a cada 12 meses.</p>
<?php if ($planos !== []): ?>
<div class="oferta-grid">
<?php foreach ($planos as $plano): ?>
<?php
    $nome = $e((string) $plano['nome']);
    $descricaoPlano = $e(trim((string) ($plano['descricao'] ?? '')));
    $valor = number_format((float) $plano['valor'], 2, ',', '.');
    $periodicidade = match ($plano['periodo']) {
        'mensal' => 'por mês',
        'semestral' => 'a cada 6 meses',
        'anual' => 'a cada 12 meses',
        'vitalicio' => 'pagamento único',
        default => 'por período',
    };
?>
  <article class="oferta-plano">
    <h3><?= $nome ?></h3>
    <p class="oferta-preco" aria-label="R$ <?= $valor ?> <?= $periodicidade ?>"><strong>R$ <?= $valor ?></strong><small><?= $periodicidade ?></small></p>
<?php if ($descricaoPlano !== ''): ?>
    <p class="oferta-plano-descricao"><?= $descricaoPlano ?></p>
<?php endif; ?>
    <a class="btn btn-primary" href="/cadastro?plano_id=<?= (int) $plano['id'] ?>" aria-label="Assinar agora o plano <?= $nome ?>">Assinar agora</a>
  </article>
<?php endforeach; ?>
</div>
<p class="oferta-nota"><?= Icon::svg('info', 'icon-sm') ?>Pagamento seguro pelo Asaas. Sem fidelidade: cancele quando quiser no seu painel.</p>
<?php else: ?>
<div class="plans-empty" role="status">
  <span class="plans-empty-icon"><?= Icon::svg('wallet', 'icon-lg') ?></span>
<?php if (!empty($planosIndisponiveis)): ?>
  <h3>Não conseguimos carregar os planos agora.</h3>
  <p>Recarregue a página em alguns instantes.</p>
<?php else: ?>
  <h3>Nenhum plano disponível no momento.</h3>
  <p>Estamos preparando novas opções de assinatura. Volte em breve.</p>
<?php endif; ?>
</div>
<?php endif; ?>
<div class="oferta-incluso" aria-labelledby="oferta-incluso-titulo">
  <h3 id="oferta-incluso-titulo"><?= Icon::svg('badge-check') ?>Tudo isso em todos os planos</h3>
  <div class="oferta-grupos">
    <div class="oferta-grupo">
      <h4>Atendimento</h4>
      <ul><li><?= Icon::svg('check', 'icon-sm') ?>Pedidos de salão, balcão e delivery</li><li><?= Icon::svg('check', 'icon-sm') ?>Mesas e comandas com app do garçom</li><li><?= Icon::svg('check', 'icon-sm') ?>Caixa (PDV) com abertura e fechamento</li><li><?= Icon::svg('check', 'icon-sm') ?>Tela da cozinha (KDS)</li><li><?= Icon::svg('check', 'icon-sm') ?>Agendamentos e encomendas</li></ul>
    </div>
    <div class="oferta-grupo">
      <h4>Vendas online</h4>
      <ul><li><?= Icon::svg('check', 'icon-sm') ?>Cardápio online com link da loja</li><li><?= Icon::svg('check', 'icon-sm') ?>Login do cliente pelo WhatsApp</li><li><?= Icon::svg('check', 'icon-sm') ?>Pix, cartão e dinheiro na entrega</li><li><?= Icon::svg('check', 'icon-sm') ?>Acompanhamento do pedido em tempo real</li><li><?= Icon::svg('check', 'icon-sm') ?>Cupons de desconto e fidelidade</li></ul>
    </div>
    <div class="oferta-grupo">
      <h4>Gestão</h4>
      <ul><li><?= Icon::svg('check', 'icon-sm') ?>Estoque de produtos, insumos e complementos</li><li><?= Icon::svg('check', 'icon-sm') ?>Financeiro: contas, extrato e fechamentos</li><li><?= Icon::svg('check', 'icon-sm') ?>Relatórios de vendas</li><li><?= Icon::svg('check', 'icon-sm') ?>Equipe com permissões por função</li><li><?= Icon::svg('check', 'icon-sm') ?>Painel do entregador</li><li><?= Icon::svg('check', 'icon-sm') ?>Módulo fiscal (NFC-e)</li><li><?= Icon::svg('check', 'icon-sm') ?><a href="#parceria-sunne">Até 20% de desconto na conta de energia</a></li></ul>
    </div>
    <div class="oferta-grupo">
      <h4>Integrações</h4>
      <ul><li><?= Icon::svg('check', 'icon-sm') ?>iFood: pedidos e cardápio</li><li><?= Icon::svg('check', 'icon-sm') ?>WhatsApp da loja</li><li><?= Icon::svg('check', 'icon-sm') ?>Impressão automática de pedidos</li><li><?= Icon::svg('check', 'icon-sm') ?>Importação de cardápio por planilha</li><li><?= Icon::svg('check', 'icon-sm') ?>Suporte pelo próprio sistema</li><li class="is-novo"><?= Icon::svg('check', 'icon-sm') ?><span>Agente de IA no WhatsApp <em>Novo</em></span></li></ul>
    </div>
  </div>
</div>
<article class="oferta-personalizada">
  <div><h3>Personalizado</h3><p>Para restaurantes que precisam adaptar o sistema à sua operação.</p></div>
  <strong>Sob consulta</strong>
</article>
</div>
</section>

<section class="section planos-final" aria-labelledby="cta-title">
    <div class="shell">
        <div class="cta-panel" data-reveal>
            <h2 id="cta-title">Seu restaurante organizado<br><em>a partir de hoje.</em></h2>
            <p>Crie sua conta, cadastre o cardápio e receba pedidos do salão, do seu link e do iFood num lugar só.</p>
            <a class="btn btn-primary btn-lg" href="/cadastro">Criar minha conta <?= Icon::svg('arrow-up-right', 'icon-move') ?></a>
        </div>
    </div>
</section>
