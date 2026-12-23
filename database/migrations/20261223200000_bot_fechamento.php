<?php

declare(strict_types=1);

/**
 * Bot do WhatsApp: guarda o resumo que o cliente ainda precisa confirmar (docs/architecture/bot-whatsapp.md).
 * So acrescenta uma coluna vazia; conversas em andamento continuam iguais.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bot_conversas' AND COLUMN_NAME = 'fechamento'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE bot_conversas ADD COLUMN fechamento TEXT NULL DEFAULT NULL AFTER sacola');
    }
};
