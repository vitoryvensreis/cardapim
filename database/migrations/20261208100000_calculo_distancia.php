<?php

declare(strict_types=1);

/**
 * Forma de medir a distancia das faixas de entrega, escolhida por restaurante:
 * - trajeto (padrao): caminho pelas ruas (Google Routes) quando o ADM Master liga o Google; desligado, linha reta.
 *   E exatamente o comportamento anterior, entao nenhum restaurante muda ao aplicar esta migration.
 * - reta: sempre linha reta (Haversine), sem chamada paga; a tela mostra as faixas como circulos no mapa.
 * Somente aditiva: nenhuma linha existente e alterada.
 */
return static function (PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'restaurante_entrega_pagamento' AND COLUMN_NAME = 'calculo_distancia'");
    if ((int) $q->fetchColumn() === 0) {
        $db->exec("ALTER TABLE restaurante_entrega_pagamento
            ADD COLUMN calculo_distancia ENUM('trajeto', 'reta') NOT NULL DEFAULT 'trajeto' AFTER aceita_retirada");
    }
};
