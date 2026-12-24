<?php

declare(strict_types=1);

/**
 * Custos das APIs (painel do adm): uso por dia, API, recurso e loja, e precos com vigencia por mes. So cria tabelas.
 * "loja" (e nao id_restaurante) de proposito: o gasto continua no historico depois que a loja e excluida; 0 = plataforma.
 * O uso da IA que ja estava em bot_mensagens entra no historico; das outras APIs a contagem comeca agora.
 */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS api_precos (
        mes CHAR(7) CHARACTER SET ascii NOT NULL,
        item VARCHAR(110) CHARACTER SET ascii NOT NULL,
        valor DECIMAL(14,6) NOT NULL DEFAULT 0,
        valor_saida DECIMAL(14,6) NOT NULL DEFAULT 0,
        franquia INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (mes, item)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $q = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_uso'");
    if ((int) $q->fetchColumn() > 0) {
        return;
    }
    $db->exec("CREATE TABLE api_uso (
        dia DATE NOT NULL,
        api VARCHAR(20) CHARACTER SET ascii NOT NULL,
        recurso VARCHAR(80) CHARACTER SET ascii NOT NULL,
        loja BIGINT UNSIGNED NOT NULL DEFAULT 0,
        chamadas INT UNSIGNED NOT NULL DEFAULT 0,
        erros INT UNSIGNED NOT NULL DEFAULT 0,
        entrada BIGINT UNSIGNED NOT NULL DEFAULT 0,
        saida BIGINT UNSIGNED NOT NULL DEFAULT 0,
        segundos INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (dia, api, recurso, loja)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("INSERT IGNORE INTO api_uso (dia, api, recurso, loja, chamadas, entrada, saida)
        SELECT DATE(criado_em), IF(modelo LIKE 'gemini%', 'gemini', 'groq'), modelo, id_restaurante, COUNT(*), SUM(tokens_entrada), SUM(tokens_saida)
        FROM bot_mensagens WHERE autor = 'bot' AND tokens_entrada > 0 AND modelo REGEXP '^[A-Za-z0-9._/:-]{1,60}$' GROUP BY 1, 2, 3, 4");
    $db->prepare("INSERT IGNORE INTO configuracoes (chave, valor, tipo, descricao) VALUES ('api_custos_desde', ?, 'texto', 'Dia em que a contagem de uso das APIs comecou')")->execute([date('Y-m-d')]);
};
