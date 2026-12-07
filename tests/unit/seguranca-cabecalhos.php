<?php

declare(strict_types=1);

// Teste sem banco: php tests/unit/seguranca-cabecalhos.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\CabecalhosSeguranca;
use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;

$falhas = 0;
$ok = static function (string $nome, bool $condicao) use (&$falhas): void {
    if (!$condicao) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

// Cabecalhos
$html = CabecalhosSeguranca::para(['Content-Type' => 'text/html; charset=UTF-8'], true);
$ok('anti-iframe em toda pagina', ($html['X-Frame-Options'] ?? '') === 'SAMEORIGIN');
$ok('HSTS em HTTPS', isset($html['Strict-Transport-Security']));
$ok('CSP padrao so observa (nao bloqueia)', isset($html['Content-Security-Policy-Report-Only']) && !isset($html['Content-Security-Policy']));
$ok('CSP sem unsafe-inline', !str_contains($html['Content-Security-Policy-Report-Only'] ?? '', 'unsafe-inline'));
$ok('CSP libera Tag Manager e pixel', str_contains($html['Content-Security-Policy-Report-Only'] ?? '', 'https://www.googletagmanager.com')
    && str_contains($html['Content-Security-Policy-Report-Only'] ?? '', 'https://connect.facebook.net'));
$ok('CSP libera o script do chat do iFood', str_contains($html['Content-Security-Policy-Report-Only'] ?? '', 'https://widgets.ifood.com.br'));
$ok('CSP aponta o relatorio', str_contains($html['Content-Security-Policy-Report-Only'] ?? '', 'report-uri /api/v1/seguranca/csp'));
$http = CabecalhosSeguranca::para(['Content-Type' => 'text/html'], false);
$ok('sem HSTS em HTTP', !isset($http['Strict-Transport-Security']));
$bloq = CabecalhosSeguranca::para(['Content-Type' => 'text/html'], true, 'bloquear');
$ok('modo bloquear envia CSP de verdade', isset($bloq['Content-Security-Policy']) && !isset($bloq['Content-Security-Policy-Report-Only']));
$desl = CabecalhosSeguranca::para(['Content-Type' => 'text/html'], true, 'desligado');
$ok('modo desligado sem CSP', !isset($desl['Content-Security-Policy']) && !isset($desl['Content-Security-Policy-Report-Only']));
$json = CabecalhosSeguranca::para(['Content-Type' => 'application/json; charset=UTF-8'], true);
$ok('JSON sem CSP, com anti-iframe', !isset($json['Content-Security-Policy-Report-Only']) && isset($json['X-Frame-Options']));
$midia = CabecalhosSeguranca::para(['Content-Type' => 'text/html', 'Content-Security-Policy' => "default-src 'none'; sandbox"], true);
$ok('resposta com CSP propria mantem a dela', !isset($midia['Content-Security-Policy']) && !isset($midia['Content-Security-Policy-Report-Only']));
$ref = CabecalhosSeguranca::para(['Referrer-Policy' => 'no-referrer'], true);
$ok('cabecalho proprio tem prioridade', !isset($ref['Referrer-Policy']));
$ok('nosniff sempre', ($json['X-Content-Type-Options'] ?? '') === 'nosniff');

// Redirecionamento so local
$recusa = static function (string $caminho): bool {
    try {
        Response::redirect($caminho);
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};
foreach (['//evil.test', '/\\evil.test', "/\tevil.test", '/ evil.test', 'https://evil.test', "/ok\r\nSet-Cookie: x=1", 'evil'] as $ruim) {
    $ok('recusa redirecionamento ' . json_encode($ruim), $recusa($ruim));
}
foreach (['/', '/login?saiu=1', '/loja-x/gerencia/estoque#lista', '/loja-x/pedido/10'] as $bom) {
    $ok('aceita redirecionamento ' . $bom, !$recusa($bom));
}

// Limpeza dos contadores
$pasta = sys_get_temp_dir() . '/cardapim-rl-' . bin2hex(random_bytes(4));
mkdir($pasta, 0700, true);
$limite = new RateLimiter($pasta, 3, 60);
$limite->permitir('a');
$limite->permitir('b');
$velho = $pasta . '/' . hash('sha256', 'a') . '.json';
touch($velho, time() - 7 * 3600);
file_put_contents($pasta . '/outro-arquivo.txt', 'x');
touch($pasta . '/outro-arquivo.txt', time() - 7 * 3600);
$ok('limpa so o contador vencido', RateLimiter::limparVencidos($pasta) === 1);
$ok('contador recente fica', is_file($pasta . '/' . hash('sha256', 'b') . '.json'));
$ok('arquivo estranho nao e apagado', is_file($pasta . '/outro-arquivo.txt'));
$ok('pasta inexistente nao quebra', RateLimiter::limparVencidos($pasta . '/nao-existe') === 0);
array_map('unlink', glob($pasta . '/*') ?: []);
rmdir($pasta);

if ($falhas > 0) {
    exit(1);
}
echo "Seguranca: cabecalhos (anti-iframe, HSTS, CSP em observacao), redirecionamento local e limpeza do limite de tentativas.\n";
