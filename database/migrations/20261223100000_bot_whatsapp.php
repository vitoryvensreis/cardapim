<?php

declare(strict_types=1);

/**
 * Bot do WhatsApp (docs/architecture/bot-whatsapp.md). So cria tabelas novas; nada existente muda.
 * - restaurante_bot: liberado (administracao) e ativo (loja) nascem 0: nenhuma loja passa a responder sozinha.
 * - bot_conversas: uma por loja + conversa do WhatsApp (sacola em montagem, pausa e fila de processamento).
 * - bot_mensagens: conversa recente (contexto da IA), com o id do WhatsApp unico por loja (webhook repetido nao duplica).
 */
return static function (PDO $db): void {
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS restaurante_bot (
    id_restaurante BIGINT UNSIGNED NOT NULL,
    liberado TINYINT(1) NOT NULL DEFAULT 0,
    ativo TINYINT(1) NOT NULL DEFAULT 0,
    pausado_ate DATETIME NULL DEFAULT NULL,
    nome VARCHAR(60) NULL DEFAULT NULL,
    informacoes TEXT NULL DEFAULT NULL,
    ignorar TEXT NULL DEFAULT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_restaurante),
    CONSTRAINT fk_bot_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id) ON DELETE CASCADE,
    CONSTRAINT chk_bot_flags CHECK (liberado IN (0, 1) AND ativo IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bot_conversas (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_restaurante BIGINT UNSIGNED NOT NULL,
    chat VARCHAR(40) NOT NULL,
    telefone VARCHAR(15) NULL DEFAULT NULL,
    sacola TEXT NULL DEFAULT NULL,
    pausado_ate DATETIME NULL DEFAULT NULL,
    motivo_pausa VARCHAR(160) NULL DEFAULT NULL,
    processar_em DATETIME NULL DEFAULT NULL,
    ultima_em DATETIME NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_conversa (id_restaurante, chat),
    KEY idx_bot_conversa_telefone (id_restaurante, telefone),
    KEY idx_bot_conversa_fila (processar_em),
    KEY idx_bot_conversa_ultima (ultima_em),
    CONSTRAINT fk_bot_conversa_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bot_mensagens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_restaurante BIGINT UNSIGNED NOT NULL,
    id_conversa BIGINT UNSIGNED NOT NULL,
    id_externo VARCHAR(180) NOT NULL,
    autor ENUM('cliente', 'bot', 'loja') NOT NULL,
    texto TEXT NOT NULL,
    duvida VARCHAR(300) NULL DEFAULT NULL,
    modelo VARCHAR(60) NULL DEFAULT NULL,
    tokens_entrada INT UNSIGNED NOT NULL DEFAULT 0,
    tokens_saida INT UNSIGNED NOT NULL DEFAULT 0,
    criado_em DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_mensagem (id_restaurante, id_externo),
    KEY idx_bot_mensagem_conversa (id_conversa, id),
    KEY idx_bot_mensagem_dia (id_restaurante, autor, criado_em),
    KEY idx_bot_mensagem_criado (criado_em),
    CONSTRAINT fk_bot_mensagem_conversa FOREIGN KEY (id_conversa) REFERENCES bot_conversas (id) ON DELETE CASCADE,
    CONSTRAINT fk_bot_mensagem_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
};
