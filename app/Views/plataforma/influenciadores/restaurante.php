<?php
/** Programa de um restaurante no painel do adm. Espera: $rest, $p (programa), $parcerias, $faturas, $config, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Shared\Numero;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$u = '/painel/influenciadores';
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$senha = '<label><span>Sua senha</span><input type="password" name="senha_adm" autocomplete="current-password" required></label>';
$situacao = !$p['liberado'] ? 'Não liberado' : ((int) $p['ativo'] !== 1 ? 'Liberado, ainda não ligou' : ($p['fatura_atrasada'] !== null ? ($p['fatura_atrasada']['status'] === 'estornada' ? 'Parado por fatura estornada' : 'Parado por fatura vencida') : 'Funcionando'));
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><p><a href="<?= $u ?>?aba=restaurantes">Restaurantes</a></p><h1><?= $e((string) $rest['nome']) ?></h1></div><span class="etiqueta <?= $p['funcionando'] ? 'etiqueta-ok' : 'etiqueta-atencao' ?>"><?= $situacao ?></span></header>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('power') ?>Liberação</h2><p>A regra geral hoje é: <?= $config['todas'] ? 'todos liberados' : 'só quem você escolher' ?>.</p></div>
        <form class="influ-campo" method="post" action="<?= $u ?>/restaurantes/<?= (int) $rest['id'] ?>/liberacao"><?= $token ?><label><span>Este restaurante</span><select name="liberacao"><?php foreach (['padrao' => 'Segue a regra geral', 'liberado' => 'Liberado', 'bloqueado' => 'Bloqueado'] as $k => $t): ?><option value="<?= $k ?>"<?= $p['liberacao'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></label><button class="btn btn-primary btn-sm" type="submit">Salvar</button></form>
        <p class="influ-nota">Oferta: <?= $e(Programa::resumoOferta($p)) ?>. Fatura por <?= $e(Programa::FORMAS[$p['forma_cobranca']]) ?>.<?= $p['termos_em'] !== null ? ' Termos aceitos em ' . date('d/m/Y H:i', (int) strtotime((string) $p['termos_em'])) . '.' : '' ?><?= empty($rest['cnpj']) ? ' Sem CNPJ cadastrado: a fatura não pode ser gerada.' : '' ?></p></section>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('users') ?>Parcerias</h2></div><?php if ($parcerias === []): ?><p class="influ-nota">Nenhuma parceria.</p><?php endif; ?><ul class="influ-lista"><?php foreach ($parcerias as $x): ?><li><span><strong><?= $e($x['influenciador'] . ' · ' . $x['codigo']) ?></strong><small><?= (int) $x['vendas'] ?> vendas, <?= $e(Numero::reais((string) $x['comissao'])) ?> de comissão</small></span><span class="influ-acoes"><span class="etiqueta etiqueta-neutra"><?= $e(Parcerias::STATUS[$x['status']]) ?></span><a class="btn btn-outline btn-sm" href="<?= $u ?>/parcerias/<?= (int) $x['id'] ?>">Abrir</a></span></li><?php endforeach; ?></ul></section>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('receipt') ?>Faturas</h2></div><?php if ($faturas === []): ?><p class="influ-nota">Nenhuma fatura.</p><?php endif; ?><ul class="influ-lista"><?php foreach ($faturas as $f): require __DIR__ . '/_fatura.php'; endforeach; ?></ul></section>
</div>
