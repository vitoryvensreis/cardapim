<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') {
    exit(2);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $db = \Cardapim\Core\Database::connect();
    $cols = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meta_otp_envios'")->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['id','phone_id','message_hash','tipo','situacao','criado_em','atualizado_em'], $cols) !== []) {
        throw new RuntimeException('Colunas de monitoramento ausentes.');
    }
    $idx = $db->query("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meta_otp_envios'")->fetchAll(PDO::FETCH_ASSOC);
    $chaves = [];
    foreach ($idx as $i) {
        $chaves[$i['INDEX_NAME']] = [(int) $i['NON_UNIQUE'], $i['COLUMN_NAME']];
    }
    if (($chaves['PRIMARY'] ?? null) !== [0, 'id'] || ($chaves['uq_meta_otp_message'] ?? null) !== [0, 'message_hash'] || ($chaves['idx_meta_otp_data'] ?? null) !== [1, 'criado_em']) {
        throw new RuntimeException('Indices de monitoramento ausentes.');
    }
    echo "Schema Meta OTP confirmado.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Falha na verificação do schema Meta OTP.\n");
    exit(1);
}
