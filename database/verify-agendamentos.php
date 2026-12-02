<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') {
    fwrite(STDERR, "Uso: php8.4 database/verify-agendamentos.php --verify\n");
    exit(2);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $db = \Cardapim\Core\Database::connect();
    $q = $db->prepare("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $exigir = static function (string $tabela, string $coluna, string $tipo, string $nulo, ?string $padrao) use ($q): void {
        $q->execute([$tabela, $coluna]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if ($c === false || $c['COLUMN_TYPE'] !== $tipo || $c['IS_NULLABLE'] !== $nulo
            || ($c['COLUMN_DEFAULT'] === null ? null : (string) $c['COLUMN_DEFAULT']) !== $padrao) {
            throw new RuntimeException('Coluna inválida: ' . $tabela . '.' . $coluna);
        }
    };
    $exigir('produtos', 'permite_agendamento', 'tinyint(1)', 'NO', '0');
    $exigir('produtos', 'agendamento_antecedencia_minutos', 'int unsigned', 'NO', '1440');
    $exigir('produtos', 'agendamento_prazo_maximo_minutos', 'int unsigned', 'NO', '43200');
    foreach (['agendado_para', 'agendamento_confirmado_em', 'agendamento_liberado_em'] as $coluna) {
        $exigir('pedidos', $coluna, 'datetime', 'YES', null);
    }
    $exigir('pedidos', 'agendamento_confirmado_por', 'bigint unsigned', 'YES', null);
    $exigir('pedidos', 'agendamento_necessidades', 'json', 'YES', null);
    foreach (['pedidos', 'pedido_eventos'] as $tabela) {
        $q->execute([$tabela, 'status']);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if ($c === false || !str_contains((string) $c['COLUMN_TYPE'], "'agendado'")) {
            throw new RuntimeException('Falta status agendado em ' . $tabela);
        }
    }
    $colunas = $db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'pedidos' AND INDEX_NAME = 'idx_pedidos_agendamentos' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if ($colunas !== ['id_restaurante', 'agendado_para', 'status']) {
        throw new RuntimeException('Índice da agenda inválido.');
    }
    echo "Schema de agendamentos confirmado.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Agendamentos: falha de verificação: ' . $e->getMessage() . "\n");
    exit(1);
}
