<?php
/** Uma fatura com as acoes do adm. Espera: $f, $u, $e, $token, $senha. */
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Shared\Numero;

$fid = (int) $f['id'];
$aberta = in_array($f['status'], ['aberta', 'pendente'], true);
?>
<li><span><strong><?= $e((string) $f['restaurante']) ?> · <?= $e(Faturas::mes((string) $f['competencia'])) ?></strong><small>Comissões <?= $e(Numero::reais((string) $f['comissoes'])) ?>, taxa <?= $e(Numero::reais((string) $f['taxa_plataforma'])) ?>, tarifa <?= $e(Numero::reais((string) $f['tarifa'])) ?> · vence <?= date('d/m/Y', (int) strtotime((string) $f['vencimento'])) ?><?= $f['paga_em'] !== null ? ' · paga em ' . date('d/m/Y', (int) strtotime((string) $f['paga_em'])) : '' ?></small><?php if ($f['erro'] !== null): ?><small class="influ-alerta"><?= $e((string) $f['erro']) ?></small><?php endif; ?><?php if ($f['observacao'] !== null): ?><small><?= $e((string) $f['observacao']) ?></small><?php endif; ?></span>
    <span class="influ-acoes"><strong><?= $e(Numero::reais((string) $f['total'])) ?></strong><span class="etiqueta <?= $f['status'] === 'paga' ? 'etiqueta-ok' : ($aberta ? 'etiqueta-atencao' : 'etiqueta-neutra') ?>"><?= $e(Faturas::STATUS[$f['status']]) ?></span><?php if (!empty($f['link'])): ?><a class="btn btn-outline btn-sm" href="<?= $e((string) $f['link']) ?>" target="_blank" rel="noopener noreferrer">Abrir</a><?php endif; ?></span>
    <?php if ($aberta || $f['status'] === 'estornada'): ?><details class="influ-contestar"><summary>Mais ações</summary>
        <?php if ($aberta): ?><form method="post" action="<?= $u ?>/faturas/<?= $fid ?>/prorrogar"><?= $token ?><label><span>Novo vencimento</span><input type="date" name="data" min="<?= date('Y-m-d') ?>" required></label><button class="btn btn-outline btn-sm" type="submit">Prorrogar</button></form><?php endif; ?>
        <?php if ($f['status'] === 'aberta'): ?><form method="post" action="<?= $u ?>/faturas/<?= $fid ?>/gerar"><?= $token ?><button class="btn btn-outline btn-sm" type="submit">Gerar de novo no Asaas</button></form><?php endif; ?>
        <form method="post" action="<?= $u ?>/faturas/<?= $fid ?>/paga"><?= $token ?><label><span>Recebido por fora: como?</span><input name="observacao" maxlength="200" required></label><?= $senha ?><button class="btn btn-outline btn-sm" type="submit">Marcar como paga</button></form>
        <?php if ($aberta): ?><form method="post" action="<?= $u ?>/faturas/<?= $fid ?>/cancelar"><?= $token ?><label><span>Cancelar: motivo</span><input name="motivo" maxlength="200" required></label><?= $senha ?><button class="btn btn-outline btn-sm" type="submit">Cancelar fatura</button></form><?php endif; ?></details><?php endif; ?></li>
