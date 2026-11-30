<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Services\WhatsApp\FilaWhatsApp;

$slot = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if ($slot === false || $slot < 0 || $slot >= FilaWhatsApp::SLOTS) {
    fwrite(STDERR, "Uso: whatsapp-fila.php SLOT [--once]\n");
    exit(1);
}
if (!FilaWhatsApp::habilitado()) {
    exit(0);
}
$once = in_array('--once', $argv, true);
$arquivo = FilaWhatsApp::arquivo($slot, 'lock');
if (!is_dir(dirname($arquivo))) {
    mkdir(dirname($arquivo), 0775, true);
}
$lock = fopen($arquivo, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$heartbeat = FilaWhatsApp::arquivo($slot, 'heartbeat');
$fim = microtime(true) + 50;
try {
    $db = Database::connect();
    do {
        $lojas = FilaWhatsApp::lojas($db);
        if (!$once) {
            touch($heartbeat);
        }
        foreach ($lojas as $loja) {
            if (FilaWhatsApp::slot($loja) !== $slot) {
                continue;
            }
            try {
                FilaWhatsApp::rodarLoja($db, $loja);
            } catch (Throwable $e) {
                error_log('[Cardapim] Fila WhatsApp loja ' . $loja . ': ' . get_class($e));
            }
            if (!$once) {
                touch($heartbeat);
            }
        }
        if ($once || microtime(true) >= $fim) {
            break;
        }
        sleep(2);
    } while (microtime(true) < $fim);
} catch (Throwable $e) {
    error_log('[Cardapim] Fila WhatsApp: ' . get_class($e));
    exit(1);
} finally {
    if (!$once && is_file($heartbeat)) {
        unlink($heartbeat);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}
