<?php
/** Painel do influenciador: situacao da conta, saldo e cupons. Espera: $conta, $parcerias, $saldo, $b, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\Numero;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$r = static fn (int $c): string => Numero::reais(($c < 0 ? '-' : '') . Desconto::dec(abs($c)));
?>
<div class="shell pc-pagina">
    <header class="pc-topo"><h1>Olá, <?= $e(Conta::primeiroNome($conta)) ?>.</h1><p>Seus cupons, suas vendas e seu saldo.</p></header>

    <?php if ($conta['email_confirmado_em'] === null): ?>
        <section class="pc-cartao pc-destaque" aria-labelledby="pc-email">
            <h2 id="pc-email"><?= Icon::svg('mail-check') ?>Confirme seu e-mail</h2>
            <p>Enviamos um código de 6 números para <?= $e(Conta::emailMascarado((string) $conta['email'])) ?>. A análise do cadastro começa depois disso.</p>
            <form class="pc-codigo" method="post" action="<?= $e($b) ?>/confirmar-email">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <label><span class="sr-only">Código</span><input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="000000" required></label>
                <button class="btn pc-btn-escuro" type="submit">Confirmar</button>
            </form>
            <form method="post" action="<?= $e($b) ?>/codigo"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="para" value="email"><button class="pc-link" type="submit">Enviar outro código</button></form>
        </section>
    <?php elseif ($conta['status'] === 'pendente'): ?>
        <section class="pc-cartao pc-destaque"><h2><?= Icon::svg('hourglass') ?>Cadastro em análise</h2><p>Estamos conferindo seus dados. Avisamos por e-mail assim que for aprovado. Enquanto isso, veja os <a href="<?= $e($b) ?>/restaurantes">restaurantes participantes</a>.</p></section>
    <?php elseif ($conta['status'] === 'bloqueado'): ?>
        <section class="pc-cartao pc-destaque"><h2><?= Icon::svg('ban') ?>Conta bloqueada</h2><p>Seus cupons pararam de valer<?= $conta['status_motivo'] !== null ? ': ' . $e((string) $conta['status_motivo']) : '' ?>. O saldo das vendas já feitas continua seu.</p></section>
    <?php endif; ?>

    <ul class="pc-numeros" aria-label="Seu saldo">
        <li class="is-forte"><span>Disponível para sacar</span><strong><?= $e($r($saldo['disponivel'])) ?></strong><a href="<?= $e($b) ?>/financeiro">Ver financeiro</a></li>
        <li><span>Aguardando o restaurante pagar</span><strong><?= $e($r($saldo['aguardando'])) ?></strong></li>
        <li><span>Vendas ainda não faturadas</span><strong><?= $e($r($saldo['aberto'])) ?></strong></li>
    </ul>

    <div class="pc-titulo"><h2>Meus cupons</h2><a class="btn btn-outline btn-sm" href="<?= $e($b) ?>/restaurantes"><?= Icon::svg('plus', 'icon-sm') ?>Novo restaurante</a></div>
    <?php if ($parcerias === []): ?>
        <section class="pc-cartao pc-vazio"><span class="pc-icone"><?= Icon::svg('ticket-percent') ?></span><h3>Você ainda não tem cupons</h3><p>Escolha um restaurante, peça a parceria e comece a divulgar.</p><a class="btn pc-btn-escuro" href="<?= $e($b) ?>/restaurantes">Ver restaurantes</a></section>
    <?php else: ?>
        <div class="pc-grade">
            <?php foreach ($parcerias as $p): $link = Programa::linkCupom((string) $p['slug'], (string) $p['codigo']); $id = (int) $p['id']; ?>
                <article class="pc-cartao pc-parceria is-<?= $e((string) $p['status']) ?>">
                    <header><h3><?= $e((string) $p['restaurante']) ?></h3><span class="pc-status"><?= $e(Parcerias::STATUS[$p['status']]) ?></span></header>
                    <?php if ($p['status'] === 'ativa'): ?>
                        <p class="pc-codigo-grande" translate="no"><?= $e((string) $p['codigo']) ?></p>
                        <div class="pc-divulgar">
                            <button class="btn pc-btn-escuro btn-sm" type="button" data-pc-copiar="<?= $e($link) ?>"><?= Icon::svg('link', 'icon-sm') ?>Copiar link</button>
                            <button class="btn btn-outline btn-sm" type="button" data-pc-copiar="<?= $e((string) $p['codigo']) ?>"><?= Icon::svg('copy', 'icon-sm') ?>Copiar código</button>
                            <button class="btn btn-outline btn-sm" type="button" data-pc-qr="<?= $e($link) ?>" data-pc-qr-nome="<?= $e((string) $p['codigo']) ?>"><?= Icon::svg('qr-code', 'icon-sm') ?>QR Code</button>
                        </div>
                        <div class="pc-qr" data-pc-qr-area hidden></div>
                    <?php endif; ?>
                    <p class="pc-regras"><?= $e(ucfirst(Programa::resumoOferta($p))) ?>.</p>
                    <?php if ($p['motivo'] !== null): ?><p class="pc-regras">Motivo: <?= $e((string) $p['motivo']) ?></p><?php endif; ?>
                    <?php if ((int) $p['vendas'] > 0): ?><dl class="pc-mini"><div><dt>Vendas</dt><dd><?= (int) $p['vendas'] ?></dd></div><div><dt>Comissão</dt><dd><?= $e(Numero::reais((string) $p['comissao'])) ?></dd></div></dl><?php endif; ?>
                    <?php if ($p['status'] === 'proposta'): ?>
                        <p><strong>O restaurante propôs estes valores.</strong> O cupom só vale se você aceitar.</p>
                        <div class="pc-divulgar">
                            <?php foreach (['aceitar' => ['Aceitar', 'pc-btn-escuro'], 'recusar' => ['Recusar', 'btn-outline']] as $acao => [$rotulo, $classe]): ?>
                                <form method="post" action="<?= $e("$b/parcerias/$id/$acao") ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn <?= $classe ?> btn-sm" type="submit"><?= $rotulo ?></button></form>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif (in_array($p['status'], ['ativa', 'pausada', 'pedido'], true)): ?>
                        <details class="pc-sair-parceria"><summary>Encerrar parceria</summary><p>O cupom para de valer na hora. Suas comissões continuam no extrato.</p>
                            <form method="post" action="<?= $e("$b/parcerias/$id/sair") ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn btn-outline btn-sm" type="submit">Confirmar</button></form></details>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
