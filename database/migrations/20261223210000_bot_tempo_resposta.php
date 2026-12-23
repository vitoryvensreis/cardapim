<?php

declare(strict_types=1);

/**
 * Bot do WhatsApp: tempo maximo, em segundos, para ver e responder a primeira mensagem (docs/architecture/bot-whatsapp.md).
 * O tempo de cada resposta varia dentro desse limite. So acrescenta uma coluna.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'restaurante_bot' AND COLUMN_NAME = 'espera_max'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE restaurante_bot ADD COLUMN espera_max SMALLINT UNSIGNED NOT NULL DEFAULT 180 AFTER pausado_ate');
    }
};
