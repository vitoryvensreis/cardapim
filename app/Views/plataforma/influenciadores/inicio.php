<?php
/** Programa de influenciadores (adm): resumo, cadastros, restaurantes, parcerias, vendas, faturas e regras. Espera: $aba e os dados dela. */
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\Html\Campo;
use Cardapim\Shared\Numero;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$r = static fn (int $c): string => Numero::reais(($c < 0 ? '-' : '') . Desconto::dec(abs($c)));
$u = '/painel/influenciadores';
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$senha = '<label><span>Sua senha</span><input type="password" name="senha_adm" autocomplete="current-password" required></label>';
$situacoes = ['pendente' => ['Em análise', 'etiqueta-atencao'], 'aprovado' => ['Aprovado', 'etiqueta-ok'], 'recusado' => ['Recusado', 'etiqueta-neutra'], 'bloqueado' => ['Bloqueado', 'etiqueta-neutra']];
$vazio = static fn (string $t): string => '<div class="lista-vazia">' . Icon::svg('inbox') . '<strong>' . $e($t) . '</strong></div>';
$filtro = static fn (string $aba, string $campos): string => '<form method="get" class="influ-campo"><input type="hidden" name="aba" value="' . $aba . '">' . $campos . '<button class="btn btn-outline btn-sm" type="submit">Buscar</button></form>';
?>
<div class="painel-page">
    <?php require __DIR__ . '/_topo.php'; ?>
    <?php if ($config['ligado'] !== true): ?><div class="notice notice-warning"><?= Icon::svg('power') ?><div><strong>O programa está desligado</strong><p>Nenhum cupom de influenciador vale agora. Ligue em <a href="<?= $u ?>?aba=regras">Regras</a>.</p></div></div><?php endif; ?>

    <?php if ($aba === 'resumo'): ?>
        <?php foreach ($divergencias as $d): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('triangle-exclamation-point') ?><div><strong>Confira as contas</strong><p><?= $e($d) ?></p></div></div><?php endforeach; ?>
        <?php foreach ($comErro as $f): ?><div class="notice notice-warning"><?= Icon::svg('receipt') ?><div><strong>Fatura de <?= $e((string) $f['restaurante']) ?>: <?= $e(Faturas::STATUS[$f['status']]) ?></strong><p><?= $e((string) $f['erro']) ?> <a href="<?= $u ?>?aba=faturas">Ver faturas</a></p></div></div><?php endforeach; ?>
        <ul class="influ-numeros">
            <li class="is-forte"><span>A repassar</span><strong><?= $e($r($resumo['a_repassar'])) ?></strong><small><?= $saques === 1 ? '1 saque esperando' : $saques . ' saques esperando' ?></small></li>
            <li><span>A receber dos restaurantes</span><strong><?= $e($r($resumo['a_receber'])) ?></strong></li>
            <li><span>Ainda sem fatura</span><strong><?= $e($r($resumo['a_faturar'])) ?></strong></li>
            <li><span>Já repassado</span><strong><?= $e($r($resumo['repassado'])) ?></strong></li>
            <li><span>Vendas com cupom</span><strong><?= $resumo['vendas'] ?></strong></li><li><span>Valor vendido</span><strong><?= $e($r($resumo['vendido'])) ?></strong></li>
            <li><span>Comissões</span><strong><?= $e($r($resumo['comissoes'])) ?></strong></li><li><span>Taxa do Deliveryzim</span><strong><?= $e($r($resumo['taxas'])) ?></strong></li>
        </ul>
        <?php if ($pendentes > 0): ?><div class="notice notice-info"><?= Icon::svg('user-plus') ?><div><strong><?= $pendentes === 1 ? '1 cadastro para analisar' : $pendentes . ' cadastros para analisar' ?></strong><p><a href="<?= $u ?>?aba=cadastros&amp;status=pendente">Ver cadastros</a></p></div></div><?php endif; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('scale') ?>Contestações</h2></div>
            <?php if ($contestacoes === []): ?><?= $vazio('Nenhuma contestação aberta') ?><?php else: ?><ul class="influ-lista"><?php foreach ($contestacoes as $l): ?><li><span><strong><?= $e((string) $l['restaurante']) ?> contesta <?= $e((string) $l['influenciador']) ?></strong><small><?= date('d/m/Y H:i', (int) strtotime((string) $l['criado_em'])) ?>, pedido <?= (int) $l['pedido_numero'] ?>, venda de <?= $e(Numero::reais((string) $l['venda'])) ?>, comissão de <?= $e(Numero::reais((string) $l['valor'])) ?></small><small>Motivo: <?= $e((string) $l['contestacao_motivo']) ?></small></span>
                <form method="post" action="<?= $u ?>/contestacoes/<?= (int) $l['id'] ?>" class="influ-acoes"><?= $token ?><button class="btn btn-primary btn-sm" name="decisao" value="aceitar">Anular comissão</button><button class="btn btn-outline btn-sm" name="decisao" value="recusar">Manter comissão</button></form></li><?php endforeach; ?></ul><?php endif; ?></section>
        <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('download') ?>Planilhas para o contador</h2></div><div class="influ-acoes"><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar/vendas?mes=<?= $e($mes) ?>">Vendas do mês</a><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar/faturas">Faturas</a><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar/repasses">Repasses</a></div></section>

    <?php elseif ($aba === 'cadastros'): ?>
        <section class="bloco"><?= $filtro('cadastros', '<label><span>Nome, usuário, e-mail ou CPF</span><input type="search" name="busca" value="' . $e($busca) . '"></label>') ?>
            <?php if ($lista === []): ?><?= $vazio('Nenhum influenciador encontrado') ?><?php else: ?><ul class="influ-lista"><?php foreach ($lista as $i): [$rotulo, $classe] = $situacoes[$i['status']]; ?><li><span><strong><?= $e((string) $i['nome']) ?></strong><small>@<?= $e((string) $i['usuario']) ?> · <?= $e((string) $i['rede']) ?> · <?= $e($i['cidade'] . '/' . $i['estado']) ?></small><small><?= (int) $i['parcerias'] ?> parcerias ativas · <?= $e(Numero::reais((string) $i['ganhos'])) ?> em comissões<?= $i['email_confirmado_em'] === null ? ' · e-mail não confirmado' : '' ?></small></span>
                <span class="influ-acoes"><span class="etiqueta <?= $classe ?>"><?= $rotulo ?></span><a class="btn btn-outline btn-sm" href="<?= $u ?>/pessoas/<?= (int) $i['id'] ?>">Abrir</a></span></li><?php endforeach; ?></ul><?php endif; ?></section>

    <?php elseif ($aba === 'restaurantes'): ?>
        <div class="notice notice-info"><?= Icon::svg('info') ?><div><strong><?= $config['todas'] ? 'Liberado para todos os restaurantes' : 'Liberado só para quem você escolher' ?></strong><p>Mude a regra geral em <a href="<?= $u ?>?aba=regras">Regras</a>. Aqui você libera ou bloqueia um por um.</p></div></div>
        <section class="bloco"><?= $filtro('restaurantes', '<label><span>Nome do restaurante</span><input type="search" name="busca" value="' . $e($busca) . '"></label>') ?>
            <ul class="influ-lista"><?php foreach ($lista as $x): $lib = $programa->liberado((string) $x['liberacao']); ?><li><span><strong><?= $e((string) $x['nome']) ?></strong><small><?= $lib ? ((int) $x['ativo'] === 1 ? 'Participando · ' . (int) $x['parcerias'] . ' parcerias · ' . $e(Numero::reais((string) $x['comissoes'])) . ' em comissões' : 'Liberado, ainda não ligou') : 'Não liberado' ?></small></span>
                <span class="influ-acoes"><form class="influ-campo" method="post" action="<?= $u ?>/restaurantes/<?= (int) $x['id'] ?>/liberacao"><?= $token ?><input type="hidden" name="volta" value="lista"><label><span class="sr-only">Liberação de <?= $e((string) $x['nome']) ?></span><select name="liberacao"><?php foreach (['padrao' => 'Regra geral', 'liberado' => 'Liberado', 'bloqueado' => 'Bloqueado'] as $k => $t): ?><option value="<?= $k ?>"<?= $x['liberacao'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></label><button class="btn btn-outline btn-sm" type="submit">Salvar</button></form><a class="btn btn-outline btn-sm" href="<?= $u ?>/restaurantes/<?= (int) $x['id'] ?>">Abrir</a></span></li><?php endforeach; ?></ul></section>

    <?php elseif ($aba === 'parcerias'): ?>
        <section class="bloco"><?php if ($lista === []): ?><?= $vazio('Nenhuma parceria ainda') ?><?php else: ?><ul class="influ-lista"><?php foreach ($lista as $p): ?><li><span><strong><?= $e($p['influenciador'] . ' · ' . $p['restaurante']) ?></strong><small>Cupom <?= $e((string) $p['codigo']) ?> · <?= $e(Programa::resumoOferta($p)) ?></small><small><?= (int) $p['vendas'] ?> vendas · <?= $e(Numero::reais((string) $p['comissao'])) ?> em comissões · <?= (int) $p['cancelados'] ?> cancelados</small><?php if ($p['alerta'] !== null): ?><small class="influ-alerta"><?= Icon::svg('triangle-exclamation-point', 'icon-sm') ?><?= $e((string) $p['alerta']) ?></small><?php endif; ?></span>
            <span class="influ-acoes"><span class="etiqueta <?= $p['status'] === 'ativa' ? 'etiqueta-ok' : 'etiqueta-neutra' ?>"><?= $e(Parcerias::STATUS[$p['status']]) ?></span><a class="btn btn-outline btn-sm" href="<?= $u ?>/parcerias/<?= (int) $p['id'] ?>">Abrir</a></span></li><?php endforeach; ?></ul><?php endif; ?></section>

    <?php elseif ($aba === 'vendas'): $vendas = $lista; $comRestaurante = true; ?>
        <section class="bloco"><div class="bloco-cabecalho"><h2>Vendas de <?= $e(Faturas::mes($mes)) ?></h2><a class="btn btn-outline btn-sm" href="<?= $u ?>/exportar/vendas?mes=<?= $e($mes) ?>"><?= Icon::svg('download', 'icon-sm') ?>Planilha</a></div><?= $filtro('vendas', '<label><span>Mês</span><input type="month" name="mes" value="' . $e($mes) . '" max="' . date('Y-m') . '"></label>') ?><?php require dirname(__DIR__, 2) . '/gerencia/influenciadores/_vendas.php'; ?></section>

    <?php elseif ($aba === 'faturas'): ?>
        <section class="bloco"><?php if ($lista === []): ?><?= $vazio('Nenhuma fatura ainda. O mês fecha sozinho no dia 1.') ?><?php else: ?><ul class="influ-lista"><?php foreach ($lista as $f): require __DIR__ . '/_fatura.php'; endforeach; ?></ul><?php endif; ?></section>

    <?php else: $v = static function (string $k) use ($enviado, $config): string { if ($enviado !== []) { return is_string($enviado[$k] ?? null) ? $enviado[$k] : ''; } $x = $config[$k]; return is_bool($x) ? ($x ? '1' : '') : ($k === 'saque_minimo' ? Numero::dinheiroCampo($x) : (is_int($x) ? (string) $x : (rtrim(rtrim(str_replace('.', ',', (string) $x), '0'), ',') ?: '0'))); }; ?>
        <form class="bloco" method="post" action="<?= $u ?>/regras" novalidate><?= $token ?>
            <?php if ($erroGeral !== null): ?><div class="notice notice-warning" role="alert"><?= Icon::svg('circle-x') ?><div><strong><?= $e($erroGeral) ?></strong></div></div><?php endif; ?>
            <?= Campo::alternador('ligado', 'Programa ligado', 'Desligar para todos os cupons de influenciadores na hora. Nada é apagado.', $v('ligado') === '1') ?>
            <?= Campo::alternador('todas', 'Liberar para todos os restaurantes', 'Desligado: só participa quem você liberar na aba Restaurantes.', $v('todas') === '1') ?>
            <div class="form-grade">
                <?php foreach (['taxa' => ['Taxa do Deliveryzim por venda (%)', '0 = sem taxa. Vale para as próximas vendas.'], 'saque_minimo' => ['Saque mínimo', ''], 'vencimento_dia' => ['Dia do vencimento da fatura', 'De 5 a 28.'], 'tolerancia_dias' => ['Dias de tolerância', 'Depois disso, só o programa para no restaurante.'], 'desconto_max' => ['Desconto máximo (%)', 'Limite para as ofertas dos restaurantes.'], 'comissao_max' => ['Comissão máxima (%)', 'Limite para as ofertas dos restaurantes.']] as $k => [$rotulo, $dica]): ?>
                    <?= Campo::texto(['nome' => $k, 'rotulo' => $rotulo, 'valor' => $v($k), 'erro' => $erros[$k] ?? null, 'dica' => $dica, 'attrs' => ['inputmode' => 'decimal', 'maxlength' => 12] + ($k === 'saque_minimo' ? ['data-mask' => 'money'] : [])]) ?>
                <?php endforeach; ?>
            </div>
            <p class="influ-nota"><?php $tp = $programa->tarifa('pix', 10000); $tb = $programa->tarifa('boleto', 10000); ?>Tarifa do Asaas em uma fatura de R$ 100,00: <?= $tp === null ? 'ainda não consultada. Confira se o Asaas da plataforma está conectado.' : 'Pix ' . $e($r($tp)) . ', boleto ' . $e($r((int) $tb)) . '.' ?></p>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit">Salvar regras</button></div>
        </form>
    <?php endif; ?>
</div>
