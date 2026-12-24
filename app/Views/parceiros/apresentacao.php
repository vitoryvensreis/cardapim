<?php
/** Pagina de apresentacao do programa para influenciadores. Espera: $b, $conta, $restaurantes (quantidade), $config. */
use Cardapim\Core\Icon;
use Cardapim\Shared\Numero;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cadastro = $e($b . ($conta !== null ? '/inicio' : '/cadastro'));
$chamada = $conta !== null ? 'Abrir meu painel' : 'Quero ser parceiro';
$passos = [
    ['user-plus', 'Crie seu cadastro', 'É grátis. Você informa seus dados e onde divulga.'],
    ['store', 'Escolha os restaurantes', 'Veja a comissão de cada um e peça a parceria.'],
    ['share-2', 'Divulgue seu cupom', 'Você recebe um código, um link e um QR Code só seus.'],
    ['banknote', 'Receba no Pix', 'Cada venda vira comissão. O saque é uma vez por mês.'],
];
$duvidas = [
    ['Quanto custa participar?', 'Nada. O cadastro e os cupons são grátis para você.'],
    ['Quem define a comissão?', 'O restaurante. Você vê o valor antes de pedir a parceria. Se ele quiser diminuir depois, só vale com o seu aceite.'],
    ['Quando o dinheiro fica disponível?', 'No começo do mês, o restaurante recebe a fatura das vendas do mês anterior. Quando ele paga, o valor aparece no seu saldo para sacar.'],
    ['Qual é o valor mínimo para sacar?', Numero::reais((string) $config['saque_minimo']) . '. Se o saldo for menor, ele fica guardado para o mês seguinte.'],
    ['O cupom vale em pedidos na loja?', 'Sim, se o restaurante permitir. Ele pode valer no link do cardápio, no caixa e na mesa.'],
    ['Preciso ter muitos seguidores?', 'Não. Cada cadastro é analisado, e o que conta é divulgar de verdade para gente da região.'],
];
?>
<section class="pc-hero" aria-labelledby="pc-titulo">
    <div class="shell pc-hero-layout">
        <div class="pc-cartao pc-hero-texto">
            <h1 id="pc-titulo">Você indica.<br>O restaurante vende.<br><em>Você ganha.</em></h1>
            <p>Divulgue cupons de restaurantes da sua região e receba comissão por cada venda feita com o seu código.</p>
            <div class="pc-acoes">
                <a class="btn pc-btn-escuro" href="<?= $cadastro ?>"><?= $chamada ?> <?= Icon::svg('arrow-up-right', 'icon-move') ?></a>
                <a class="btn btn-outline" href="#como-funciona">Como funciona</a>
            </div>
        </div>
        <div class="pc-demo" data-pc-demo aria-hidden="true">
            <div class="pc-ticket">
                <span class="pc-ticket-topo">Seu cupom</span>
                <strong class="pc-ticket-codigo">ANA10</strong>
                <span class="pc-ticket-info">10% para o cliente</span>
                <span class="pc-ticket-info is-forte">5% de comissão para você</span>
            </div>
            <ul class="pc-vendas">
                <li><?= Icon::svg('shopping-bag', 'icon-sm') ?><span>Pizzaria<small>pedido pelo link</small></span><b>+ R$ 4,50</b></li>
                <li><?= Icon::svg('utensils', 'icon-sm') ?><span>Hamburgueria<small>pedido na mesa</small></span><b>+ R$ 6,20</b></li>
                <li><?= Icon::svg('bike', 'icon-sm') ?><span>Açaí<small>delivery</small></span><b>+ R$ 2,80</b></li>
            </ul>
        </div>
    </div>
</section>

<section class="pc-secao" id="como-funciona" aria-labelledby="pc-como">
    <div class="shell">
        <h2 id="pc-como">Do seu post<br><em>ao seu Pix.</em></h2>
        <ol class="pc-passos">
            <?php foreach ($passos as [$icone, $titulo, $texto]): ?>
                <li class="pc-cartao" data-reveal><span class="pc-icone"><?= Icon::svg($icone) ?></span><h3><?= $titulo ?></h3><p><?= $texto ?></p></li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>

<section class="pc-secao is-escura" id="quanto-ganha" aria-labelledby="pc-quanto">
    <div class="shell pc-quanto" data-pc-ganho>
        <div>
            <h2 id="pc-quanto">Quanto você<br><em>pode ganhar.</em></h2>
            <p>Mude os números e veja. É uma simulação: o ganho real depende das vendas e da comissão de cada restaurante.</p>
            <div class="pc-controles">
                <label>Vendas por mês <output data-pc-saida="vendas">100</output><input type="range" min="10" max="500" step="10" value="100" data-pc-campo="vendas"></label>
                <label>Valor médio do pedido <output data-pc-saida="ticket">R$ 60</output><input type="range" min="20" max="200" step="5" value="60" data-pc-campo="ticket"></label>
                <label>Comissão <output data-pc-saida="comissao">5%</output><input type="range" min="1" max="20" step="1" value="5" data-pc-campo="comissao"></label>
            </div>
        </div>
        <div class="pc-resultado"><span>Sua comissão no mês</span><strong data-pc-resultado>R$ 300</strong><small>antes do desconto do cupom</small></div>
    </div>
</section>

<section class="pc-secao" id="duvidas" aria-labelledby="pc-duvidas">
    <div class="shell pc-duvidas">
        <h2 id="pc-duvidas">Dúvidas<br><em>de quem começa.</em></h2>
        <div>
            <?php foreach ($duvidas as [$pergunta, $resposta]): ?>
                <details class="pc-cartao"><summary><?= $e($pergunta) ?><?= Icon::svg('chevron-down', 'icon-sm') ?></summary><p><?= $e($resposta) ?></p></details>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="pc-final" aria-labelledby="pc-final">
    <div class="shell"><h2 id="pc-final"><?= $restaurantes > 1 ? (int) $restaurantes . ' restaurantes esperando por você.' : 'Comece a indicar hoje.' ?></h2><a class="btn pc-btn-escuro" href="<?= $cadastro ?>"><?= $chamada ?> <?= Icon::svg('arrow-up-right', 'icon-move') ?></a></div>
</section>
