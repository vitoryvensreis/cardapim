<?php
/**
 * Layout das telas de acesso: login, cadastro, recuperar senha, senha nova e verificacao em duas etapas.
 * Mesmo cabecalho e identidade da home (css/auth.css, isolada em body.page-auth): fundo laranja com ondas,
 * cartao creme com borda carvao e titulos em Novecento. O painel e as demais paginas publicas nao mudam
 * (legais, 404 e catalogo continuam em layouts/public.php).
 * @var string $content
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Configuracoes;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$logoColorida = Configuracoes::logoOuPadrao('logo_colorida');
$logoBranca = Configuracoes::logoOuPadrao('logo_branca');
$favicon = Configuracoes::logoOuPadrao('icone');
$textoRodape = Configuracoes::textoOuPadrao('texto_rodape', 'Menos complicação. Mais restaurante.');
$title = $escape((string) ($pageTitle ?? marca()));
$description = $escape((string) ($pageDescription ?? marca() . ', gestão de restaurantes.'));
$styles = ['css/pages.css', ...($pageStyles ?? []), 'css/auth.css'];
$scripts = $pageScripts ?? [];
$caminhoAtual = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$atual = static fn (string $caminho): string => $caminhoAtual === $caminho ? ' aria-current="page"' : '';
?>
<!doctype html>
<html lang="pt-BR">
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body class="page-public page-auth">
    <a class="skip-link" href="#conteudo">Pular para o conteúdo</a>
    <header class="site-header site-header--light" data-site-header>
        <div class="shell navbar">
            <a class="brand" href="/" aria-label="<?= marca_html() ?>, voltar ao início">
                <img src="<?= $escape($logoColorida) ?>" width="156" height="50" alt="<?= marca_html() ?>">
            </a>
            <nav class="nav-links" id="main-navigation" aria-label="Navegação principal">
                <a href="/#recursos">Recursos</a>
                <a href="/#como-funciona">Como funciona</a>
                <a href="/#planos">Planos</a>
                <a href="/catalogo">Restaurantes</a>
                <a class="nav-links-mobile-only" href="/login"<?= $atual('/login') ?>>Entrar <?= Icon::svg('log-in') ?></a>
            </nav>
            <div class="nav-actions">
                <a class="nav-login" href="/login"<?= $atual('/login') ?>><?= Icon::svg('log-in', 'icon-sm') ?>Entrar</a>
                <a class="btn btn-primary btn-sm nav-signup" href="/cadastro"<?= $atual('/cadastro') ?>>Criar conta <?= Icon::svg('arrow-up-right', 'icon-move') ?></a>
                <button class="menu-toggle" type="button" aria-label="Abrir menu" aria-controls="main-navigation" aria-expanded="false" data-menu-toggle>
                    <?= Icon::svg('menu', 'icon-open') ?><?= Icon::svg('x', 'icon-close') ?>
                </button>
            </div>
        </div>
    </header>
    <main id="conteudo" class="public-main"><?= $content ?></main>
<?php require __DIR__ . '/../partials/footer.php'; ?>
<?php require __DIR__ . '/../partials/consentimento.php'; ?>
</body>
</html>
