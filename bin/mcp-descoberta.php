<?php

declare(strict_types=1);

/**
 * Grava em public/.well-known os documentos de descoberta do Assistente de IA (deploy/scripts/activate-release.sh).
 * O Nginx do CloudPanel atende essa pasta como arquivo estatico. Uso: php bin/mcp-descoberta.php
 */
require dirname(__DIR__) . '/bootstrap/app.php';

use Cardapim\Modules\Mcp\Descoberta;

$base = dirname(__DIR__) . '/public/.well-known';
foreach (['oauth-protected-resource' => Descoberta::recurso(), 'oauth-authorization-server' => Descoberta::servidor(), 'openid-configuration' => Descoberta::servidor()] as $pasta => $dados) {
    foreach ([$base, "$base/$pasta"] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0755) && !is_dir($dir)) {
            fwrite(STDERR, "Nao foi possivel criar $dir\n");
            exit(1);
        }
        chmod($dir, 0755);
    }
    file_put_contents("$base/$pasta/mcp", json_encode($dados, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    chmod("$base/$pasta/mcp", 0644);
}
echo "Descoberta do Assistente de IA gravada.\n";
