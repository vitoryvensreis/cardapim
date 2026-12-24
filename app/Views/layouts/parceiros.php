<?php
/**
 * Layout do site dos parceiros (influenciadores). Mesma identidade da home e das telas de acesso: body.page-auth traz as
 * cores, o cabecalho e os campos (css/auth.css); css/parceiros.css acrescenta so o que e deste site.
 * Espera: $content, $b (prefixo), $pagina, $conta (ou null), $csrf, $flash.
 */
use Cardapim\Core\AssetUrl;
use Cardapim\Core\Icon;
use Cardapim\Services\Configuracoes;

$escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$logoColorida = Configuracoes::logoOuPadrao('logo_colorida');
$logoBranca = Configuracoes::logoOuPadrao('logo_branca');
$favicon = Configuracoes::logoOuPadrao('icone');
$title = $escape((string) $pageTitle);
$description = $escape((string) ($pageDescription ?? 'Programa de parceiros do ' . marca() . '.'));
$styles = ['css/pages.css', 'css/auth.css', 'css/parceiros.css'];
$scripts = [...($pagina === 'inicio' ? ['vendor/qrcode-generator/qrcode.js'] : []), 'js/forms.js', 'js/influenciadores.js'];
$site = AssetUrl::base();
$raiz = $b === '' ? '/' : $b;
$menu = $conta !== null
    ? [['/inicio', 'Início', 'layout-dashboard', 'inicio'], ['/restaurantes', 'Restaurantes', 'store', 'restaurantes'], ['/financeiro', 'Financeiro', 'wallet', 'financeiro'], ['/conta', 'Minha conta', 'circle-user', 'conta']]
    : [];
?>
<!doctype html>
<html lang="pt-BR">
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body class="page-public page-auth page-parceiros<?= $conta !== null ? ' is-logado' : '' ?>">
    <a class="skip-link" href="#conteudo">Pular para o conteúdo</a>
    <header class="site-header site-header--light" data-site-header>
        <div class="shell navbar">
            <a class="brand" href="<?= $escape($conta !== null ? $b . '/inicio' : $raiz) ?>" aria-label="<?= marca_html() ?> Parceiros, início">
                <img src="<?= $escape($logoColorida) ?>" width="156" height="50" alt="<?= marca_html() ?>"><span class="pc-selo">Parceiros</span>
            </a>
            <?php if ($conta === null): ?>
                <nav class="nav-links" id="main-navigation" aria-label="Navegação principal">
                    <a href="<?= $escape($raiz) ?>#como-funciona">Como funciona</a>
                    <a href="<?= $escape($raiz) ?>#quanto-ganha">Quanto você ganha</a>
                    <a href="<?= $escape($raiz) ?>#duvidas">Dúvidas</a>
                    <a class="nav-links-mobile-only" href="<?= $escape($b) ?>/entrar">Entrar <?= Icon::svg('log-in') ?></a>
                </nav>
                <div class="nav-actions">
                    <a class="nav-login" href="<?= $escape($b) ?>/entrar"<?= $pagina === 'entrar' ? ' aria-current="page"' : '' ?>><?= Icon::svg('log-in', 'icon-sm') ?>Entrar</a>
                    <a class="btn btn-primary btn-sm nav-signup" href="<?= $escape($b) ?>/cadastro"<?= $pagina === 'cadastro' ? ' aria-current="page"' : '' ?>>Quero ser parceiro</a>
                    <button class="menu-toggle" type="button" aria-label="Abrir menu" aria-controls="main-navigation" aria-expanded="false" data-menu-toggle><?= Icon::svg('menu', 'icon-open') ?><?= Icon::svg('x', 'icon-close') ?></button>
                </div>
            <?php else: ?>
                <nav class="pc-menu" aria-label="Menu do parceiro">
                    <?php foreach ($menu as [$url, $rotulo, $icone, $chave]): ?><a href="<?= $escape($b . $url) ?>"<?= $pagina === $chave ? ' aria-current="page"' : '' ?>><?= Icon::svg($icone, 'icon-sm') ?><span><?= $rotulo ?></span></a><?php endforeach; ?>
                </nav>
                <form class="pc-sair" method="post" action="<?= $escape($b) ?>/sair"><input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>"><button class="nav-login" type="submit"><?= Icon::svg('log-out', 'icon-sm') ?>Sair</button></form>
            <?php endif; ?>
        </div>
    </header>
    <main id="conteudo" class="public-main">
        <?php if ($flash !== null && (string) $flash['mensagem'] !== ''): ?>
            <div class="shell"><div class="notice notice-<?= $flash['ok'] ? 'success' : 'warning' ?> pc-aviso" role="<?= $flash['ok'] ? 'status' : 'alert' ?>"><?= Icon::svg($flash['ok'] ? 'circle-check' : 'circle-x') ?><div><strong><?= $escape((string) $flash['mensagem']) ?></strong></div></div></div>
        <?php endif; ?>
        <?= $content ?>
    </main>
    <footer class="pc-rodape">
        <div class="shell">
            <img src="<?= $escape($logoBranca) ?>" width="132" height="42" alt="<?= marca_html() ?>">
            <nav aria-label="Links do rodapé">
                <a href="<?= $escape($b) ?>/termos">Termos do programa</a>
                <a href="<?= $escape($site) ?>/privacidade">Privacidade</a>
                <a href="<?= $escape($site) ?>/">Para restaurantes</a>
                <button type="button" data-consentimento-abrir>Cookies</button>
            </nav>
            <p>© <?= date('Y') ?> <?= marca_html() ?> · Escotilha Produtora · CNPJ 64.069.224/0001-32</p>
        </div>
    </footer>
<?php require __DIR__ . '/../partials/consentimento.php'; ?>
</body>
</html>
