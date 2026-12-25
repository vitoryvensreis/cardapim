<?php

declare(strict_types=1);

/**
 * MCP das lojas (Integracoes > Assistente de IA): aplicativos de IA, conexoes, tokens, previas e registro de uso.
 * So cria tabelas novas; nada muda para quem nao conectar uma IA. Codigos e tokens ficam apenas como SHA-256.
 */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_clientes (
        id CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        nome VARCHAR(80) NOT NULL,
        retornos TEXT NOT NULL,
        impressao CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_mcp_clientes_impressao (impressao)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_autorizacoes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        id_user BIGINT UNSIGNED NOT NULL,
        id_cliente CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        aplicativo VARCHAR(80) NOT NULL,
        pode_alterar TINYINT(1) NOT NULL DEFAULT 0,
        marca_senha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ultimo_uso_em DATETIME NULL DEFAULT NULL,
        revogado_em DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_mcp_autorizacoes_loja (id_restaurante, revogado_em),
        CONSTRAINT fk_mcp_autorizacoes_loja FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id) ON DELETE CASCADE,
        CONSTRAINT fk_mcp_autorizacoes_user FOREIGN KEY (id_user) REFERENCES `user` (id) ON DELETE CASCADE,
        CONSTRAINT fk_mcp_autorizacoes_cliente FOREIGN KEY (id_cliente) REFERENCES mcp_clientes (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_tokens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_autorizacao BIGINT UNSIGNED NOT NULL,
        tipo ENUM('codigo','acesso','renovacao') NOT NULL,
        hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        desafio VARCHAR(128) NULL DEFAULT NULL,
        retorno VARCHAR(500) NULL DEFAULT NULL,
        expira_em DATETIME NOT NULL,
        usado_em DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_mcp_tokens_hash (hash),
        KEY idx_mcp_tokens_expira (expira_em),
        CONSTRAINT fk_mcp_tokens_autorizacao FOREIGN KEY (id_autorizacao) REFERENCES mcp_autorizacoes (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_previas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_autorizacao BIGINT UNSIGNED NOT NULL,
        ferramenta VARCHAR(60) NOT NULL,
        hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        impressao CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        expira_em DATETIME NOT NULL,
        usado_em DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_mcp_previas_hash (hash),
        KEY idx_mcp_previas_expira (expira_em),
        CONSTRAINT fk_mcp_previas_autorizacao FOREIGN KEY (id_autorizacao) REFERENCES mcp_autorizacoes (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_chamadas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_autorizacao BIGINT UNSIGNED NOT NULL,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        ferramenta VARCHAR(60) NOT NULL,
        alteracao TINYINT(1) NOT NULL DEFAULT 0,
        ok TINYINT(1) NOT NULL DEFAULT 1,
        resumo VARCHAR(300) NOT NULL DEFAULT '',
        duracao_ms INT UNSIGNED NOT NULL DEFAULT 0,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_mcp_chamadas_loja (id_restaurante, alteracao, id),
        KEY idx_mcp_chamadas_data (criado_em),
        CONSTRAINT fk_mcp_chamadas_autorizacao FOREIGN KEY (id_autorizacao) REFERENCES mcp_autorizacoes (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
