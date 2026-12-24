<?php
/** Ficha do influenciador. Espera: $c, $parcerias, $saldo, $vendas, $saques, $csrf. */
use Cardapim\Core\Icon;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Saques;
use Cardapim\Shared\Numero;
use Cardapim\Shared\Seguranca\Cripto;
use Cardapim\Shared\Validation\Documento;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$r = static fn (int $x): string => Numero::reais(($x < 0 ? '-' : '') . Desconto::dec(abs($x)));
$u = '/painel/influenciadores';
$aqui = $u . '/pessoas/' . (int) $c['id'];
$token = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
$status = ['pendente' => 'Em análise', 'aprovado' => 'Aprovado', 'recusado' => 'Recusado', 'bloqueado' => 'Bloqueado'][$c['status']];
$dados = ['Usuário' => '@' . $c['usuario'], 'E-mail' => $c['email'] . ($c['email_confirmado_em'] === null ? ' (não confirmado)' : ''), 'CPF' => Documento::formatarCpf(Cripto::decifrar((string) $c['cpf_cifrado'])), 'Nascimento' => date('d/m/Y', (int) strtotime((string) $c['nascimento'])),
    'WhatsApp' => Documento::formatarTelefone((string) $c['whatsapp']), 'Onde divulga' => (string) $c['rede'], 'Empresa' => $c['cnpj'] !== null ? $c['razao_social'] . ' · ' . Documento::formatarCnpj((string) $c['cnpj']) : 'Não informada',
    'Endereço' => $c['logradouro'] . ', ' . $c['numero'] . ($c['complemento'] !== null ? ', ' . $c['complemento'] : '') . ' · ' . $c['bairro'] . ' · ' . $c['cidade'] . '/' . $c['estado'] . ' · CEP ' . $c['cep'],
    'Chave Pix' => $c['pix_cifrada'] !== null ? Conta::PIX[$c['pix_tipo']] . ' ' . Conta::pixMascarada((string) $c['pix_cifrada']) : 'Não cadastrada', 'Último acesso' => $c['ultimo_acesso_em'] !== null ? date('d/m/Y H:i', (int) strtotime((string) $c['ultimo_acesso_em'])) : 'Nunca'];
?>
<div class="painel-page">
    <header class="painel-cabecalho"><div><p><a href="<?= $u ?>?aba=cadastros">Influenciadores</a></p><h1><?= $e((string) $c['nome']) ?></h1></div><span class="etiqueta <?= $c['status'] === 'aprovado' ? 'etiqueta-ok' : 'etiqueta-atencao' ?>"><?= $status ?></span></header>
    <section class="bloco"><dl class="influ-dados"><?php foreach ($dados as $k => $x): ?><div><dt><?= $k ?></dt><dd><?= $e((string) $x) ?></dd></div><?php endforeach; ?></dl></section>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('shield-check') ?>Decisão</h2><?php if ($c['status_motivo'] !== null): ?><p>Motivo: <?= $e((string) $c['status_motivo']) ?></p><?php endif; ?></div><div class="influ-acoes-parceria">
        <?php if ($c['status'] !== 'aprovado'): ?><form method="post" action="<?= $aqui ?>/aprovar"><?= $token ?><button class="btn btn-primary btn-sm" type="submit"><?= $c['status'] === 'bloqueado' ? 'Desbloquear' : 'Aprovar' ?></button></form><?php endif; ?>
        <?php if ($c['status'] === 'pendente' || $c['status'] === 'aprovado'): $acao = $c['status'] === 'pendente' ? 'recusar' : 'bloquear'; ?><form method="post" action="<?= $aqui . '/' . $acao ?>"><?= $token ?><label><span>Motivo (a pessoa vê)</span><input name="motivo" maxlength="200" required></label><button class="btn btn-outline btn-sm" type="submit"><?= ucfirst($acao) ?></button></form><?php endif; ?></div></section>
    <ul class="influ-numeros"><li class="is-forte"><span>Disponível</span><strong><?= $e($r($saldo['disponivel'])) ?></strong></li><li><span>Em saque</span><strong><?= $e($r($saldo['em_saque'])) ?></strong></li><li><span>Aguardando restaurantes</span><strong><?= $e($r($saldo['aguardando'])) ?></strong></li><li><span>Sem fatura</span><strong><?= $e($r($saldo['aberto'])) ?></strong></li><li><span>Já pago</span><strong><?= $e($r($saldo['pago'])) ?></strong></li></ul>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('users') ?>Parcerias</h2></div><?php if ($parcerias === []): ?><p class="influ-nota">Nenhuma parceria.</p><?php endif; ?><ul class="influ-lista"><?php foreach ($parcerias as $p): ?><li><span><strong><?= $e($p['restaurante'] . ' · ' . $p['codigo']) ?></strong><small><?= (int) $p['vendas'] ?> vendas, <?= $e(Numero::reais((string) $p['comissao'])) ?> de comissão</small></span><span class="influ-acoes"><span class="etiqueta etiqueta-neutra"><?= $e(Parcerias::STATUS[$p['status']]) ?></span><a class="btn btn-outline btn-sm" href="<?= $u ?>/parcerias/<?= (int) $p['id'] ?>">Abrir</a></span></li><?php endforeach; ?></ul></section>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('receipt-text') ?>Extrato</h2></div><?php $comRestaurante = true; require dirname(__DIR__, 2) . '/gerencia/influenciadores/_vendas.php'; ?></section>
    <?php if ($saques !== []): ?><section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('banknote') ?>Saques</h2></div><ul class="influ-lista"><?php foreach ($saques as $s): ?><li><span><strong><?= $e(Numero::reais((string) $s['valor'])) ?></strong><small><?= date('d/m/Y', (int) strtotime((string) $s['pedido_em'])) ?> <?= $e((string) ($s['codigo_pix'] ?? $s['motivo'] ?? '')) ?></small></span><span class="etiqueta etiqueta-neutra"><?= $e(Saques::STATUS[$s['status']]) ?></span></li><?php endforeach; ?></ul></section><?php endif; ?>
    <section class="bloco"><div class="bloco-cabecalho"><h2><?= Icon::svg('pencil') ?>Corrigir cadastro</h2><p>E-mail novo precisa ser confirmado de novo pela pessoa.</p></div><form class="influ-campo" method="post" action="<?= $aqui ?>/corrigir"><?= $token ?><label><span>Nome completo</span><input name="nome" value="<?= $e((string) $c['nome']) ?>" maxlength="120" required></label><label><span>E-mail</span><input type="email" name="email" value="<?= $e((string) $c['email']) ?>" maxlength="190" required></label><label><span>Sua senha</span><input type="password" name="senha_adm" autocomplete="current-password" required></label><button class="btn btn-outline btn-sm" type="submit">Salvar</button></form></section>
</div>
