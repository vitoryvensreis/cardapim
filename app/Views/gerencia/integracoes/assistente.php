<?php
/** Assistente de IA (MCP). Espera: $endereco, $conexoes, $alteracoes, $titulos (ferramenta => titulo), $base, $csrf. */
use Cardapim\Core\Icon;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$data = static fn (?string $v): string => $v ? date('d/m/Y H:i', (int) strtotime($v)) : 'ainda não usou';
$exemplos = [
    ['chart-column', 'Quanto vendi esta semana e quais foram os produtos mais vendidos?'],
    ['package', 'O que está acabando no estoque?'],
    ['utensils', 'Cadastre estes 10 produtos na categoria Bebidas, com estes preços.'],
    ['shopping-bag', 'Aumente 8% o preço dos lanches e publique no iFood.'],
];
?>
<div class="painel-page integracao-page">
    <?php
    $topo = ['assistente', 'sparkles', 'Assistente de IA', 'Converse com a sua IA e ela consulta e cuida da loja para você.'];
    $topoEtiqueta = $conexoes === [] ? '<span class="etiqueta etiqueta-neutra">' . Icon::svg('power') . 'Não conectado</span>' : '<span class="etiqueta etiqueta-ok">' . Icon::svg('circle-check') . 'Conectado</span>';
    require __DIR__ . '/_topo.php';
    ?>

    <?php if ($conexoes !== []): ?>
        <section class="bloco" aria-labelledby="titulo-conexoes">
            <div class="bloco-cabecalho"><h2 id="titulo-conexoes">IAs conectadas</h2></div>
            <ul class="assistente-lista">
                <?php foreach ($conexoes as $c): ?>
                    <li>
                        <div class="integracao-conta-nome">
                            <strong><?= $e((string) $c['aplicativo']) ?></strong>
                            <small><?= (int) $c['pode_alterar'] === 1 ? 'Consulta e altera' : 'Só consulta' ?> · Conectado por <?= $e($c['nome'] . ' ' . $c['sobrenome']) ?></small>
                            <small>Último uso: <?= $e($data($c['ultimo_uso_em'])) ?></small>
                        </div>
                        <form method="post" action="<?= $e($base . '/integracoes/assistente/' . (int) $c['id'] . '/desconectar') ?>" data-confirm="A IA perde o acesso à loja na hora. Para usar de novo, é só conectar outra vez." data-confirm-titulo="Desconectar <?= $e((string) $c['aplicativo']) ?>?" data-confirm-acao="Desconectar">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button class="btn btn-outline btn-sm" type="submit"><?= Icon::svg('unplug', 'icon-sm') ?>Desconectar</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <section class="bloco" aria-labelledby="titulo-como">
        <div class="bloco-cabecalho"><h2 id="titulo-como"><?= $conexoes === [] ? 'Como conectar' : 'Conectar outra IA' ?></h2></div>
        <ol class="passos-2fa">
            <li><strong>Copie o endereço da loja</strong>
                <div class="copiar-linha assistente-endereco">
                    <code><?= $e($endereco) ?></code>
                    <button class="link-acao" type="button" data-copiar="<?= $e($endereco) ?>"><?= Icon::svg('copy', 'icon-sm') ?>Copiar</button>
                </div>
            </li>
            <li><strong>Abra a sua IA</strong> e adicione um conector personalizado com esse endereço. Se ela pedir um nome, use <strong><?= marca_html() ?></strong>.</li>
            <li><strong>Entre com a sua conta de gerente</strong> na tela do <?= marca_html() ?> que abrir e toque em <strong>Permitir</strong>.</li>
        </ol>
        <details class="integracao-mais">
            <summary>Onde fica em cada IA<?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
            <dl class="assistente-onde">
                <div><dt>Claude</dt><dd>Configurações &gt; Conectores &gt; Adicionar conector personalizado.</dd></div>
                <div><dt>ChatGPT</dt><dd>Configurações &gt; Conectores (ou Apps). Pode ser preciso ligar o modo desenvolvedor, e depende do seu plano.</dd></div>
                <div><dt>Outras IAs</dt><dd>Procure por "servidor MCP" ou "conector personalizado". Se a tela disser que o aplicativo não está liberado, chame o suporte.</dd></div>
            </dl>
        </details>
    </section>

    <section class="bloco" aria-labelledby="titulo-exemplos">
        <div class="bloco-cabecalho"><h2 id="titulo-exemplos">O que você pode pedir</h2></div>
        <ul class="assistente-exemplos">
            <?php foreach ($exemplos as [$icone, $texto]): ?><li><?= Icon::svg($icone) ?><span><?= $e($texto) ?></span></li><?php endforeach; ?>
        </ul>
    </section>

    <section class="bloco" aria-labelledby="titulo-seguranca">
        <div class="bloco-cabecalho"><h2 id="titulo-seguranca">Como a loja fica protegida</h2></div>
        <ul class="assistente-regras">
            <li><?= Icon::svg('lock', 'icon-sm') ?><span>A IA só enxerga esta loja e nunca vê a sua senha.</span></li>
            <li><?= Icon::svg('list-checks', 'icon-sm') ?><span>Antes de cancelar, excluir, mudar preço ou mexer no caixa, ela recebe uma prévia para mostrar a você.</span></li>
            <li><?= Icon::svg('shield-check', 'icon-sm') ?><span>Senhas, chaves, certificado e assinatura ficam só no painel.</span></li>
            <li><?= Icon::svg('circle-exclamation-point', 'icon-sm') ?><span>A empresa da IA recebe os dados que você consultar. Se escolher "sempre permitir" na IA, ela pode confirmar mudanças sem perguntar.</span></li>
        </ul>
    </section>

    <?php if ($alteracoes !== []): ?>
        <section class="bloco" aria-labelledby="titulo-alteracoes">
            <div class="bloco-cabecalho"><h2 id="titulo-alteracoes">O que a IA mudou</h2></div>
            <ul class="assistente-historico">
                <?php foreach ($alteracoes as $a): ?>
                    <li>
                        <?= Icon::svg((int) $a['ok'] === 1 ? 'circle-check' : 'circle-x', 'icon-sm ' . ((int) $a['ok'] === 1 ? 'is-ok' : 'is-erro')) ?>
                        <div><strong><?= $e($titulos[$a['ferramenta']] ?? (string) $a['ferramenta']) ?><?= (int) $a['ok'] === 1 ? '' : ' (não foi feito)' ?></strong>
                            <p><?= $e((string) $a['resumo']) ?></p>
                            <small><?= $e($data($a['criado_em']) . ' · ' . $a['aplicativo']) ?></small></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</div>
