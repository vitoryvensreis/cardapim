<?php

declare(strict_types=1);

// Cron (a cada hora): apaga contadores de tentativas vencidos em storage/cache/rate-limit.
// Instalado pelo deploy com deploy/scripts/install-limpar-rate-limit-cron.sh.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $removidos = \Cardapim\Core\RateLimiter::limparVencidos();
    echo date('Y-m-d H:i:s') . ' Limite de tentativas: ' . $removidos . " contadores vencidos apagados.\n";
} catch (Throwable $erro) {
    error_log('[Cardapim] Limpeza do limite de tentativas: ' . get_class($erro));
    exit(1);
}
