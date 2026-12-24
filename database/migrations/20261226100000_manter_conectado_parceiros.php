<?php

declare(strict_types=1);

/**
 * "Manter conectado": guarda o codigo anterior por alguns segundos (duas abas abertas juntas nao derrubam o acesso)
 * e cria a mesma tabela para os influenciadores. So acrescenta; nada existente muda.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_sessoes_lembradas' AND COLUMN_NAME = 'trocado_em'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec('ALTER TABLE user_sessoes_lembradas
            ADD COLUMN validador_anterior CHAR(64) NULL DEFAULT NULL AFTER validador_hash,
            ADD COLUMN trocado_em DATETIME NULL DEFAULT NULL AFTER validador_anterior');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_sessoes_lembradas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_influenciador BIGINT UNSIGNED NOT NULL,
        seletor CHAR(24) NOT NULL,
        validador_hash CHAR(64) NOT NULL,
        validador_anterior CHAR(64) NULL DEFAULT NULL,
        trocado_em DATETIME NULL DEFAULT NULL,
        expira_em DATETIME NOT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ultimo_uso_em DATETIME NULL DEFAULT NULL,
        ip VARCHAR(45) NULL DEFAULT NULL,
        navegador VARCHAR(120) NULL DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influ_sessoes_seletor (seletor),
        KEY idx_influ_sessoes_conta (id_influenciador, id),
        CONSTRAINT fk_influ_sessoes_conta FOREIGN KEY (id_influenciador) REFERENCES influenciadores (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
