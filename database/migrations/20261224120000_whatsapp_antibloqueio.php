<?php

declare(strict_types=1);

/**
 * Cuidados para o WhatsApp das lojas nao ser bloqueado (docs/architecture/whatsapp-cuidados.md): cliente que pediu para
 * nao receber, por qual numero cada aviso saiu e menos avisos por padrao nas lojas novas.
 * As lojas que ja existem ficam com os avisos que tinham (sem configuracao salva = todos).
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedido_avisos' AND COLUMN_NAME = 'canal'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE pedido_avisos ADD COLUMN canal VARCHAR(20) CHARACTER SET ascii NULL DEFAULT NULL');
    }
    $db->exec("INSERT IGNORE INTO restaurante_avisos_whatsapp (id_restaurante, eventos, atualizado_em)
        SELECT id, 'recebido,agendado,em_preparo,pronto,saiu_entrega,concluido,cancelado', NOW() FROM restaurantes");
    $db->exec("CREATE TABLE IF NOT EXISTS whatsapp_saidas (
        id_restaurante BIGINT UNSIGNED NOT NULL,
        contato VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        criado_em DATETIME NOT NULL,
        PRIMARY KEY (id_restaurante, contato),
        CONSTRAINT fk_whatsapp_saida_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
