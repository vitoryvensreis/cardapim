<?php

declare(strict_types=1);

/** Metadados e etapa da encomenda. Acrescenta o valor ao ENUM sem remover os existentes. */
return static function (PDO $db): void {
    $q = $db->prepare("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $ler = static function (string $tabela, string $coluna) use ($q): array|false {
        $q->execute([$tabela, $coluna]);
        return $q->fetch(PDO::FETCH_ASSOC);
    };
    foreach (['pedidos', 'pedido_eventos'] as $tabela) {
        $status = $ler($tabela, 'status');
        if ($status === false || $status['IS_NULLABLE'] !== 'NO' || $status['COLUMN_DEFAULT'] !== null
            || preg_match("/\\Aenum\\('[a-z_]+(?:','[a-z_]+)*'\\)\\z/", (string) $status['COLUMN_TYPE']) !== 1
            || !str_contains((string) $status['COLUMN_TYPE'], "'recebido'")) {
            throw new RuntimeException('Schema inesperado de status em ' . $tabela);
        }
        $tipo = (string) $status['COLUMN_TYPE'];
        if (!str_contains($tipo, "'agendado'")) {
            $tipo = substr($tipo, 0, -1) . ",'agendado')";
            $db->exec("ALTER TABLE $tabela MODIFY COLUMN status $tipo NOT NULL");
        }
    }
    $colunas = [
        'agendado_para' => 'DATETIME NULL DEFAULT NULL',
        'agendamento_confirmado_em' => 'DATETIME NULL DEFAULT NULL',
        'agendamento_confirmado_por' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'agendamento_liberado_em' => 'DATETIME NULL DEFAULT NULL',
    ];
    foreach ($colunas as $nome => $definicao) {
        if ($ler('pedidos', $nome) === false) {
            $db->exec("ALTER TABLE pedidos ADD COLUMN $nome $definicao");
        }
    }
    $indice = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'pedidos' AND INDEX_NAME = 'idx_pedidos_agendamentos'")->fetchColumn();
    if ((int) $indice === 0) {
        $db->exec('ALTER TABLE pedidos ADD INDEX idx_pedidos_agendamentos (id_restaurante, agendado_para, status)');
    }
    $check = $db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND CONSTRAINT_NAME = 'chk_pedido_avisos_evento'")->fetchColumn();
    if ($check !== false && !str_contains((string) $check, "'agendado'")) {
        $db->exec('ALTER TABLE pedido_avisos DROP CHECK chk_pedido_avisos_evento');
        $check = false;
    }
    if ($check === false) {
        $db->exec("ALTER TABLE pedido_avisos ADD CONSTRAINT chk_pedido_avisos_evento CHECK (evento IN ('recebido','agendado','em_preparo','pronto','saiu_entrega','concluido','cancelado'))");
    }
    // Marcador do recurso: so existe quando todas as etapas anteriores foram aplicadas.
    if ($ler('pedidos', 'agendamento_necessidades') === false) {
        $db->exec('ALTER TABLE pedidos ADD COLUMN agendamento_necessidades JSON NULL');
    }
};
