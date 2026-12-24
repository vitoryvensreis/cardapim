<?php

declare(strict_types=1);

/**
 * Preco proprio de um produto no iFood (Integracoes > iFood > Publicar). Sem linha = segue a regra da loja (PrecoIfood).
 * So cria a tabela: nada muda nas lojas que nao usam o iFood. Sai junto quando o produto e apagado.
 */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS ifood_precos (
        id_restaurante BIGINT UNSIGNED NOT NULL,
        id_produto BIGINT UNSIGNED NOT NULL,
        preco DECIMAL(10,2) NOT NULL,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id_restaurante, id_produto),
        KEY idx_ifood_precos_produto (id_produto, id_restaurante),
        CONSTRAINT fk_ifood_precos_produto FOREIGN KEY (id_produto, id_restaurante) REFERENCES produtos (id, id_restaurante) ON DELETE CASCADE,
        CONSTRAINT chk_ifood_precos_preco CHECK (preco > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
