<?php

declare(strict_types=1);

/**
 * A loja pode usar o WhatsApp por QR Code e o oficial ao mesmo tempo, em numeros diferentes (docs/architecture/whatsapp-oficial.md).
 * Cada conversa, boas-vindas e aviso guarda por qual conexao sai. Padroes = como era antes. So acrescenta.
 */
return static function (PDO $db): void {
    $tem = static function (string $tabela, string $coluna) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $q->execute([$tabela, $coluna]);
        return (int) $q->fetchColumn() > 0;
    };
    $indice = static function (string $nome) use ($db): bool {
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bot_conversas' AND INDEX_NAME = ?");
        $q->execute([$nome]);
        return (int) $q->fetchColumn() > 0;
    };
    $db->exec("ALTER TABLE integracoes MODIFY provedor ENUM('ifood','asaas','whatsapp','whatsapp_oficial') NOT NULL");
    $db->exec("UPDATE integracoes SET provedor = 'whatsapp_oficial' WHERE provedor = 'whatsapp' AND JSON_VALID(dados) AND JSON_UNQUOTE(JSON_EXTRACT(dados, '$.provedor')) = 'meta'");
    foreach ([
        ['bot_conversas', 'canal', "VARCHAR(20) CHARACTER SET ascii NOT NULL DEFAULT 'whatsapp' AFTER id_restaurante"],
        ['whatsapp_saudacao_diaria', 'canal', "VARCHAR(20) CHARACTER SET ascii NOT NULL DEFAULT 'whatsapp'"],
        ['restaurante_bot', 'canais', "VARCHAR(20) CHARACTER SET ascii NOT NULL DEFAULT 'todos'"],
        ['restaurante_avisos_whatsapp', 'canal', "VARCHAR(20) CHARACTER SET ascii NOT NULL DEFAULT 'whatsapp'"],
        ['restaurantes', 'whatsapp_oficial', 'TINYINT(1) NOT NULL DEFAULT 1'],
    ] as [$tabela, $coluna, $tipo]) {
        if (!$tem($tabela, $coluna)) {
            $db->exec("ALTER TABLE $tabela ADD COLUMN $coluna $tipo");
        }
    }
    // O mesmo cliente pode conversar com os dois numeros da loja.
    if (!$indice('uq_bot_conversa_canal')) {
        $db->exec('ALTER TABLE bot_conversas ADD UNIQUE KEY uq_bot_conversa_canal (id_restaurante, canal, chat)');
    }
    if ($indice('uq_bot_conversa')) {
        $db->exec('ALTER TABLE bot_conversas DROP INDEX uq_bot_conversa');
    }
};
