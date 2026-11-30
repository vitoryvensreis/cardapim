<?php

declare(strict_types=1);

// Conferencia read-only do novo schema. Nao altera dados nem executa DDL.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') {
    fwrite(STDERR, "Uso: php8.4 database/verify-insumo-sem-controle.php --verify\n");
    exit(2);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $db = \Cardapim\Core\Database::connect();
    $q = $db->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $c = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
        AND CONSTRAINT_TYPE = 'CHECK' AND ENFORCED = 'YES'");
    foreach (['insumos', 'produto_insumos', 'complemento_insumos'] as $tabela) {
        $q->execute([$tabela, 'controla_estoque']);
        $flag = $q->fetch(PDO::FETCH_ASSOC);
        if (!$flag || $flag['COLUMN_TYPE'] !== 'tinyint(1)' || $flag['IS_NULLABLE'] !== 'NO'
            || (string) $flag['COLUMN_DEFAULT'] !== '1') {
            throw new RuntimeException("Flag invalida: $tabela.controla_estoque.");
        }
        $nome = $tabela === 'insumos' ? 'chk_insumos_controla_estoque' : 'chk_' . $tabela . '_controle_qtd';
        $c->execute([$tabela, $nome]);
        if ((int) $c->fetchColumn() !== 1) {
            throw new RuntimeException("CHECK ausente ou nao aplicado: $nome.");
        }
        if ($tabela !== 'insumos') {
            $q->execute([$tabela, 'quantidade']);
            $qtd = $q->fetch(PDO::FETCH_ASSOC);
            if (!$qtd || $qtd['COLUMN_TYPE'] !== 'decimal(12,3)' || $qtd['IS_NULLABLE'] !== 'YES') {
                throw new RuntimeException("Quantidade invalida: $tabela.quantidade.");
            }
            $c->execute([$tabela, 'chk_' . $tabela . '_quantidade']);
            if ((int) $c->fetchColumn() !== 0) {
                throw new RuntimeException("CHECK antigo ainda presente em $tabela.");
            }
        }
    }
    foreach (['pausa_insumo_versao', 'pausa_insumo_confirmada'] as $nome) {
        $q->execute(['ifood_itens', $nome]);
        $flag = $q->fetch(PDO::FETCH_ASSOC);
        if (!$flag || $flag['COLUMN_TYPE'] !== 'bigint unsigned' || $flag['IS_NULLABLE'] !== 'NO'
            || (string) $flag['COLUMN_DEFAULT'] !== '0') {
            throw new RuntimeException("Versao de pausa iFood invalida: $nome.");
        }
    }
    $q->execute(['ifood_itens', 'pausa_insumo_gerenciada']);
    $gerenciada = $q->fetch(PDO::FETCH_ASSOC);
    if (!$gerenciada || $gerenciada['COLUMN_TYPE'] !== 'tinyint(1)' || $gerenciada['IS_NULLABLE'] !== 'NO'
        || (string) $gerenciada['COLUMN_DEFAULT'] !== '0') {
        throw new RuntimeException('Flag de disponibilidade iFood invalida.');
    }
    echo "Schema de insumos sem controle confirmado.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Insumos sem controle: falha de verificacao: ' . $e->getMessage() . "\n");
    exit(1);
}
