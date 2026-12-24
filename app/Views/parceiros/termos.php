<?php
/** Termos do programa, para influenciadores e restaurantes. Espera: $config. */
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Shared\Numero;

$minimo = htmlspecialchars(Numero::reais((string) $config['saque_minimo']), ENT_QUOTES, 'UTF-8');
?>
<div class="shell pc-pagina pc-termos">
    <header class="pc-topo"><h1>Termos do programa</h1><p>Regras do programa de influenciadores do <?= marca_html() ?>. Versão de 24 de dezembro de 2026.</p></header>
    <article class="pc-cartao">
        <h2>Para todos</h2>
        <ul>
            <li>O programa é oferecido pela Escotilha Produtora, CNPJ 64.069.224/0001-32. Ele liga restaurantes que querem divulgação a influenciadores que ganham comissão por venda.</li>
            <li>A comissão é calculada sobre o valor dos itens já com o desconto. Entrega, serviço e taxa de cartão não entram.</li>
            <li>Só gera comissão o pedido concluído e pago. Pedido cancelado não gera. Pedidos do iFood ficam de fora.</li>
            <li>Não é permitido usar o próprio cupom, criar vendas falsas ou aplicar cupom em venda que não veio da divulgação. Isso pode bloquear a conta e anular as comissões irregulares.</li>
            <li>Podemos mudar estas regras com aviso. A mudança vale só para as vendas seguintes.</li>
        </ul>
        <h2>Para o influenciador</h2>
        <ul>
            <li>É preciso ter 18 anos ou mais, usar dados verdadeiros e ter apenas uma conta. O cadastro passa por análise.</li>
            <li>A publicidade precisa ser identificada como publicidade, conforme as regras do Conar.</li>
            <li>O influenciador trabalha por conta própria. Não há vínculo de emprego com o <?= marca_html() ?> nem com o restaurante.</li>
            <li>O valor fica disponível depois que o restaurante paga a fatura do mês. O saque é um por mês, a partir de <?= $minimo ?>, por Pix em conta do próprio titular.</li>
            <li>Depois de trocar a chave Pix, o saque espera <?= Conta::ESPERA_PIX ?> horas, por segurança.</li>
            <li>Os impostos sobre o que você recebe são sua responsabilidade. Podemos fazer as retenções exigidas por lei.</li>
            <li>Se um pagamento do restaurante for estornado, o valor correspondente deixa de ficar disponível.</li>
            <li>Você vê as vendas do seu cupom, mas nunca os dados dos clientes.</li>
        </ul>
        <h2>Para o restaurante</h2>
        <ul>
            <li>O restaurante define o desconto, a comissão e os limites, e aprova cada influenciador.</li>
            <li>No começo de cada mês, geramos uma fatura com as comissões do mês anterior, mais a tarifa do pagamento e a taxa do programa, quando houver. Ela vence no dia <?= (int) $config['vencimento_dia'] ?>.</li>
            <li>Até o vencimento, o restaurante pode contestar uma venda. A equipe do <?= marca_html() ?> decide com base nos registros.</li>
            <li>Sem o pagamento em até <?= (int) $config['tolerancia_dias'] ?> dias depois do vencimento, só o programa é pausado. O resto do sistema continua funcionando.</li>
            <li>Sair do programa para os cupons na hora, mas as comissões já geradas continuam devidas.</li>
            <li>Diminuir a comissão de uma parceria só vale depois do aceite do influenciador.</li>
        </ul>
        <h2>Seus dados</h2>
        <p>Usamos os dados do cadastro para analisar, calcular e pagar as comissões. CPF e chave Pix ficam cifrados. O restaurante vê seu nome, seu perfil de divulgação e suas vendas com ele. Veja a <a href="<?= htmlspecialchars(\Cardapim\Core\AssetUrl::base(), ENT_QUOTES) ?>/privacidade">Política de Privacidade</a>.</p>
    </article>
</div>
