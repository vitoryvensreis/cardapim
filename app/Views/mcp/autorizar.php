<?php
/** O gerente libera (ou nao) a IA. Espera: $aplicativo, $destino, $loja, $gerente, $soLeitura, $idPedido, $csrf. */
use Cardapim\Core\Icon;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
        <h1>Conectar <?= $e($aplicativo === 'Programa neste computador' ? 'um programa deste computador' : 'o ' . $aplicativo) ?> à loja <?= $e($loja) ?>?</h1>
        <p>Você entrou como <?= $e($gerente) ?>. Só continue se foi você que começou esta conexão.</p>
        <form method="post" action="/mcp/autorizar/confirmar">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="pedido" value="<?= $e($idPedido) ?>">
            <fieldset>
                <legend>O que a IA pode fazer</legend>
                <?php if (!$soLeitura): ?>
                <label class="mcp-opcao">
                    <input type="radio" name="acesso" value="alterar" checked>
                    <span><strong>Consultar e alterar</strong><small>Vê a loja, cadastra produtos, cuida de pedidos, mesas, estoque, caixa e iFood. Mudanças importantes passam por uma prévia.</small></span>
                </label>
                <?php endif; ?>
                <label class="mcp-opcao">
                    <input type="radio" name="acesso" value="consultar"<?= $soLeitura ? ' checked' : '' ?>>
                    <span><strong>Só consultar</strong><small>Vê relatórios, estoque, produtos, pedidos e mesas. Não muda nada.</small></span>
                </label>
            </fieldset>
            <ul class="mcp-regras">
                <li><?= Icon::svg('lock', 'icon-sm') ?>A IA não recebe a sua senha.</li>
                <li><?= Icon::svg('eye', 'icon-sm') ?>A empresa da IA recebe os dados que você consultar, como vendas e, em pedidos abertos, nome, telefone e endereço do cliente.</li>
                <li><?= Icon::svg('unplug', 'icon-sm') ?>Você desconecta quando quiser em Integrações.</li>
            </ul>
            <div class="mcp-acoes">
                <button class="btn btn-primary" type="submit" name="decisao" value="permitir">Permitir</button>
                <button class="btn btn-outline" type="submit" name="decisao" value="negar">Não permitir</button>
            </div>
        </form>
        <p class="mcp-rodape">Depois você volta para <?= $e($destino) ?>.</p>
