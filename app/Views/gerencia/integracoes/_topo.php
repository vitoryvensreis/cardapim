<?php
/**
 * Cabecalho das telas de integracao: icone, nome, para que serve e situacao.
 * Espera: $topo = [chave (cor do icone), icone, titulo, texto], $base. Opcional: $topoVoltar [caminho, rotulo], $topoEtiqueta (HTML pronto).
 */
use Cardapim\Core\Icon;

$t = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
[$chaveTopo, $iconeTopo, $tituloTopo, $textoTopo] = $topo;
[$voltarPara, $voltarRotulo] = $topoVoltar ?? ['/integracoes', 'Integrações'];
?>
<header class="integracao-topo-pagina">
    <a class="voltar-link" href="<?= $t($base . $voltarPara) ?>"><?= Icon::svg('arrow-left', 'icon-sm') ?><?= $t($voltarRotulo) ?></a>
    <div class="integracao-topo-linha">
        <span class="integracao-icone is-<?= $t($chaveTopo) ?>" aria-hidden="true"><?= Icon::svg($iconeTopo) ?></span>
        <div class="integracao-topo-texto">
            <h1><?= $t($tituloTopo) ?></h1>
            <p><?= $t($textoTopo) ?></p>
        </div>
        <?php if (isset($topoEtiqueta)): ?><?= $topoEtiqueta ?><?php elseif (isset($statusIntegracao)): ?><?php require __DIR__ . '/_status.php'; ?><?php endif; ?>
    </div>
</header>
