<?php

declare(strict_types=1);

/**
 * WhatsApp por QR Code ligado ou desligado em cada loja pela administracao (docs/architecture/avisos-whatsapp.md).
 * Padrao 1: nada muda nas lojas que ja existem. So acrescenta uma coluna.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'restaurantes' AND COLUMN_NAME = 'whatsapp_qr'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE restaurantes ADD COLUMN whatsapp_qr TINYINT(1) NOT NULL DEFAULT 1');
    }
};
