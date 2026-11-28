<?php

declare(strict_types=1);

// Conferencia read-only da forma de calculo da distancia por restaurante (CI e deploy).
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') {
    fwrite(STDERR, "Uso: php8.4 database/verify-calculo-distancia.php --verify\n");
    exit(2);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $db = \Cardapim\Core\Database::connect();
    $q = $db->prepare("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'restaurante_entrega_pagamento' AND COLUMN_NAME = 'calculo_distancia'");
    $q->execute();
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if ($c === false) {
        throw new RuntimeException('Falta restaurante_entrega_pagamento.calculo_distancia.');
    }
    if ($c['COLUMN_TYPE'] !== "enum('trajeto','reta')" || $c['IS_NULLABLE'] !== 'NO' || (string) $c['COLUMN_DEFAULT'] !== 'trajeto') {
        throw new RuntimeException("calculo_distancia deve ser ENUM('trajeto','reta') NOT NULL DEFAULT 'trajeto'.");
    }
    echo "Forma de cálculo da distância confirmada.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Cálculo da distância: falha de verificação: ' . $e->getMessage() . "\n");
    exit(1);
}
