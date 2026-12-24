<?php

declare(strict_types=1);

/**
 * Bot do WhatsApp ouve audio: a referencia do arquivo fica na mensagem so ate a transcricao (o audio nunca e gravado aqui)
 * e cada loja liga ou desliga. So acrescenta colunas.
 */
return static function (PDO $db): void {
    $tem = static function (string $tabela, string $coluna) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $q->execute([$tabela, $coluna]);
        return (int) $q->fetchColumn() > 0;
    };
    if (!$tem('bot_mensagens', 'audio')) {
        $db->exec('ALTER TABLE bot_mensagens ADD COLUMN audio VARCHAR(700) NULL DEFAULT NULL AFTER texto');
    }
    if (!$tem('restaurante_bot', 'ouvir_audio')) {
        $db->exec('ALTER TABLE restaurante_bot ADD COLUMN ouvir_audio TINYINT(1) NOT NULL DEFAULT 1');
    }
};
