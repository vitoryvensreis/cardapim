<?php
/**
 * Tela de autorizacao do Assistente de IA: aberta a partir da IA, fora do painel. Sem menu, sem links de saida e
 * sem scripts de terceiros (marketing), porque aqui o gerente libera o acesso da loja.
 * @var string $content
 */
use Cardapim\Core\AssetUrl;
use Cardapim\Services\Configuracoes;

$escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#651424">
<meta name="robots" content="noindex, nofollow">
<meta name="description" content="<?= $escape((string) $pageDescription) ?>">
<title><?= $escape((string) $pageTitle) ?></title>
<link rel="icon" href="<?= $escape(Configuracoes::logoOuPadrao('icone')) ?>">
<link rel="stylesheet" href="<?= AssetUrl::asset('css/core.css') ?>">
<link rel="stylesheet" href="<?= AssetUrl::asset('css/mcp.css') ?>">
</head>
<body class="page-mcp">
    <main class="mcp-cartao">
        <img class="mcp-logo" src="<?= $escape(Configuracoes::logoOuPadrao('logo_colorida')) ?>" width="156" height="50" alt="<?= marca_html() ?>">
<?= $content ?>
    </main>
</body>
</html>
