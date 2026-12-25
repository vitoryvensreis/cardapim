<?php
/** Aba Hoje: situacao da loja com os numeros do dia e, abaixo, as pausas. Contexto em _ifood-variaveis.php e ifood.php. */
?>
    <?= $aviso($p['erros']['geral'] ?? null) ?>
    <div class="ifood-painel-operacao" id="operacao-ifood">
    <div class="ifood-faixa">
        <?php require __DIR__ . '/_ifood-situacao.php'; ?>
        <div class="integracao-numeros ifood-faixa-numeros">
            <div><span>Pedidos do iFood hoje</span><strong><?= (int) $pedidosHoje ?></strong></div>
            <div><span>Última conferência</span><strong><?= $ultimaConsulta === null ? '-' : ($ultimaConsulta < 60 ? 'Agora' : $e(date($ultimaConsulta < 86400 ? 'H:i' : 'd/m H:i', (int) strtotime((string) $integracao['verificado_em'])))) ?></strong></div>
        </div>
    </div>
    <section class="bloco" id="pausas" aria-labelledby="titulo-pausas" data-pausas data-pausas-status-url="<?= $e($base . '/integracoes/ifood/pausas/estado') ?>">
        <?php $pausas = $p['pausas']; $erroLista = $p['erros']['pausas'] ?? null; $nota = null; require __DIR__ . '/_ifood-pausas.php'; ?>
    </section>
    </div>
