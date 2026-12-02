<?php
use Cardapim\Core\Icon;
use Cardapim\Services\Gerencia\RelatoriosService as S;
use Cardapim\Shared\Numero;
$e=static fn($v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$reais=static fn($v):string=>Numero::reais((string)($v??'0'));
$quando=static fn($v):string=>$v?date('d/m/Y H:i',strtotime((string)$v)):'—';
?>
<div class="painel-page relatorios-page rel-detalhe">
    <header class="painel-cabecalho"><div><h1><?= $d===null?'Pedido não encontrado':'Detalhes do pedido' ?></h1><p>Consulta de histórico · somente leitura</p></div><div class="painel-acoes"><a class="btn btn-outline" href="<?= $e($voltar) ?>"><?= Icon::svg('arrow-left','icon-sm') ?> Voltar ao relatório</a></div></header>
    <?php require __DIR__.'/_abas.php'; ?>
    <?php if($d===null): ?><section class="bloco"><div class="lista-vazia"><?= Icon::svg('search') ?><strong>Pedido não encontrado</strong><p>Volte ao relatório para selecionar um pedido.</p></div></section>
    <?php else:
        $p=$d['pedido'];
        $p['valor_registrado']='0.00';
        $centavos=array_sum(array_map(static fn($pg)=>Numero::centavos((string)$pg['valor']),$d['pagamentos']));
        $p['valor_registrado']=\Cardapim\Services\Caixa\CaixaService::dec($centavos);
        $p['formas_registradas']=implode(',',array_unique(array_column($d['pagamentos'],'forma')));
        $tom=match($p['status']){'concluido'=>'vendido','cancelado'=>'cancelado',default=>'aberto'};
        $pgStatus=S::pagamentoPedido($p);
        $tomPg=match($pgStatus){'Pago'=>'vendido','Cancelado','Estornado'=>'cancelado',default=>'aberto'};
        $ativos=array_values(array_filter($d['itens'],static fn($i)=>$i['cancelado_em']===null));
        $cancelados=array_values(array_filter($d['itens'],static fn($i)=>$i['cancelado_em']!==null));
        ?>
        <section class="bloco rel-pedido-cabecalho">
            <div><small><?= !empty($p['numero_dia'])?'Pedido diário':'Pedido sem número diário' ?></small><h2><?= !empty($p['numero_dia'])?'#'.$e($p['numero_dia']):'Nº '.$e($p['numero']) ?></h2><p>Número único: <strong><?= $e($p['numero']) ?></strong><?php if(!empty($p['dia_operacional'])): ?> · Expediente <?= $e(date('d/m/Y',strtotime($p['dia_operacional']))) ?><?php endif; ?></p></div>
            <div class="rel-pedido-cab-status"><span class="rel-status rel-status-<?= $tom ?>"><?= $e(S::statusPedido($p)) ?></span><span class="rel-status rel-status-<?= $tomPg ?>"><?= $e($pgStatus) ?></span><strong><?= $e($reais($p['total'])) ?></strong></div>
        </section>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('user') ?> Cliente e atendimento</h2></div>
            <dl class="rel-dados">
                <div><dt>Cliente / comanda</dt><dd><?= $e(S::cliente($p)) ?></dd></div>
                <div><dt>Atendimento</dt><dd><?= $e(S::atendimento($p)) ?></dd></div>
                <?php if(!empty($p['cliente_whatsapp'])): ?><div><dt>WhatsApp</dt><dd><?= $e($p['cliente_whatsapp']) ?></dd></div><?php endif; ?>
                <?php if(!empty($p['comanda_nome'])): ?><div><dt>Comanda</dt><dd><?= $e($p['comanda_nome']) ?></dd></div><?php endif; ?>
                <div><dt>Abertura</dt><dd><?= $e($quando($p['criado_em'])) ?><?= !empty($d['autor'])?' · '.$e($d['autor']):'' ?></dd></div>
                <?php if(!empty($p['agendado_para'])): ?><div><dt>Agendado para</dt><dd><?= $e($quando($p['agendado_para'])) ?></dd></div><?php endif; ?>
                <?php if(!empty($p['concluido_em'])): ?><div><dt>Finalização</dt><dd><?= $e($quando($p['concluido_em'])) ?></dd></div><?php endif; ?>
                <?php if(!empty($p['cancelado_em'])): ?><div><dt>Cancelamento</dt><dd><?= $e($quando($p['cancelado_em'])) ?><?= !empty($p['motivo_cancelamento'])?' · '.$e($p['motivo_cancelamento']):'' ?></dd></div><?php endif; ?>
                <?php if(($p['tipo']??'')==='entrega'): ?><div class="rel-dado-largo"><dt>Endereço de entrega</dt><dd><?= $e(implode(', ',array_filter([$p['entrega_logradouro']??'',$p['entrega_numero']??'',$p['entrega_complemento']??'',$p['entrega_bairro']??'',$p['entrega_cidade']??'']))) ?></dd></div><?php endif; ?>
                <?php if(!empty($p['observacao'])): ?><div class="rel-dado-largo"><dt>Observação</dt><dd><?= $e($p['observacao']) ?></dd></div><?php endif; ?>
            </dl>
        </section>
        <div class="rel-detalhe-colunas">
            <section class="bloco">
                <div class="bloco-cabecalho"><h2><?= Icon::svg('receipt') ?> Itens do pedido</h2></div>
                <?php if($ativos===[]): ?><p class="rel-nota">Nenhum item ativo.</p><?php endif; ?>
                <div class="rel-detalhe-lista">
                    <?php foreach($ativos as $i): ?><div class="rel-detalhe-linha"><span><strong><?= $e(S::quantidade((string)$i['quantidade'],(string)$i['unidade'])) ?> · <?= $e($i['nome']) ?></strong><?php foreach(['combo_nome','complementos_texto','observacao','autor'] as $campo): if(!empty($i[$campo])): ?><small><?= $e($i[$campo]) ?></small><?php endif; endforeach; ?></span><strong><?= $e($reais($i['total'])) ?></strong></div><?php endforeach; ?>
                </div>
                <dl class="rel-total-lista">
                    <div><dt>Subtotal</dt><dd><?= $e($reais($p['subtotal'])) ?></dd></div>
                    <?php foreach(['taxa_entrega'=>'Entrega','taxa_servico'=>'Serviço','taxa_pagamento'=>'Taxa de pagamento','desconto'=>'Desconto'] as $campo=>$rotulo): if(Numero::centavos((string)($p[$campo]??'0'))!==0): ?><div><dt><?= $e($rotulo) ?></dt><dd><?= $campo==='desconto'?'−':'' ?><?= $e($reais($p[$campo])) ?></dd></div><?php endif; endforeach; ?>
                    <div class="rel-total-final"><dt>Total do pedido</dt><dd><?= $e($reais($p['total'])) ?></dd></div>
                </dl>
                <?php if($cancelados!==[]): ?><h3 class="rel-cancelados-titulo">Itens cancelados</h3><div class="rel-detalhe-lista"><?php foreach($cancelados as $i): ?><div class="rel-detalhe-linha"><span><strong><?= $e(S::quantidade((string)$i['quantidade'],(string)$i['unidade'])) ?> · <?= $e($i['nome']) ?></strong><small><?= $e($quando($i['cancelado_em'])) ?><?= !empty($i['cancelado_por'])?' · '.$e($i['cancelado_por']):'' ?></small><small><?= $e($i['motivo_cancelamento']??'') ?></small></span><span><?= $e($reais($i['total'])) ?></span></div><?php endforeach; ?></div><?php endif; ?>
            </section>
            <section class="bloco">
                <div class="bloco-cabecalho"><h2><?= Icon::svg('wallet') ?> Pagamento</h2></div>
                <dl class="rel-total-lista"><div><dt>Forma de pagamento</dt><dd><?= $e(S::formasPedido($p)) ?></dd></div><div><dt>Situação</dt><dd><?= $e($pgStatus) ?></dd></div><?php if(!empty($p['pago_em'])): ?><div><dt>Confirmação</dt><dd><?= $e($quando($p['pago_em'])) ?></dd></div><?php endif; ?></dl>
                <h3>Registros de pagamento</h3>
                <?php if($d['pagamentos']===[]): ?><p class="rel-nota"><?= $p['pagamento_status']==='pago'?'Pagamento confirmado no pedido, sem lançamento financeiro vinculado neste momento.':'Nenhum lançamento de pagamento vinculado.' ?></p><?php endif; ?>
                <div class="rel-detalhe-lista"><?php foreach($d['pagamentos'] as $pg): ?><div class="rel-detalhe-linha"><span><strong><?= $e(S::formaPedido((string)$pg['forma'])) ?></strong><small><?= $e($quando($pg['criado_em'])) ?><?= !empty($pg['autor'])?' · '.$e($pg['autor']):'' ?></small><?php if(Numero::centavos((string)$pg['troco'])>0): ?><small>Troco: <?= $e($reais($pg['troco'])) ?></small><?php endif; ?><?php if(Numero::centavos((string)$pg['taxa'])>0): ?><small>Taxa: <?= $e($reais($pg['taxa'])) ?></small><?php endif; ?></span><strong><?= $e($reais($pg['valor'])) ?></strong></div><?php endforeach; ?></div>
                <dl class="rel-total-lista"><div class="rel-total-final"><dt>Valor registrado</dt><dd><?= $e($reais($p['valor_registrado'])) ?></dd></div><?php if($p['pagamento_status']==='pendente'&&$p['status']!=='cancelado'): ?><div><dt>A receber (saldo registrado)</dt><dd><?= $e($reais(\Cardapim\Services\Caixa\CaixaService::dec(max(0,Numero::centavos((string)$p['total'])-$centavos)))) ?></dd></div><?php endif; ?></dl>
                <p class="rel-nota">Os lançamentos são históricos. Consulte a situação de pagamento acima para identificar cancelamentos ou estornos.</p>
            </section>
        </div>
        <section class="bloco">
            <div class="bloco-cabecalho"><h2><?= Icon::svg('clock') ?> Histórico do pedido</h2></div>
            <?php if($d['eventos']===[]): ?><p class="rel-nota">Nenhum evento registrado.</p><?php endif; ?>
            <ol class="rel-eventos"><?php foreach($d['eventos'] as $ev): ?><li><span class="rel-evento-marca" aria-hidden="true"></span><div><strong><?= $e($ev['descricao']) ?></strong><small><?= $e($quando($ev['criado_em'])) ?><?= !empty($ev['autor'])?' · '.$e($ev['autor']):'' ?></small></div></li><?php endforeach; ?></ol>
        </section>
    <?php endif; ?>
</div>
