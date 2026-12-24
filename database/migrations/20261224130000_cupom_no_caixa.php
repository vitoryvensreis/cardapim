<?php

declare(strict_types=1);

/**
 * Cupom aplicado pela equipe (caixa e garcom): quando, por quem e o WhatsApp informado (cupom "1 por cliente").
 * No pedido online as tres ficam vazias: o cliente e o do pedido e a data e a do proprio pedido.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'cupom_em'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE pedidos
            ADD COLUMN cupom_em DATETIME NULL DEFAULT NULL AFTER cupom_codigo,
            ADD COLUMN cupom_por BIGINT UNSIGNED NULL DEFAULT NULL AFTER cupom_em,
            ADD COLUMN cupom_whatsapp VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER cupom_por');
    }
};
