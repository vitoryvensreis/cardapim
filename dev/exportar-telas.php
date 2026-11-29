<?php

declare(strict_types=1);

/*
 * Exporta todas as telas do Cardapim como HTML estatico (dados ficticios do banco de CI) para trabalhar o layout.
 * Uso (so no CI do branch layout/exportar-telas, com o servidor rodando com EXPORTAR_TELAS=1):
 *   php dev/exportar-telas.php http://127.0.0.1:18080 restaurante-modelo-cardapim /tmp/cardapim-layout
 * Resultado: uma pasta por view (index.html + estilo.css), _comum/ com CSS, JS, icones e imagens, INICIO.html.
 */

[$script, $base, $slug, $saida] = $argv + [null, null, null, null];
if ($base === null || $slug === null || $saida === null) {
    fwrite(STDERR, "Uso: php dev/exportar-telas.php <base> <slug> <pasta>\n");
    exit(1);
}
$base = rtrim($base, '/');
$raiz = dirname(__DIR__);
require $raiz . '/bootstrap/app.php';

/* ---------- Banco de CI: senhas conhecidas, sem 2FA, sem bloqueio de tentativas ---------- */
$db = \Cardapim\Core\Database::connect();
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    fwrite(STDERR, "Recusado: so roda no banco cardapim_ci.\n");
    exit(1);
}
$senha = 'Senha#CI2026';
$db->prepare("UPDATE `user` SET senha_hash = ?, dois_fatores = 'desativado', ativo = 1 WHERE usuario IN ('ci_gerente','ci_caixa','ci_garcom','ci_motoqueiro','ci_master')")
    ->execute([password_hash($senha, PASSWORD_DEFAULT)]);
$limpar = static function () use ($raiz): void {
    foreach (glob($raiz . '/storage/cache/rate-limit/*') ?: [] as $f) {
        @unlink($f);
    }
};

/* ---------- HTTP ---------- */
$http = static function (string $metodo, string $url, string $jar, array $campos = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => ['Accept: text/html'],
    ]);
    if ($metodo === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($campos));
    }
    $r = (string) curl_exec($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);
    $cab = substr($r, 0, (int) $info['header_size']);
    return ['codigo' => (int) $info['http_code'], 'tipo' => (string) ($info['content_type'] ?? ''), 'local' => (string) ($info['redirect_url'] ?? ''),
        'corpo' => substr($r, (int) $info['header_size']), 'cabecalho' => $cab];
};
$login = static function (string $usuario, string $jar) use ($http, $base, $senha, $limpar): bool {
    $limpar();
    @unlink($jar);
    $p = $http('GET', $base . '/login', $jar);
    if (preg_match('~name="_csrf" value="([^"]+)"~', $p['corpo'], $m) !== 1) {
        return false;
    }
    $r = $http('POST', $base . '/login', $jar, ['_csrf' => $m[1], 'identificacao' => $usuario, 'senha' => $senha]);
    return in_array($r['codigo'], [302, 303], true) && !str_contains($r['local'], '/login');
};

/* ---------- Rotas GET sem parametros (alem do slug), lidas dos arquivos de rotas ---------- */
$rotas = [];
foreach (glob($raiz . '/routes/*.php') as $arquivo) {
    if (str_contains($arquivo, 'api.php') || str_contains($arquivo, 'webhooks.php')) {
        continue;
    }
    $txt = (string) file_get_contents($arquivo);
    $vars = [];
    if (preg_match_all('~\$([a-z]+)\s*=\s*\'([^\']*)\'\s*;~', $txt, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $vars[$m[1]] = $m[2];
        }
    }
    if (preg_match_all('~->get\(\s*([^,]+?)\s*,~', $txt, $mm)) {
        foreach ($mm[1] as $expr) {
            $caminho = '';
            foreach (preg_split('~\s*\.\s*~', $expr) as $parte) {
                $parte = trim($parte);
                if (preg_match('~\A\$([a-z]+)\z~', $parte, $v)) {
                    $caminho .= $vars[$v[1]] ?? '';
                } elseif (preg_match('~\A\'([^\']*)\'\z~', $parte, $v)) {
                    $caminho .= $v[1];
                }
            }
            $caminho = str_replace('{slug}', $slug, $caminho);
            if ($caminho !== '' && !str_contains($caminho, '{') && !preg_match('~/(sair|logout)\b|robots|sitemap|manifesto|/pwa/sw|/midia/|/estado$|/situacao$|/fila$~', $caminho)) {
                $rotas[$caminho] = true;
            }
        }
    }
}
$rotas = array_keys($rotas);

/* ---------- Rastrear por perfil ---------- */
$perfis = [
    'publico' => [null, ['/', '/login', '/cadastro', '/recuperar-senha', '/catalogo', '/status', '/privacidade', '/termos-de-uso', '/cookies',
        '/exclusao-de-dados', '/tratamento-de-dados', '/pwa/offline', '/' . $slug, '/' . $slug . '/finalizar', '/pagina-que-nao-existe-' . bin2hex(random_bytes(3))]],
    'plataforma' => ['ci_master', ['/painel']],
    'gerente' => ['ci_gerente', ['/' . $slug . '/gerencia']],
    'caixa' => ['ci_caixa', ['/' . $slug . '/caixa', '/' . $slug . '/caixa/delivery', '/' . $slug . '/caixa/mesas']],
    'garcom' => ['ci_garcom', ['/' . $slug . '/garcom']],
    'entregador' => ['ci_motoqueiro', ['/' . $slug . '/entregas']],
];
$proibido = '~/(sair|logout)(/|$|\?)|/api/|/assets/|/midia/|/webhooks/|\.(csv|pdf|xml|txt|json|zip|png|jpe?g|svg|webp)(\?|$)|[?&](formato|exportar|download)=|/pwa/(sw|manifesto)|/imprimir/\d+$|/estado(\?|$)|/situacao(\?|$)|/fila(\?|$)|/motivos-ifood~';
$paginas = []; // view => dados
$visitadas = [];
$relatorio = [];
$tmpJar = sys_get_temp_dir() . '/exportar-telas';
@mkdir($tmpJar, 0700, true);

// Situacoes que deixam mais telas visiveis (banco de CI descartavel).
$idRest = (int) $db->query("SELECT id FROM restaurantes WHERE slug = " . $db->quote($slug))->fetchColumn();
try {
    $db->exec('INSERT INTO fiscal_visibilidade (id, visivel) VALUES (1, 1) ON DUPLICATE KEY UPDATE visivel = 1');
    $autor = (int) $db->query("SELECT id FROM `user` WHERE usuario = 'ci_master'")->fetchColumn();
    $db->prepare('INSERT INTO fiscal_liberacoes (id_restaurante, permitido, autor) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE permitido = 1')->execute([$idRest, $autor]);
} catch (Throwable $e) {
    $relatorio[] = 'Fiscal nao liberado: ' . $e->getMessage();
}
$q = $db->prepare('SELECT id FROM pedidos WHERE id_restaurante = ? ORDER BY id DESC LIMIT 4');
$q->execute([$idRest]);
foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $idPedido) {
    $perfis['publico'][1][] = '/' . $slug . '/pedido/' . $idPedido;
}
$perfis['plataforma'][1][] = '/painel/integracoes/aplicativos/ifood';
try {
    // Fiscal de produtos: exige o fiscal da loja habilitado com o CNPJ atual.
    $db->prepare("UPDATE restaurante_fiscal f JOIN restaurantes r ON r.id = f.id_restaurante SET f.habilitado = 1, f.cnpj = REGEXP_REPLACE(COALESCE(r.cnpj, ''), '[^0-9]', '') WHERE f.id_restaurante = ?")->execute([$idRest]);
} catch (Throwable $e) {
    $relatorio[] = 'Fiscal de produtos: ' . $e->getMessage();
}
try {
    foreach ($db->query('SELECT id, id_restaurante FROM suporte_chamados ORDER BY id DESC LIMIT 3')->fetchAll(PDO::FETCH_ASSOC) as $ch) {
        $perfis['plataforma'][1][] = '/painel/suporte/' . $ch['id'];
        if ((int) $ch['id_restaurante'] === $idRest) {
            $perfis['gerente'][1][] = '/' . $slug . '/gerencia/suporte/' . $ch['id'];
        }
    }
} catch (Throwable $e) {
    $relatorio[] = 'Suporte: ' . $e->getMessage();
}
// Abre comandas (mesa e balcao) pelo proprio sistema, para as telas de comanda e conta aparecerem.
$abrirComandas = static function (string $jar, string $area) use ($http, $base, $slug): void {
    $p = $http('GET', $base . '/' . $slug . '/' . $area, $jar);
    if ($area === 'caixa/mesas') {
        $p2 = $http('GET', $base . '/' . $slug . '/caixa', $jar);
        if (preg_match('~action="(/' . preg_quote($slug, '~') . '/caixa/abrir)".*?name="_csrf" value="([^"]+)"~s', $p2['corpo'], $m)) {
            $http('POST', $base . $m[1], $jar, ['_csrf' => $m[2], 'fundo' => '100,00', 'valor_inicial' => '100,00']);
        }
        $p = $http('GET', $base . '/' . $slug . '/' . $area, $jar);
    }
    if (preg_match_all('~action="(/[^"]+/mesas/\d+/(?:abrir|comandas))".*?name="_csrf" value="([^"]+)"~s', $p['corpo'], $mm, PREG_SET_ORDER)) {
        foreach (array_slice($mm, 0, 2) as $m) {
            $http('POST', $base . html_entity_decode($m[1]), $jar, ['_csrf' => $m[2], 'pessoas' => '2', 'nome' => 'Mesa exemplo']);
        }
    }
};

foreach ($perfis as $perfil => [$usuario, $inicio]) {
    $jar = $tmpJar . '/' . $perfil . '.txt';
    if ($usuario !== null && !$login($usuario, $jar)) {
        $relatorio[] = "Perfil $perfil: login FALHOU ($usuario)";
        continue;
    }
    if ($perfil === 'caixa') {
        $abrirComandas($jar, 'caixa/mesas');
    } elseif ($perfil === 'garcom') {
        $abrirComandas($jar, 'garcom');
    }
    $fila = $inicio;
    if ($usuario !== null) {
        foreach ($rotas as $r) {
            $fila[] = $r;
        }
    }
    $porModelo = [];
    $vistasPerfil = [];
    $limite = 900;
    while ($fila !== [] && $limite-- > 0) {
        $url = array_shift($fila);
        if (isset($vistasPerfil[$url]) || preg_match($proibido, $url)) {
            continue;
        }
        $vistasPerfil[$url] = true;
        // No maximo 2 paginas por "forma" de endereco (ids trocados por {n}).
        $modelo = preg_replace('~\d+~', '{n}', (string) parse_url($url, PHP_URL_PATH)) . (str_contains($url, '?') ? '?' : '');
        $porModelo[$modelo] = ($porModelo[$modelo] ?? 0) + 1;
        if ($porModelo[$modelo] > 2) {
            continue;
        }
        $r = $http('GET', $base . $url, $jar);
        if ($r['codigo'] === 401 || ($r['codigo'] >= 300 && $r['codigo'] < 400 && str_contains($r['local'], '/login'))) {
            continue;
        }
        if (!str_contains($r['tipo'], 'text/html')) {
            continue;
        }
        if (preg_match('~<meta name="cardapim-view" content="([^"]+)"~', $r['corpo'], $m)) {
            $view = html_entity_decode($m[1]);
            $tamanho = strlen($r['corpo']);
            // Fica a pagina mais completa de cada view (mais conteudo = mais estados visiveis).
            if (!isset($paginas[$view]) || $tamanho > $paginas[$view]['tamanho']) {
                $paginas[$view] = ['url' => $url, 'perfil' => $perfil, 'html' => $r['corpo'], 'tamanho' => $tamanho, 'codigo' => $r['codigo']];
            }
        }
        if (preg_match_all('~href="(/[^"#]*)"~', $r['corpo'], $links)) {
            foreach ($links[1] as $link) {
                $link = html_entity_decode($link);
                if (!isset($vistasPerfil[$link]) && !preg_match($proibido, $link)) {
                    $fila[] = $link;
                }
            }
        }
    }
    $relatorio[] = "Perfil $perfil: " . count($vistasPerfil) . ' enderecos visitados';
}

/* ---------- Montar o pacote ---------- */
$rmrf = static function (string $d) use (&$rmrf): void {
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? $rmrf("$d/$f") : unlink("$d/$f");
        }
    }
    rmdir($d);
};
$rmrf($saida);
mkdir($saida . '/_comum', 0755, true);
$copiar = static function (string $de, string $para) use (&$copiar): void {
    @mkdir($para, 0755, true);
    foreach (scandir($de) as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir("$de/$f") ? $copiar("$de/$f", "$para/$f") : copy("$de/$f", "$para/$f");
    }
};
$copiar($raiz . '/public/assets', $saida . '/_comum');

// CSS: caminhos absolutos /assets/... viram relativos dentro de _comum.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($saida . '/_comum', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'css') {
        continue;
    }
    $prof = substr_count(substr($f->getPath(), strlen($saida . '/_comum')), '/');
    $volta = str_repeat('../', $prof);
    $css = (string) file_get_contents($f->getPathname());
    $css = preg_replace('~url\(\s*(["\']?)/assets/~', 'url($1' . $volta, $css);
    file_put_contents($f->getPathname(), $css);
}

$sprite = (string) file_get_contents($raiz . '/public/assets/icons/lucide.svg');
preg_match_all('~<symbol\b[^>]*\bid="([^"]+)"[^>]*>.*?</symbol>~s', $sprite, $simbolos, PREG_SET_ORDER);
$porId = [];
foreach ($simbolos as $s) {
    $porId[$s[1]] = $s[0];
}

$pasta = static fn (string $view): string => str_replace('/', '__', $view);
$porUrl = [];
foreach ($paginas as $view => $p) {
    $porUrl[strtok($p['url'], '?')] = $pasta($view);
}
$midias = [];

ksort($paginas);
foreach ($paginas as $view => $p) {
    $dir = $saida . '/' . $pasta($view);
    mkdir($dir, 0755, true);
    $html = $p['html'];
    // Arquivos de CSS que a pagina usa (para listar no estilo.css).
    preg_match_all('~href="/assets/(css/[^"?]+)~', $html, $cssUsados);
    // Icones: o sprite vai dentro da pagina (funciona abrindo o arquivo direto, sem servidor).
    preg_match_all('~<use href="/assets/icons/lucide\.svg(?:\?[^"#]*)?#([a-z0-9-]+)"~', $html, $usados);
    $html = preg_replace('~<use href="/assets/icons/lucide\.svg(?:\?[^"#]*)?#~', '<use href="#', $html);
    $ids = array_unique(array_merge($usados[1], array_keys($porId))); // todos: o JS tambem cria icones
    $bloco = '<svg xmlns="http://www.w3.org/2000/svg" hidden aria-hidden="true">' . implode('', array_intersect_key($porId, array_flip($ids))) . '</svg>';
    $html = preg_replace('~<body([^>]*)>~i', '<body$1>' . $bloco, $html, 1);
    // Imagens enviadas (logo, fotos do cardapio): baixa uma vez para _comum/midia.
    if (preg_match_all('~(?:src|href|content)="(/midia/[^"]+)"~', $html, $mid)) {
        foreach (array_unique($mid[1]) as $m) {
            $limpo = strtok($m, '?');
            if (!isset($midias[$m])) {
                $arq = '_comum/midia/' . trim(preg_replace('~[^a-zA-Z0-9._-]+~', '-', substr($limpo, 7)), '-');
                $r = $http('GET', $base . html_entity_decode($m), $tmpJar . '/publico.txt');
                if ($r['codigo'] === 200) {
                    @mkdir($saida . '/_comum/midia', 0755, true);
                    $tipo = str_contains($r['tipo'], 'png') ? '.png' : (str_contains($r['tipo'], 'webp') ? '.webp' : (str_contains($r['tipo'], 'svg') ? '.svg' : '.jpg'));
                    $arq = preg_replace('~\.(png|jpe?g|webp|svg)$~', '', $arq) . $tipo;
                    file_put_contents($saida . '/' . $arq, $r['corpo']);
                    $midias[$m] = $arq;
                } else {
                    $midias[$m] = '';
                }
            }
            if ($midias[$m] !== '') {
                $html = str_replace('"' . $m . '"', '"../' . $midias[$m] . '"', $html);
            }
        }
    }
    // Assets: /assets/x?v=.. -> ../_comum/x
    $html = preg_replace('~(["\'(])/assets/([^"\'?)\s]+)(\?v=[a-z0-9]+)?~i', '$1../_comum/$2', $html);
    // Links internos: tela exportada -> pasta dela; o resto vira "#".
    $html = preg_replace_callback('~href="(/[^"]*)"~', static function (array $m) use ($porUrl): string {
        $caminho = strtok(html_entity_decode($m[1]), '?#');
        return isset($porUrl[$caminho]) ? 'href="../' . $porUrl[$caminho] . '/index.html"' : 'href="#"';
    }, $html);
    // Formularios nao enviam nada (e so layout).
    $html = preg_replace('~(<form\b[^>]*\baction=")[^"]*(")~i', '$1#$2', $html);
    // Service worker e tempo real nao funcionam fora do sistema: tira o registro do manifesto.
    $html = preg_replace('~<link rel="manifest"[^>]*>~i', '', $html);
    // CSS desta tela entra por ultimo (sobrescreve o comum).
    $html = preg_replace('~</head>~i', '<link rel="stylesheet" href="estilo.css">' . "\n</head>", $html, 1);
    file_put_contents($dir . '/index.html', $html);
    file_put_contents($dir . '/estilo.css', "/*\n * Tela: $view (app/Views/$view.php)\n * Endereco de origem: {$p['url']} (perfil: {$p['perfil']})\n *\n"
        . " * Coloque aqui o CSS SO desta tela. Ele carrega por ultimo e vence o comum.\n"
        . " * Visual compartilhado (cores, botoes, cards, menus, popups) fica em ../_comum/css/:\n"
        . implode('', array_map(static fn (string $c): string => ' *   - ../_comum/' . $c . "\n", array_unique($cssUsados[1])))
        . " */\n");
}

/* ---------- Indice e leia-me ---------- */
$todas = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/app/Views', FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = substr($f->getPathname(), strlen($raiz . '/app/Views/'), -4);
    if ($f->getExtension() === 'php' && !str_starts_with(basename($rel), '_') && !str_starts_with($rel, 'layouts/') && !str_starts_with($rel, 'partials/')) {
        $todas[] = $rel;
    }
}
sort($todas);
$faltam = array_values(array_diff($todas, array_keys($paginas)));
$grupos = [];
foreach ($paginas as $view => $p) {
    $grupos[explode('/', $view)[0]][] = $view;
}
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$ind = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<title>Cardapim - telas para layout</title><link rel="stylesheet" href="_comum/css/core.css"><link rel="stylesheet" href="inicio.css"></head><body class="inicio-telas"><main>'
    . '<h1>Cardapim: telas para layout</h1><p>' . count($paginas) . ' telas com dados fictícios. Abra uma tela, edite o <code>estilo.css</code> da pasta dela ou o visual comum em <code>_comum/css</code>.</p>';
foreach ($grupos as $g => $views) {
    $ind .= '<h2>' . $h($g) . '</h2><ul>';
    foreach ($views as $v) {
        $ind .= '<li><a href="' . $h($pasta($v)) . '/index.html">' . $h($v) . '</a> <small>' . $h($paginas[$v]['perfil']) . ' · ' . $h($paginas[$v]['url']) . '</small></li>';
    }
    $ind .= '</ul>';
}
if ($faltam !== []) {
    $ind .= '<h2>Telas que não apareceram nesta exportação</h2><p>Precisam de uma situação específica (cliente logado, link de e-mail, pedido em certo estado). Peça no próximo pacote se quiser alguma.</p><ul>';
    foreach ($faltam as $v) {
        $ind .= '<li>' . $h($v) . '</li>';
    }
    $ind .= '</ul>';
}
$ind .= '</main></body></html>';
file_put_contents($saida . '/INICIO.html', $ind);
file_put_contents($saida . '/inicio.css', "body.inicio-telas{max-width:960px;margin:0 auto;padding:24px;font-family:system-ui,sans-serif}body.inicio-telas li{margin:6px 0}body.inicio-telas small{color:#777;margin-left:8px}\n");
file_put_contents($saida . '/LEIA-ME.txt', <<<'TXT'
CARDAPIM - TELAS PARA LAYOUT
============================

Comece por INICIO.html: lista todas as telas, separadas por area.

ORGANIZACAO
- Cada pasta e uma tela do sistema. O nome da pasta e o arquivo de origem:
  caixa__delivery = app/Views/caixa/delivery.php
- Dentro de cada pasta:
  index.html  -> a tela, com dados ficticios. Pode mudar a estrutura a vontade.
  estilo.css  -> CSS SO desta tela (carrega por ultimo e vence o comum).
- _comum/ -> o que e compartilhado entre as telas:
  _comum/css/  visual geral (cores, botoes, cards, menus, popups, formularios)
  _comum/js/   comportamento (popups, confirmacoes, abas, menus)
  _comum/img, _comum/icons, _comum/midia (logos e fotos ficticias)
  Mudou um botao em _comum/css/core.css, muda em todas as telas.

COMO ABRIR
- Da para abrir o index.html direto no navegador.
- Para ficar 100% igual (alguns icones criados pelo JS), abra a pasta no VS Code
  e use a extensao "Live Server".

O QUE FUNCIONA E O QUE NAO
- Popups, confirmacoes, abas, menus e campos funcionam como no sistema.
- Botoes que salvam ou buscam dados no servidor nao fazem nada aqui (e so layout).
- Links entre telas funcionam quando a tela de destino esta no pacote.

PARA DEVOLVER
- Zipe a pasta inteira (com _comum) e mande de volta.
- Nao renomeie as pastas. Pode criar CSS novos em _comum/css se precisar,
  mas avise quais telas usam.
- Se mudar textos, me diga se e para mudar no sistema tambem.
TXT);
file_put_contents($saida . '/relatorio-exportacao.txt', implode("\n", $relatorio) . "\nTelas exportadas: " . count($paginas) . "\nTelas sem exportar: " . count($faltam) . "\n" . implode("\n", $faltam) . "\n");
echo implode("\n", $relatorio), "\nTelas exportadas: ", count($paginas), " | sem exportar: ", count($faltam), "\n";
