<?php
/** Titulo e abas do programa no painel do adm. Espera: $aba, $e. */
use Cardapim\Controllers\Plataforma\InfluenciadoresController;
use Cardapim\Services\Influenciadores\Programa;
?>
<header class="painel-cabecalho"><div><h1>Influenciadores</h1><p>Site dos parceiros: <a href="<?= $e(Programa::url()) ?>" target="_blank" rel="noopener"><?= $e((string) preg_replace('~\Ahttps?://~', '', Programa::url())) ?></a></p></div></header>
<nav class="influ-abas" aria-label="Áreas do programa"><?php foreach (InfluenciadoresController::ABAS as $k => $rotulo): ?><a href="/painel/influenciadores?aba=<?= $k ?>"<?= $aba === $k ? ' aria-current="page"' : '' ?>><?= $rotulo ?></a><?php endforeach; ?></nav>
