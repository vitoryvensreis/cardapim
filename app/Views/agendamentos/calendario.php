<?php
use Cardapim\Core\Icon;
use Cardapim\Shared\Numero;
$pageStyles = [...($pageStyles ?? []), 'css/agendamentos.css'];
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static fn (string $v, DateTimeImmutable $d): string => $urlAgenda . '?vista=' . $v . '&data=' . $d->format('Y-m-d');
$meses = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
$semanas = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
$titulo = match ($vista) {
    'dia' => $dia->format('d/m/Y'),
    'semana' => $inicio->format('d/m') . ' a ' . $fim->modify('-1 day')->format('d/m/Y'),
    'ano' => $inicio->format('Y'),
    default => $meses[(int) $inicio->format('n')] . ' de ' . $inicio->format('Y'),
};
$status = ['agendado' => 'Agendado', 'em_preparo' => 'Em preparo', 'pronto' => 'Pronto', 'saiu_entrega' => 'Em entrega', 'concluido' => 'Concluído', 'cancelado' => 'Cancelado'];
?>
<div class="painel-page agenda-pagina">
    <header class="painel-cabecalho"><div><h1>Agendamentos</h1><p>Encomendas confirmadas, por data e horário.</p></div></header>
    <?php if (!$habilitado): ?><p class="conta-aviso">A agenda será disponibilizada após a atualização do banco de dados.</p><?php else: ?>
    <div class="bloco agenda-painel">
        <nav class="agenda-vistas" aria-label="Visualização do calendário">
            <?php foreach (['dia'=>'Dia','semana'=>'Semana','mes'=>'Mês','ano'=>'Ano'] as $v => $rotulo): ?>
                <a class="btn <?= $v === $vista ? 'btn-primary' : 'btn-outline' ?>" href="<?= $e($link($v, $dia)) ?>"<?= $v === $vista ? ' aria-current="page"' : '' ?>><?= $e($rotulo) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="agenda-navegacao">
            <a class="btn btn-outline" aria-label="Período anterior" href="<?= $e($link($vista, $anterior)) ?>"><?= Icon::svg('chevron-left') ?></a>
            <h2><?= $e($titulo) ?></h2>
            <a class="btn btn-outline" aria-label="Próximo período" href="<?= $e($link($vista, $proximo)) ?>"><?= Icon::svg('chevron-right') ?></a>
            <a class="btn btn-outline" href="<?= $e($link($vista, new DateTimeImmutable('today'))) ?>">Hoje</a>
        </div>
        <?php if (in_array($vista, ['mes','ano'], true)): ?>
            <div class="<?= $vista === 'ano' ? 'agenda-ano' : 'agenda-mes' ?>">
            <?php for ($m = 0; $m < ($vista === 'ano' ? 12 : 1); $m++):
                $primeiro = $inicio->modify('+' . $m . ' months'); $dias = (int) $primeiro->format('t'); ?>
                <section class="agenda-mes-bloco">
                <?php if ($vista === 'ano'): ?><h3><a href="<?= $e($link('mes', $primeiro)) ?>"><?= $e($meses[(int) $primeiro->format('n')]) ?></a></h3><?php endif; ?>
                <div class="agenda-grade">
                    <?php foreach ($semanas as $s): ?><span class="agenda-semana"><?= $e($s) ?></span><?php endforeach; ?>
                    <?php for ($i = 1; $i < (int) $primeiro->format('N'); $i++): ?><span></span><?php endfor; ?>
                    <?php for ($n = 1; $n <= $dias; $n++):
                        $d = $primeiro->setDate((int) $primeiro->format('Y'), (int) $primeiro->format('n'), $n);
                        $chave = $d->format('Y-m-d'); $qtd = count($agenda[$chave] ?? []);
                        ?>
                        <a class="agenda-dia<?= $qtd ? ' tem-pedido' : '' ?><?= $chave === date('Y-m-d') ? ' hoje' : '' ?>" href="<?= $e($link('dia', $d)) ?>" aria-label="<?= $e($d->format('d/m/Y') . ': ' . $qtd . ' encomendas') ?>"><strong><?= $n ?></strong><?php if ($qtd): ?><small><?= $qtd ?><?= $vista === 'mes' ? ' ped.' : '' ?></small><?php endif; ?></a>
                    <?php endfor; ?>
                </div></section>
            <?php endfor; ?>
            </div>
        <?php endif; ?>
        <div class="agenda-lista">
        <h2><?= $vista === 'dia' ? 'Encomendas do dia' : 'Encomendas do período' ?></h2>
        <?php if ($agenda === []): ?><p>Nenhuma encomenda confirmada neste período.</p><?php endif; ?>
        <?php foreach ($agenda as $data => $pedidos): ?>
            <section><h3><?= $e(date('d/m/Y', strtotime($data))) ?></h3>
            <?php foreach ($pedidos as $p): ?>
                <a class="agenda-pedido" href="<?= $e($urlPedido . (int) $p['id']) ?>">
                    <strong><?= $e(substr($p['agendado_para'], 11, 5)) ?></strong>
                    <span><b>#<?= (int) $p['numero'] ?> · <?= $e((string) ($p['cliente_nome'] ?: 'Cliente')) ?></b><small><?= $p['tipo'] === 'entrega' ? 'Entrega' : 'Retirada' ?> · <?= $e(Numero::reais((string) $p['total'])) ?> · <?= $p['pagamento_status'] === 'pago' ? 'Pago' : 'Pagamento pendente' ?></small></span>
                    <span class="agenda-status"><?= $e($status[$p['status']] ?? $p['status']) ?></span>
                    <?= Icon::svg('chevron-right', 'icon-sm') ?>
                </a>
            <?php endforeach; ?></section>
        <?php endforeach; ?>
        </div>
    </div><?php endif; ?>
</div>
