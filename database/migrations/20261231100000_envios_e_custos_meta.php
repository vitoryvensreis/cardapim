<?php

declare(strict_types=1);

/**
 * Relatorio de envios (WhatsApp oficial, QR Code e SMS) e custo informado pela Meta (docs/architecture/custos-api.md).
 * So cria tabelas e traz o historico que ja existia. "loja" (e nao id_restaurante) de proposito, como em api_uso; 0 = plataforma.
 * O texto da mensagem nunca e guardado. meta_custos e criada por ultimo (Esquema).
 */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS mensagens_envios (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        criado_em DATETIME NOT NULL,
        atualizado_em DATETIME NOT NULL,
        loja BIGINT UNSIGNED NOT NULL DEFAULT 0,
        canal VARCHAR(10) CHARACTER SET ascii NOT NULL,
        motivo VARCHAR(30) CHARACTER SET ascii NOT NULL,
        pedido BIGINT UNSIGNED NULL DEFAULT NULL,
        destino VARCHAR(40) CHARACTER SET ascii NULL DEFAULT NULL,
        situacao TINYINT UNSIGNED NOT NULL DEFAULT 0,
        erro VARCHAR(20) CHARACTER SET ascii NULL DEFAULT NULL,
        categoria VARCHAR(40) CHARACTER SET ascii NULL DEFAULT NULL,
        cobranca VARCHAR(40) CHARACTER SET ascii NULL DEFAULT NULL,
        mensagem_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        UNIQUE KEY uq_envio_mensagem (mensagem_hash),
        KEY idx_envio_data (criado_em),
        KEY idx_envio_loja (loja, criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ((int) $db->query('SELECT COUNT(*) FROM mensagens_envios')->fetchColumn() === 0) {
        $desde = date('Y-m-d H:i:s', time() - 90 * 86400);
        $campos = 'INSERT INTO mensagens_envios (criado_em, atualizado_em, loja, canal, motivo, pedido, destino, situacao, mensagem_hash) ';
        $db->beginTransaction();
        try {
            $db->prepare($campos . "SELECT COALESCE(a.enviado_em, a.criado_em), COALESCE(a.enviado_em, a.criado_em), a.id_restaurante, IF(a.canal = 'whatsapp_oficial', 'oficial', 'qr'),
                    CONCAT('aviso_', a.evento), a.id_pedido, IF(p.cliente_whatsapp REGEXP '^[0-9]{10,11}$', CONCAT('55', p.cliente_whatsapp), NULL), IF(a.status = 'enviado', 1, 3), NULL
                FROM pedido_avisos a JOIN pedidos p ON p.id = a.id_pedido AND p.id_restaurante = a.id_restaurante
                WHERE a.status IN ('enviado', 'falhou') AND a.criado_em >= ?")->execute([$desde]);
            $db->prepare($campos . "SELECT m.criado_em, m.criado_em, m.id_restaurante, IF(c.canal = 'whatsapp_oficial', 'oficial', 'qr'), 'bot', NULL,
                    IF(c.telefone REGEXP '^[0-9]{10,15}$', c.telefone, IF(c.chat REGEXP '^[0-9]{10,15}@c[.]us$', SUBSTRING_INDEX(c.chat, '@', 1), NULL)), 1, NULL
                FROM bot_mensagens m JOIN bot_conversas c ON c.id = m.id_conversa WHERE m.autor = 'bot' AND m.criado_em >= ?")->execute([$desde]);
            $db->prepare($campos . "SELECT COALESCE(enviado_em, criado_em), COALESCE(enviado_em, criado_em), id_restaurante, IF(canal = 'whatsapp_oficial', 'oficial', 'qr'), 'boas_vindas', NULL,
                    IF(telefone REGEXP '^[0-9]{10,15}$', telefone, NULL), IF(status = 'enviado', 1, 3), NULL
                FROM whatsapp_saudacao_diaria WHERE status IN ('enviado', 'falhou') AND criado_em >= ?")->execute([$desde]);
            // O codigo pela Meta nunca guardou o telefone: entra sem ele.
            $db->prepare($campos . "SELECT criado_em, atualizado_em, 0, 'oficial', IF(tipo = 'teste', 'teste', 'codigo'), NULL, NULL, IF(situacao = 2, 1, situacao), message_hash
                FROM meta_otp_envios WHERE criado_em >= ?")->execute([$desde]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS meta_custos (
        dia DATE NOT NULL,
        loja BIGINT UNSIGNED NOT NULL DEFAULT 0,
        categoria VARCHAR(40) CHARACTER SET ascii NOT NULL,
        cobranca VARCHAR(40) CHARACTER SET ascii NOT NULL,
        moeda CHAR(3) CHARACTER SET ascii NOT NULL,
        custo DECIMAL(14,6) NOT NULL DEFAULT 0,
        volume INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (dia, loja, categoria, cobranca)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
