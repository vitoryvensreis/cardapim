<?php
/** Bot do WhatsApp das lojas (so adm_master). Espera: $contas (final da chave e modelo), $lojas, $base, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Shared\Html\Campo;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = $base . '/integracoes/bot';
$oculto = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$n = static fn (int|string $v): string => number_format((int) $v, 0, ',', '.');
?>
<div class="painel-page painel-page-form">
    <header class="painel-cabecalho">
        <div>
            <a class="voltar-link" href="<?= $e($base . '/integracoes') ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?>Integrações</a>
            <h1>Bot do WhatsApp das lojas</h1>
            <p>Cadastre a IA e escolha quais lojas podem usar. Cada loja liga e desliga o próprio bot em Integrações.</p>
        </div>
        <span class="etiqueta <?= $contas !== [] ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= Icon::svg($contas !== [] ? 'circle-check' : 'power') ?><?= $contas !== [] ? 'IA configurada' : 'Falta a chave' ?></span>
    </header>

    <section class="bloco">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('key-round') ?>Chaves da IA</h2><p>O Gemini responde primeiro. Se ele falhar, o Groq assume. O uso é cobrado na sua conta de cada um.</p></div>
        <form method="post" action="<?= $e($url) ?>" autocomplete="off">
            <?= $oculto ?>
            <?php foreach (IaConversa::PROVEDORES as $id => [$nome, , $padrao]): $c = $contas[$id] ?? null; ?>
                <?= Campo::texto(['nome' => $id . '_chave', 'rotulo' => 'Chave do ' . $nome . ($c !== null ? ' (salva, final ' . $c['final'] . ')' : ''), 'tipo' => 'password', 'icone' => 'key-round', 'opcional' => true,
                    'dica' => $c !== null ? 'Em branco mantém a chave atual.' : 'Fica criptografada e nunca mais aparece inteira.', 'attrs' => ['autocomplete' => 'new-password', 'spellcheck' => 'false', 'maxlength' => 256]]) ?>
                <?= Campo::texto(['nome' => $id . '_modelo', 'rotulo' => 'Modelo do ' . $nome, 'valor' => (string) ($c['modelo'] ?? ''), 'opcional' => true, 'attrs' => ['maxlength' => 60, 'placeholder' => $padrao, 'spellcheck' => 'false'], 'dica' => 'Em branco: ' . $padrao . '.']) ?>
                <?php if ($c !== null): ?><?= Campo::alternador($id . '_apagar', 'Apagar a chave do ' . $nome, 'Ao salvar, o bot deixa de usar esta IA.', false) ?><?php endif; ?>
            <?php endforeach; ?>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Salvando..."><?= Icon::svg('save', 'icon-sm') ?>Salvar</button></div>
        </form>
        <?php if ($contas !== []): ?>
            <form class="bloco-rodape" method="post" action="<?= $e($url . '/testar') ?>"><?= $oculto ?><button class="btn btn-outline" type="submit" data-submit-label="Testando..."><?= Icon::svg('circle-check', 'icon-sm') ?>Testar</button></form>
        <?php endif; ?>
    </section>

    <section class="bloco" id="lojas">
        <div class="bloco-cabecalho"><h2><?= Icon::svg('store') ?>Lojas</h2><p>Aparecem as lojas ativas com WhatsApp conectado. O uso é o deste mês.</p></div>
        <?php if ($lojas === []): ?>
            <p class="texto-suave">Nenhuma loja com WhatsApp conectado ainda.</p>
        <?php else: ?>
            <ul class="avisos-recentes">
                <?php foreach ($lojas as $l): $liberado = (int) $l['liberado'] === 1; ?>
                    <li>
                        <span class="avisos-pedido"><strong><?= $e((string) $l['nome']) ?></strong> · <?= !$liberado ? 'Bloqueado' : ((int) $l['ativo'] === 1 ? 'Liberado e ativo' : 'Liberado, a loja ainda não ativou') ?></span>
                        <form method="post" action="<?= $e($url . '/liberar') ?>">
                            <?= $oculto ?><input type="hidden" name="id" value="<?= (int) $l['id'] ?>"><input type="hidden" name="liberado" value="<?= $liberado ? '0' : '1' ?>">
                            <button class="btn <?= $liberado ? 'btn-outline' : 'btn-primary' ?> btn-sm" type="submit"><?= Icon::svg($liberado ? 'lock' : 'lock-open', 'icon-sm') ?><?= $liberado ? 'Bloquear' : 'Liberar' ?></button>
                        </form>
                        <small><?= $n($l['respostas']) ?> respostas · <?= $n($l['entrada']) ?> tokens de entrada · <?= $n($l['saida']) ?> de saída<?= in_array($l['whatsapp'], ['conectado', 'erro'], true) ? '' : ' · WhatsApp desconectado' ?></small>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
