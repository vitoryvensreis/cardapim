<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS meta_restaurantes (
        id_restaurante BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        waba_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        phone_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        numero VARCHAR(40) NOT NULL,
        credenciais TEXT NULL,
        registrado TINYINT(1) NOT NULL DEFAULT 0,
        inscrito TINYINT(1) NOT NULL DEFAULT 0,
        UNIQUE KEY uq_meta_loja_waba (waba_id),
        UNIQUE KEY uq_meta_loja_phone (phone_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS meta_restaurante_envios (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        phone_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        message_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        situacao TINYINT UNSIGNED NOT NULL DEFAULT 0,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_meta_loja_msg (message_hash),
        KEY idx_meta_loja_envios (id_restaurante, criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
