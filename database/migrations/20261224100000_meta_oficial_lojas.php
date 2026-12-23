<?php

declare(strict_types=1);

/**
 * WhatsApp oficial (Meta) para todas as lojas (docs/architecture/whatsapp-oficial.md): conexao que mantem o aplicativo do
 * celular, validade da autorizacao e janela de atendimento de 24 horas. So acrescenta; meta_janelas e criada por ultimo (Esquema).
 */
return static function (PDO $db): void {
    $tem = static function (string $tipo, string $nome) use ($db): bool {
        $q = $db->prepare($tipo === 'coluna'
            ? "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meta_restaurantes' AND COLUMN_NAME = ?"
            : "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meta_restaurantes' AND INDEX_NAME = ?");
        $q->execute([$nome]);
        return (int) $q->fetchColumn() > 0;
    };
    foreach ([
        'coexistencia' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'token_em' => 'DATETIME NULL DEFAULT NULL',
        'expira_em' => 'DATETIME NULL DEFAULT NULL',
        'verificado_em' => 'DATETIME NULL DEFAULT NULL',
        'alerta' => 'VARCHAR(255) NULL DEFAULT NULL',
    ] as $coluna => $tipo) {
        if (!$tem('coluna', $coluna)) {
            $db->exec("ALTER TABLE meta_restaurantes ADD COLUMN $coluna $tipo");
        }
    }
    // Uma empresa com duas lojas usa a mesma conta na Meta com dois numeros. O numero continua unico.
    if (!$tem('indice', 'idx_meta_loja_waba')) {
        $db->exec('ALTER TABLE meta_restaurantes ADD KEY idx_meta_loja_waba (waba_id)');
    }
    if ($tem('indice', 'uq_meta_loja_waba')) {
        $db->exec('ALTER TABLE meta_restaurantes DROP INDEX uq_meta_loja_waba');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS meta_janelas (
        id_restaurante BIGINT UNSIGNED NOT NULL,
        contato VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ultima_em DATETIME NOT NULL,
        PRIMARY KEY (id_restaurante, contato),
        KEY idx_meta_janela_antiga (ultima_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
