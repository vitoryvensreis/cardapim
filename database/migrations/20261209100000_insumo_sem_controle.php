<?php

declare(strict_types=1);

/**
 * Insumos e fichas sem controle quantitativo.
 * Cada ALTER e atomico no MySQL 8.4. A coluna de insumos e o marcador final.
 * Nenhum pedido ou saldo existente e modificado.
 */
return static function (PDO $db): void {
    $coluna = $db->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $lerColuna = static function (string $tabela, string $nome) use ($coluna): ?array {
        $coluna->execute([$tabela, $nome]);
        return $coluna->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $check = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
        AND CONSTRAINT_TYPE = 'CHECK' AND ENFORCED = 'YES'");
    $temCheck = static function (string $tabela, string $nome) use ($check): bool {
        $check->execute([$tabela, $nome]);
        return (int) $check->fetchColumn() === 1;
    };
    $flagValida = static fn (?array $c): bool => $c !== null
        && $c['COLUMN_TYPE'] === 'tinyint(1)' && $c['IS_NULLABLE'] === 'NO'
        && (string) $c['COLUMN_DEFAULT'] === '1';

    foreach (['produto_insumos', 'complemento_insumos'] as $tabela) {
        $antigo = 'chk_' . $tabela . '_quantidade';
        $novo = 'chk_' . $tabela . '_controle_qtd';
        $flag = $lerColuna($tabela, 'controla_estoque');
        $qtd = $lerColuna($tabela, 'quantidade');
        if ($flag === null && $qtd !== null && $qtd['IS_NULLABLE'] === 'NO'
            && $qtd['COLUMN_TYPE'] === 'decimal(12,3)' && $temCheck($tabela, $antigo)
            && !$temCheck($tabela, $novo)) {
            $db->exec("ALTER TABLE $tabela
                ADD COLUMN controla_estoque TINYINT(1) NOT NULL DEFAULT 1,
                MODIFY COLUMN quantidade DECIMAL(12,3) NULL,
                DROP CHECK $antigo,
                ADD CONSTRAINT $novo CHECK (
                    (controla_estoque = 1 AND quantidade IS NOT NULL AND quantidade > 0)
                    OR (controla_estoque = 0 AND (quantidade IS NULL OR quantidade > 0))
                )");
        }
        $qtd = $lerColuna($tabela, 'quantidade');
        if (!$flagValida($lerColuna($tabela, 'controla_estoque')) || $qtd === null
            || $qtd['COLUMN_TYPE'] !== 'decimal(12,3)' || $qtd['IS_NULLABLE'] !== 'YES'
            || !$temCheck($tabela, $novo) || $temCheck($tabela, $antigo)) {
            throw new RuntimeException("Schema inesperado em $tabela; migracao interrompida.");
        }
    }

    // A rotina existente do iFood recupera estas intencoes, mesmo com sync de quantidade desligada.
    foreach (['pausa_insumo_versao', 'pausa_insumo_confirmada'] as $nome) {
        if ($lerColuna('ifood_itens', $nome) === null) {
            $db->exec("ALTER TABLE ifood_itens ADD COLUMN $nome BIGINT UNSIGNED NOT NULL DEFAULT 0");
        }
        $c = $lerColuna('ifood_itens', $nome);
        if ($c === null || $c['COLUMN_TYPE'] !== 'bigint unsigned' || $c['IS_NULLABLE'] !== 'NO'
            || (string) $c['COLUMN_DEFAULT'] !== '0') {
            throw new RuntimeException("Schema inesperado em ifood_itens.$nome.");
        }
    }

    // Controla apenas a indisponibilidade assumida por esta funcionalidade; nunca gerenciar
    // todos os itens de uma loja que desativou a sincronizacao quantitativa.
    if ($lerColuna('ifood_itens', 'pausa_insumo_gerenciada') === null) {
        $db->exec('ALTER TABLE ifood_itens ADD COLUMN pausa_insumo_gerenciada TINYINT(1) NOT NULL DEFAULT 0');
    }
    $gerenciada = $lerColuna('ifood_itens', 'pausa_insumo_gerenciada');
    if ($gerenciada === null || $gerenciada['COLUMN_TYPE'] !== 'tinyint(1)' || $gerenciada['IS_NULLABLE'] !== 'NO'
        || (string) $gerenciada['COLUMN_DEFAULT'] !== '0') {
        throw new RuntimeException('Schema inesperado em ifood_itens.pausa_insumo_gerenciada.');
    }

    // Marcador final: todas as demais estruturas devem estar prontas.
    if ($lerColuna('insumos', 'controla_estoque') === null) {
        $db->exec('ALTER TABLE insumos
            ADD COLUMN controla_estoque TINYINT(1) NOT NULL DEFAULT 1,
            ADD CONSTRAINT chk_insumos_controla_estoque CHECK (controla_estoque IN (0, 1))');
    }
    if (!$flagValida($lerColuna('insumos', 'controla_estoque'))
        || !$temCheck('insumos', 'chk_insumos_controla_estoque')) {
        throw new RuntimeException('Schema inesperado em insumos; migracao interrompida.');
    }
};
