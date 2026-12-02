<?php
use Cardapim\Core\Icon;
use Cardapim\Services\Pedidos\StatusPedido;
use Cardapim\Shared\Numero;

$pageStyles = [...($pageStyles ?? []), 'css/agendamentos.css'];
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static fn (string $v, DateTimeImmutable $d, string $f = 'todos'): string => $urlAgenda . '?' . http_build_query(['vista' => $v, 'data' => $d->format('Y-m-d')] + ($f !== 'todos' ? ['filtro' => $f] : []));
$meses = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
$semanas = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
$diasSemana = ['Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado', 'Domingo'];
$titulo = match ($vista) {
    'dia' => $dia->format('d/m/Y'),
    'semana' => $inicio->format('d/m') . ' a ' . $fim->modify('-1 day')->format('d/m/Y'),
    'ano' => $inicio->format('Y'),
    default => $meses[(int) $inicio->format('n')] . ' de ' . $inicio->format('Y'),
};
$status = ['agendado' => 'Agendado', 'em_preparo' => 'Em preparo', 'pronto' => 'Pronto', 'saiu_entrega' => 'Em entrega', 'concluido' => 'Concluído', 'cancelado' => 'Cancelado'];
$contagens = ['todos' => 0, 'pagos' => 0, 'pendentes' => 0, 'cancelados' => 0];
$lista = [];
foreach ($agenda as $data => $pedidos) {
    foreach ($pedidos as $p) {
        $grupo = match (true) {
            $p['status'] === 'cancelado' => 'cancelados',
            $p['pagamento_status'] === 'pago' => 'pagos',
            $p['pagamento_status'] === 'pendente' => 'pendentes',
            default => 'todos',
        };
        $contagens['todos']++;
        if ($grupo !== 'todos') $contagens[$grupo]++;
        if ($filtro === 'todos' || $filtro === $grupo) $lista[$data][] = $p;
    }
}
$rotulosFiltro = ['todos' => 'Todas', 'pagos' => 'Pagas', 'pendentes' => 'A receber', 'cancelados' => 'Canceladas'];
$resumos = [
    ['todos', 'Encomendas', 'calendar-clock', 'total'],
    ['pagos', 'Pagas', 'circle-check', 'pago'],
    ['pendentes', 'A receber', 'wallet', 'pendente'],
];
$hoje = date('Y-m-d');
?>
<div class="painel-page agenda-pagina">
    <header class="painel-cabecalho"><div><h1>Agendamentos</h1><p>Organize as encomendas por data e horário.</p></div></header>
    <?php if (!$habilitado): ?>
        <p class="conta-aviso">A agenda será disponibilizada após a atualização do banco de dados.</p>
    <?php else: ?>
        <div class="agenda-resumo" aria-label="Resumo do período">
            <?php foreach ($resumos as [$chaveResumo, $rotulo, $icone, $tom]): ?>
                <a class="agenda-indicador is-<?= $e($tom) ?>" href="<?= $e($link($vista, $dia, $chaveResumo)) ?>#agenda-lista"<?= $filtro === $chaveResumo ? ' aria-current="true"' : '' ?>>
                    <span class="agenda-indicador-icone"><?= Icon::svg($icone) ?></span>
                    <span><strong><?= $contagens[$chaveResumo] ?></strong><small><?= $e($rotulo) ?></small></span>
                </a>
            <?php endforeach; ?>
        </div>
        <section class="bloco agenda-painel" aria-label="Calendário">
            <div class="agenda-barra">
                <div class="agenda-navegacao">
                    <a class="agenda-seta" aria-label="Período anterior" title="Período anterior" href="<?= $e($link($vista, $anterior, $filtro)) ?>"><?= Icon::svg('arrow-left') ?></a>
                    <h2><?= $e($titulo) ?></h2>
                    <a class="agenda-seta" aria-label="Próximo período" title="Próximo período" href="<?= $e($link($vista, $proximo, $filtro)) ?>"><?= Icon::svg('arrow-right') ?></a>
                    <a class="agenda-hoje" href="<?= $e($link($vista, new DateTimeImmutable('today'), $filtro)) ?>">Hoje</a>
                </div>
                <nav class="agenda-vistas" aria-label="Visualização do calendário">
                    <?php foreach (['dia'=>'Dia','semana'=>'Semana','mes'=>'Mês','ano'=>'Ano'] as $v => $rotulo): ?>
                        <a href="<?= $e($link($v, $dia, $filtro)) ?>"<?= $v === $vista ? ' aria-current="page"' : '' ?>><?= $e($rotulo) ?></a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <?php if (in_array($vista, ['mes','ano'], true)): ?>
                <div class="<?= $vista === 'ano' ? 'agenda-ano' : 'agenda-mes' ?>">
                <?php for ($m = 0; $m < ($vista === 'ano' ? 12 : 1); $m++):
                    $primeiro = $inicio->modify('+' . $m . ' months'); $dias = (int) $primeiro->format('t'); ?>
                    <section class="agenda-mes-bloco">
                        <?php if ($vista === 'ano'): ?><h3><a href="<?= $e($link('mes', $primeiro, $filtro)) ?>"><?= $e($meses[(int) $primeiro->format('n')]) ?></a></h3><?php endif; ?>
                        <div class="agenda-grade">
                            <?php foreach ($semanas as $s): ?><span class="agenda-semana"><?= $e($s) ?></span><?php endforeach; ?>
                            <?php for ($i = 1; $i < (int) $primeiro->format('N'); $i++): ?><span class="agenda-dia-vazio" aria-hidden="true"></span><?php endfor; ?>
                            <?php for ($n = 1; $n <= $dias; $n++):
                                $d = $primeiro->setDate((int) $primeiro->format('Y'), (int) $primeiro->format('n'), $n);
                                $chave = $d->format('Y-m-d'); $qtd = count($agenda[$chave] ?? []);
                                ?>
                                <a class="agenda-dia<?= $qtd ? ' tem-pedido' : '' ?><?= $chave === $hoje ? ' hoje' : '' ?>" href="<?= $e($link('dia', $d, $filtro)) ?>" aria-label="<?= $e($d->format('d/m/Y') . ': ' . $qtd . ' encomendas') ?>"<?= $chave === $hoje ? ' aria-current="date"' : '' ?>>
                                    <strong><?= $n ?></strong>
                                    <?php if ($qtd): ?><small class="agenda-quantidade"><?= $qtd ?><span class="agenda-quantidade-texto"><?= $vista === 'mes' ? ' ped.' : '' ?></span></small><?php endif; ?>
                                </a>
                            <?php endfor; ?>
                        </div>
                    </section>
                <?php endfor; ?>
                </div>
                <div class="agenda-legenda"><span><i class="agenda-marca-hoje" aria-hidden="true"></i>Hoje</span><span><i class="agenda-marca-pedido" aria-hidden="true"></i>Com encomendas</span></div>
            <?php endif; ?>
        </section>
        <section id="agenda-lista" class="bloco agenda-lista" aria-labelledby="agenda-titulo-lista">
            <header class="agenda-lista-topo">
                <div><h2 id="agenda-titulo-lista"><?= $vista === 'dia' ? 'Encomendas do dia' : 'Encomendas do período' ?></h2><p><?= array_sum(array_map('count', $lista)) ?> de <?= $contagens['todos'] ?> encomendas · <?= $e($titulo) ?></p></div>
                <nav class="agenda-filtros" aria-label="Filtrar encomendas">
                    <?php foreach ($rotulosFiltro as $f => $rotulo): ?>
                        <a href="<?= $e($link($vista, $dia, $f)) ?>#agenda-lista"<?= $filtro === $f ? ' aria-current="true"' : '' ?>><?= $e($rotulo) ?></a>
                    <?php endforeach; ?>
                </nav>
            </header>
            <?php if ($lista === []): ?>
                <div class="agenda-vazia"><?= Icon::svg('calendar') ?><strong><?= $filtro === 'todos' ? 'Nenhuma encomenda neste período' : 'Nenhuma encomenda neste filtro' ?></strong><p><?= $filtro === 'todos' ? 'Escolha outra data para consultar os agendamentos.' : 'Selecione Todas para consultar o período completo.' ?></p></div>
            <?php endif; ?>
            <?php foreach ($lista as $data => $pedidos): $dataDia = new DateTimeImmutable($data); ?>
                <section class="agenda-grupo">
                    <h3><?= Icon::svg('calendar', 'icon-sm') ?><?= $e($diasSemana[(int) $dataDia->format('N') - 1] . ', ' . $dataDia->format('d') . ' de ' . mb_strtolower($meses[(int) $dataDia->format('n')]) . ' de ' . $dataDia->format('Y')) ?><small><?= count($pedidos) ?> <?= count($pedidos) === 1 ? 'encomenda' : 'encomendas' ?></small></h3>
                    <?php foreach ($pedidos as $p):
                        $forma = (string) ($p['forma_pagamento'] ?? '');
                        $pago = $p['pagamento_status'] === 'pago';
                        $cancelado = $p['status'] === 'cancelado';
                        $antecipado = in_array($forma, ['pix_online','pix_comprovante'], true);
                        $entrega = $p['tipo'] === 'entrega';
                        $rotuloForma = StatusPedido::FORMAS[$forma] ?? 'Forma não informada';
                        $rotuloPagamento = match (true) {
                            $cancelado && $pago => 'Pago · pedido cancelado',
                            $cancelado => 'Cancelado',
                            $pago => 'Pago',
                            $p['pagamento_status'] !== 'pendente' => 'Pagamento ' . (string) $p['pagamento_status'],
                            $antecipado => 'Aguardando Pix',
                            in_array($forma, ['pix_entrega','debito','credito','dinheiro'], true) => $entrega ? 'Pagar na entrega' : 'Pagar na retirada',
                            default => 'A receber',
                        };
                        $tom = $cancelado ? 'cancelado' : ($pago ? 'pago' : ($antecipado ? 'pendente' : 'neutro'));
                        $iconePagamento = $cancelado ? 'circle-x' : ($pago ? 'circle-check' : ($antecipado ? 'qr-code' : 'wallet'));
                        $tomStatus = match ($p['status']) {
                            'cancelado' => 'cancelado', 'concluido', 'pronto' => 'pago',
                            'em_preparo', 'saiu_entrega' => 'pendente', default => 'neutro',
                        };
                        ?>
                        <a class="agenda-pedido" href="<?= $e($urlPedido . (int) $p['id']) ?>">
                            <span class="agenda-horario"><?= Icon::svg('clock', 'icon-sm') ?><strong><?= $e(substr($p['agendado_para'], 11, 5)) ?></strong></span>
                            <span class="agenda-cliente"><strong>#<?= (int) $p['numero'] ?> · <?= $e((string) ($p['cliente_nome'] ?: 'Cliente')) ?></strong><small><?= Icon::svg($entrega ? 'bike' : 'shopping-bag', 'icon-sm') ?><?= $entrega ? 'Entrega' : 'Retirada' ?> <span aria-hidden="true">·</span> <?= $e($rotuloForma) ?></small></span>
                            <span class="agenda-status is-<?= $e($tomStatus) ?>"><?= $e($status[$p['status']] ?? $p['status']) ?></span>
                            <span class="agenda-valores"><strong><?= $e(Numero::reais((string) $p['total'])) ?></strong><small class="agenda-pagamento is-<?= $e($tom) ?>"><?= Icon::svg($iconePagamento, 'icon-sm') ?><?= $e($rotuloPagamento) ?></small></span>
                            <span class="agenda-acessar"><?= Icon::svg('chevron-right', 'icon-sm') ?></span>
                        </a>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</div>
