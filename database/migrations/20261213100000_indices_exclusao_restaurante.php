<?php

declare(strict_types=1);

/**
 * Indice comecando por id_restaurante nas tabelas que so tinham indice composto (id_pai, id_restaurante).
 * Sem ele, "DELETE ... WHERE id_restaurante = ?" (excluir restaurante) varre a tabela inteira e, no InnoDB, trava as linhas
 * de TODOS os restaurantes enquanto a transacao durar. Tambem acelera consultas por restaurante.
 * ALGORITHM=INPLACE, LOCK=NONE: cria o indice sem bloquear leituras e escritas. Idempotente.
 */
return static function (PDO $db): void {
    $tabelas = [
        'avisos_loja_exibicoes', 'caixa_movimentos', 'combo_grupos', 'combo_itens', 'combo_opcoes', 'complemento_insumos',
        'desktop_agent_devices', 'ifood_acoes', 'pedido_eventos', 'pedido_item_complementos', 'pedido_itens', 'pedido_pagamentos',
        'produto_complemento_grupos', 'produto_insumos', 'produto_meio_sabores', 'produto_porcoes', 'suporte_mensagens',
    ];
    $existe = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $temIndice = $db->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = ? AND COLUMN_NAME = 'id_restaurante' AND SEQ_IN_INDEX = 1");
    foreach ($tabelas as $tabela) {
        $existe->execute([$tabela]);
        if ((int) $existe->fetchColumn() === 0) {
            continue;
        }
        $temIndice->execute([$tabela]);
        if ((int) $temIndice->fetchColumn() > 0) {
            continue;
        }
        $db->exec("ALTER TABLE `$tabela` ADD INDEX `idx_{$tabela}_rest` (id_restaurante), ALGORITHM=INPLACE, LOCK=NONE");
    }
};
