<?php
use Cardapim\Core\Icon;
use Cardapim\Services\Gerencia\RelatoriosService as S;
use Cardapim\Shared\Numero;

// Uma linha por pedido; os itens são consultados somente ao abrir o detalhe.
$filtrado=$v['busca']!==''||$v['produto']!==''||$v['nome_historico']!==''||$v['categoria']!==''||$v['unidade']!==''||$v['funcionario']!=='';
?>
<div class="rel-pedidos-topo"><div><h2>Pedidos e comandas</h2><p><?= count($linhas) ?> pedidos nesta página<?= $mais?' · mais resultados disponíveis':'' ?></p></div></div>
<div class="rel-tabela rel-tabela-pedidos" tabindex="0" role="region" aria-label="Pedidos e comandas">
<table>
    <thead><tr><th scope="col">Pedido</th><th scope="col">Cliente / atendimento</th><th scope="col">Data e horário</th><th scope="col">Situação</th><th scope="col">Pagamento</th><th scope="col" class="rel-valor">Total</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
    <tbody>
    <?php foreach($linhas as $l):
        $tom=match($l['status']){'concluido'=>'vendido','cancelado'=>'cancelado',default=>'aberto'};
        $pg=S::pagamentoPedido($l);
        $tomPg=match($pg){'Pago'=>'vendido','Cancelado','Estornado'=>'cancelado',default=>'aberto'};
        $destino=$url.'/pedidos/'.(int)$l['id'].'?'.$filtros->query();
        ?>
        <tr>
            <td data-label="Pedido"><div class="rel-numero"><a href="<?= $e($destino) ?>"><?= !empty($l['numero_dia'])?'#'.$e($l['numero_dia']):'Nº '.$e($l['numero']) ?></a><small><?= !empty($l['numero_dia'])?'Número único: '.$e($l['numero']):'Sem número diário' ?></small><?php if(!empty($l['dia_operacional'])): ?><small>Expediente <?= $e(date('d/m/Y',strtotime($l['dia_operacional']))) ?></small><?php endif; ?></div></td>
            <td data-label="Cliente"><div class="rel-cliente"><strong><?= $e(S::cliente($l)) ?></strong><small><?= $e(S::atendimento($l)) ?></small><?php if(!empty($l['comanda_nome'])&&$l['comanda_nome']!==S::cliente($l)): ?><small>Comanda: <?= $e($l['comanda_nome']) ?></small><?php endif; ?></div></td>
            <td data-label="Data e horário"><span class="rel-horario"><?= $e(date('d/m/Y H:i',strtotime($l['momento']))) ?></span><?php if($l['momento']!==$l['criado_em']): ?><small>Aberto <?= $e(date('d/m H:i',strtotime($l['criado_em']))) ?></small><?php endif; ?></td>
            <td data-label="Situação"><span class="rel-status rel-status-<?= $tom ?>"><?= $e(S::statusPedido($l)) ?></span></td>
            <td data-label="Pagamento"><div class="rel-pg"><span><?= $e(S::formasPedido($l)) ?></span><span class="rel-status rel-status-<?= $tomPg ?>"><?= $e($pg) ?></span></div></td>
            <td data-label="Total" class="rel-valor"><strong><?= $e(Numero::reais((string)$l['total'])) ?></strong><?php if($filtrado): ?><small>Itens filtrados: <?= $e(Numero::reais((string)$l['valor_itens'])) ?></small><?php endif; ?></td>
            <td class="rel-pedido-acao" data-label="Detalhes"><a class="btn btn-outline btn-sm" href="<?= $e($destino) ?>" aria-label="Ver detalhes do pedido número único <?= $e($l['numero']) ?>"><?= Icon::svg('eye','icon-sm') ?> Detalhes</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
