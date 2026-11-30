<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS meta_otp_envios (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        phone_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        message_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        tipo ENUM('login','teste') NOT NULL,
        situacao TINYINT UNSIGNED NOT NULL DEFAULT 0,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_meta_otp_message (message_hash),
        KEY idx_meta_otp_data (criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
