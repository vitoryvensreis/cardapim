<?php

declare(strict_types=1);

/** Configuracao aditiva. A migration de pedidos completara a liberacao do recurso. */
return static function (PDO $db): void {
    $colunas = [
        'agendamento_antecedencia_minutos' => 'INT UNSIGNED NOT NULL DEFAULT 1440',
        'agendamento_prazo_maximo_minutos' => 'INT UNSIGNED NOT NULL DEFAULT 43200',
        'permite_agendamento' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    $q = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'produtos' AND COLUMN_NAME = ?");
    foreach ($colunas as $nome => $definicao) {
        $q->execute([$nome]);
        if ((int) $q->fetchColumn() === 0) {
            $db->exec("ALTER TABLE produtos ADD COLUMN $nome $definicao");
        }
    }
};
