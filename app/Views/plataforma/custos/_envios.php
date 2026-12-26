<?php
/** Relatorio de envios: quem recebeu, quando, por que, por qual canal e quanto custou. Incluida por inicio.php. Espera $envios. */
use Cardapim\Core\Icon;
use Cardapim\Repositories\Plataforma\EnvioMensagemRepository;
use Cardapim\Services\Plataforma\EnviosMensagens;

if ($envios === null) { ?><section class="bloco"><div class="lista-vazia"><?= Icon::svg('clock') ?><strong>O relatório de envios fica pronto em instantes</strong><p>Atualize a página daqui a pouco.</p></div></section><?php return; }
['filtros' => $f, 'resumo' => $s, 'linhas' => $linhas, 'pagina' => $pagina, 'lojas' => $lojasFiltro] = $envios;
$escolhido = EnviosMensagens::endereco($f);
$link = static fn (array $mudar): string => $u . '?' . http_build_query(['aba' => 'envios'] + array_filter([...$escolhido, ...$mudar], static fn ($v): bool => $v !== null && $v !== ''));
$paginas = max(1, (int) ceil($s['total'] / EnviosMensagens::POR_PAGINA));
$temFiltro = array_diff_key($escolhido, ['de' => 1, 'ate' => 1]) !== [];
$hoje = date('Y-m-d');
$atalhos = ['Hoje' => [$hoje, $hoje], '7 dias' => [date('Y-m-d', time() - 6 * 86400), $hoje], 'Este mês' => [date('Y-m-01'), $hoje], 'Mês passado' => [date('Y-m-01', (int) strtotime('first day of last month')), date('Y-m-t', (int) strtotime('first day of last month'))]];
$opcao = static fn (string $v, string $t, string $a): string => '<option value="' . $e($v) . '"' . ($v === $a ? ' selected' : '') . '>' . $e($t) . '</option>';
?>
<nav class="filtros custos-atalhos" aria-label="Período"><?php foreach ($atalhos as $t => [$de, $ate]): ?><a href="<?= $e($link(['de' => $de, 'ate' => $ate])) ?>"<?= $f['de'] === $de && $f['ate'] === $ate ? ' aria-current="true"' : '' ?>><?= $t ?></a><?php endforeach; ?></nav>
<form class="custos-filtros" method="get" action="<?= $u ?>"><input type="hidden" name="aba" value="envios">
    <label><span>De</span><input type="date" name="de" value="<?= $e($f['de']) ?>" max="<?= $hoje ?>"></label>
    <label><span>Até</span><input type="date" name="ate" value="<?= $e($f['ate']) ?>" max="<?= $hoje ?>"></label>
    <label><span>Canal</span><select name="canal"><?= $opcao('', 'Todos', $f['canal']) ?><?php foreach (EnviosMensagens::CANAIS as $k => [$t]): ?><?= $opcao($k, $t, $f['canal']) ?><?php endforeach; ?></select></label>
    <label><span>Loja</span><select name="loja"><?= $opcao('', 'Todas', (string) ($f['loja'] ?? '')) ?><?php foreach ($lojasFiltro as $id): ?><?= $opcao((string) $id, $nomeLoja($id), (string) ($f['loja'] ?? '')) ?><?php endforeach; ?></select></label>
    <label><span>Motivo</span><select name="motivo"><?= $opcao('', 'Todos', $f['motivo']) ?><?php foreach (EnviosMensagens::GRUPOS as $k => $t): ?><?= $opcao($k, $t, $f['motivo']) ?><?php endforeach; ?></select></label>
    <label><span>Situação</span><select name="situacao"><?= $opcao('', 'Todas', $f['situacao']) ?><?php foreach (EnviosMensagens::SITUACOES as $k => [$t]): ?><?= $opcao($k, $t, $f['situacao']) ?><?php endforeach; ?></select></label>
    <label><span>Telefone</span><input type="search" name="telefone" inputmode="numeric" maxlength="20" placeholder="Com DDD ou só o final" value="<?= $e($f['telefone']) ?>"></label>
    <div><button class="btn btn-primary btn-sm" type="submit"><?= Icon::svg('search', 'icon-sm') ?>Filtrar</button><?php if ($temFiltro): ?><a class="btn btn-outline btn-sm" href="<?= $u ?>?aba=envios&amp;de=<?= $e($f['de']) ?>&amp;ate=<?= $e($f['ate']) ?>">Limpar</a><?php endif; ?></div>
</form>

<ul class="custos-canais">
    <?php foreach (EnviosMensagens::CANAIS as $k => [$t, $icone]): $c = $s['canais'][$k]; if ($k === 'sms' && $c['n'] === 0) { continue; } ?>
        <li class="is-<?= $k ?>"><span><?= Icon::svg($icone, 'icon-sm') ?><?= $e($t) ?></span><strong><?= $n($c['n']) ?></strong><small><?php if ($k === 'oficial'): ?>Você paga <?= $e($reais($c['plataforma'])) ?> · As lojas pagam <?= $e($reais($c['lojas'])) ?><?php if ($c['gratis'] > 0): ?><br><?= $e($plural($c['gratis'], 'foi grátis', 'foram grátis')) ?><?php endif; ?><?php elseif ($c['plataforma'] > 0): ?>Você paga <?= $e($reais($c['plataforma'])) ?><?php else: ?>Sem custo por mensagem<?php endif; ?></small></li>
    <?php endforeach; ?>
    <li<?= $s['falhas'] > 0 ? ' class="is-falha"' : '' ?>><span><?= Icon::svg($s['falhas'] > 0 ? 'circle-x' : 'circle-check', 'icon-sm') ?>Não saíram</span><strong><?= $n($s['falhas']) ?></strong><small><?php if ($s['falhas'] > 0): ?><a href="<?= $e($link(['situacao' => 'falhou'])) ?>">Ver quais e o motivo</a><?php else: ?>Nenhuma falha no período<?php endif; ?></small></li>
</ul>

<section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('message-circle') ?>Por que foram enviadas</h2></div>
    <?php if ($s['total'] === 0): ?><p class="texto-suave">Nenhuma mensagem no período.</p><?php else: ?>
    <ul class="custos-motivos"><?php foreach ($s['motivos'] as $k => $m): if ($m['n'] === 0) { continue; } ?><li><a href="<?= $e($link(['motivo' => $k])) ?>"><strong><?= $e(EnviosMensagens::GRUPOS[$k]) ?></strong><span><?= $n($m['n']) ?> · <?= $porcento($m['n'], $s['total']) ?>%<?= $m['custo'] > 0 ? ' · ' . $e($reais($m['custo'])) : '' ?></span><progress class="custos-barra" max="100" value="<?= max(1, $porcento($m['n'], $s['total'])) ?>" aria-hidden="true"></progress></a></li><?php endforeach; ?></ul><?php endif; ?></section>

<section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('send') ?><?= $e($plural($s['total'], 'mensagem', 'mensagens')) ?></h2><?php if ($s['total'] > 0): ?><a class="btn btn-outline btn-sm" href="<?= $u ?>/envios/exportar?<?= $e(http_build_query($escolhido)) ?>"><?= Icon::svg('download', 'icon-sm') ?>Baixar planilha</a><?php endif; ?><p>Toque em uma linha para ver o telefone completo e os detalhes.</p></div>
    <?php if ($linhas === []): ?><div class="lista-vazia"><?= Icon::svg('send') ?><strong><?= $temFiltro ? 'Nada com esses filtros' : 'Nenhuma mensagem no período' ?></strong><p><?= $temFiltro ? 'Tire um filtro ou aumente o período.' : 'As próximas mensagens aparecem aqui na hora em que saem.' ?></p></div>
    <?php else: ?>
    <div class="custos-envios"><div class="custos-envio-titulos" aria-hidden="true"><span>Quando</span><span>Para quem</span><span>Por quê</span><span>Canal</span><span>Situação</span><span>Custo</span></div>
        <?php foreach ($linhas as $l): [, $iconeCanal, $canal] = EnviosMensagens::CANAIS[$l['canal']] ?? ['', 'send', 'Outro']; [$texto, , $icone, $classe] = EnviosMensagens::SITUACOES[$l['situacao_chave']]; $em = (int) strtotime((string) $l['criado_em']); ?>
        <details class="custos-envio"><summary>
            <span class="is-quando"><?= date('d/m', $em) ?> <b><?= date('H:i', $em) ?></b></span>
            <span class="is-quem"><strong><?= $e(EnviosMensagens::telefone($l['destino'])) ?></strong><small><?= $e($nomeLoja($l['loja'])) ?></small></span>
            <span class="is-porque"><?= $e($l['motivo_texto']) ?></span>
            <span class="is-canal is-<?= $e((string) $l['canal']) ?>"><?= Icon::svg($iconeCanal, 'icon-sm') ?><?= $e($canal) ?></span>
            <span class="is-situacao"><span class="etiqueta <?= $classe ?>"><?= Icon::svg($icone, 'icon-sm') ?><?= $e($texto) ?></span></span>
            <span class="is-custo"><?= $e($l['custo']['texto']) ?></span></summary>
            <dl><div><dt>Telefone</dt><dd><?= $e(EnviosMensagens::telefone($l['destino'], true)) ?></dd></div>
                <div><dt>Enviada em</dt><dd><?= date('d/m/Y H:i:s', $em) ?></dd></div>
                <?php if ($l['pedido'] !== null): ?><div><dt>Pedido</dt><dd>Código interno <?= (int) $l['pedido'] ?></dd></div><?php endif; ?>
                <div><dt>Quem paga</dt><dd><?= $l['custo']['tipo'] !== 'pago' ? $e($l['custo']['tipo'] === 'espera' ? 'A Meta ainda não informou se cobrou' : 'Ninguém') : ($l['canal'] === 'oficial' && $l['loja'] > 0 ? 'A loja, direto à Meta' : 'Você') ?></dd></div>
                <?php if ($l['situacao'] >= EnvioMensagemRepository::ENTREGUE): ?><div><dt><?= $l['situacao_chave'] === 'lida' ? 'Lida em' : 'Entregue em' ?></dt><dd><?= date('d/m/Y H:i:s', (int) strtotime((string) $l['atualizado_em'])) ?></dd></div><?php endif; ?>
                <?php if ($l['erro_texto'] !== null): ?><div><dt>Por que não saiu</dt><dd><?= $e($l['erro_texto']) ?></dd></div><?php endif; ?>
                <?php if ($l['situacao_chave'] === 'incerta'): ?><div><dt>O que aconteceu</dt><dd>O servidor não respondeu. A mensagem pode ter chegado.</dd></div><?php endif; ?></dl></details>
        <?php endforeach; ?></div>
    <?php require dirname(__DIR__) . '/_paginacao.php'; ?><?php endif; ?></section>
<p class="texto-suave">O texto das mensagens e os códigos não são guardados aqui. O telefone some depois de <?= EnvioMensagemRepository::DIAS_TELEFONE ?> dias. Pelo QR Code o sistema sabe que a mensagem saiu, mas não se foi entregue. O custo de cada mensagem oficial usa o preço cadastrado em <a href="<?= $u ?>?aba=precos">Preços</a>.</p>
