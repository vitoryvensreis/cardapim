<?php

declare(strict_types=1);

// Worker do bot do WhatsApp (docs/architecture/bot-whatsapp.md). Separado da fila de avisos: a IA leva alguns segundos
// e nao pode atrasar os avisos de pedido. Cron a cada minuto, um processo por slot:
//   php8.4 bin/whatsapp-bot.php SLOT [--once]
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Services\WhatsApp\BotWhatsApp;

$slot = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if ($slot === false || $slot < 0 || $slot >= BotWhatsApp::SLOTS) {
    fwrite(STDERR, "Uso: whatsapp-bot.php SLOT [--once]\n");
    exit(1);
}
$once = in_array('--once', $argv, true);
$pasta = dirname(__DIR__) . '/storage/cache';
if (!is_dir($pasta)) {
    @mkdir($pasta, 0775, true);
}
$trava = fopen($pasta . '/whatsapp-bot-' . $slot . '.lock', 'c');
if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$fim = microtime(true) + 55;
try {
    $db = Database::connect();
    if ($slot === 0 && date('Hi') === '0410') {
        BotWhatsApp::limparAntigas($db);
    }
    do {
        BotWhatsApp::processarFila($db, $slot);
        if ($once) {
            break;
        }
        sleep(1);
    } while (microtime(true) < $fim);
} catch (Throwable $e) {
    error_log('[Deliveryzim] Worker do bot: ' . get_class($e));
    exit(1);
}
