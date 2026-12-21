<?php

declare(strict_types=1);

/**
 * Promocoes das assinaturas (cupons do cadastro do restaurante), criadas em /painel/promocoes.
 * - promocoes: codigo do cupom, dias gratis, desconto (% ou R$) nas N primeiras faturas, validade, limite e situacao.
 * - promocao_planos: planos em que o cupom vale (sem linhas = todos os planos pagos).
 * - assinaturas: copia do beneficio no momento do cadastro (mudar a promocao depois nao altera quem ja usou)
 *   e quantas faturas ja receberam o desconto.
 * - assinatura_faturas.valor_original: valor cheio da fatura que recebeu desconto.
 * Idempotente: cada passo confere se ja foi aplicado.
 */
return static function (PDO $db): void {
    $tabelas = static fn (): array => $db->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
    $colunas = static function (string $tabela) use ($db): array {
        $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$tabela]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    };

    if (!in_array('promocoes', $tabelas(), true)) {
        $db->exec(<<<'SQL'
CREATE TABLE promocoes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome VARCHAR(80) NOT NULL,
    codigo VARCHAR(30) NOT NULL,
    dias_gratis SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    desconto_tipo ENUM('nenhum', 'percentual', 'valor') NOT NULL DEFAULT 'nenhum',
    desconto_valor DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    desconto_faturas TINYINT UNSIGNED NOT NULL DEFAULT 0,
    valida_ate DATE NULL DEFAULT NULL,
    limite_usos INT UNSIGNED NULL DEFAULT NULL,
    usos INT UNSIGNED NOT NULL DEFAULT 0,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_por BIGINT UNSIGNED NULL DEFAULT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_promocoes_codigo (codigo),
    KEY idx_promocoes_ativo (ativo, valida_ate),
    CONSTRAINT chk_promocoes_dias CHECK (dias_gratis <= 365),
    CONSTRAINT chk_promocoes_desconto CHECK (
        (desconto_tipo = 'nenhum' AND desconto_valor = 0 AND desconto_faturas = 0)
        OR (desconto_tipo = 'percentual' AND desconto_valor > 0 AND desconto_valor <= 90 AND desconto_faturas BETWEEN 1 AND 24)
        OR (desconto_tipo = 'valor' AND desconto_valor > 0 AND desconto_faturas BETWEEN 1 AND 24)
    ),
    CONSTRAINT chk_promocoes_beneficio CHECK (dias_gratis > 0 OR desconto_tipo <> 'nenhum'),
    CONSTRAINT chk_promocoes_usos CHECK (limite_usos IS NULL OR limite_usos >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    if (!in_array('promocao_planos', $tabelas(), true)) {
        $db->exec(<<<'SQL'
CREATE TABLE promocao_planos (
    id_promocao BIGINT UNSIGNED NOT NULL,
    plano_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id_promocao, plano_id),
    KEY idx_promocao_planos_plano (plano_id),
    CONSTRAINT fk_promocao_planos_promocao FOREIGN KEY (id_promocao) REFERENCES promocoes (id) ON DELETE CASCADE,
    CONSTRAINT fk_promocao_planos_plano FOREIGN KEY (plano_id) REFERENCES planos (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    if (!in_array('id_promocao', $colunas('assinaturas'), true)) {
        $db->exec(<<<'SQL'
ALTER TABLE assinaturas
    ADD COLUMN id_promocao BIGINT UNSIGNED NULL DEFAULT NULL AFTER cobranca_erro,
    ADD COLUMN promo_desconto_tipo ENUM('nenhum', 'percentual', 'valor') NOT NULL DEFAULT 'nenhum' AFTER id_promocao,
    ADD COLUMN promo_desconto_valor DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER promo_desconto_tipo,
    ADD COLUMN promo_desconto_faturas TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER promo_desconto_valor,
    ADD COLUMN promo_faturas_usadas TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER promo_desconto_faturas,
    ADD KEY idx_assinaturas_promocao (id_promocao),
    ADD CONSTRAINT fk_assinaturas_promocao FOREIGN KEY (id_promocao) REFERENCES promocoes (id)
SQL);
    }

    if (!in_array('valor_original', $colunas('assinatura_faturas'), true)) {
        $db->exec('ALTER TABLE assinatura_faturas ADD COLUMN valor_original DECIMAL(10, 2) NULL DEFAULT NULL AFTER valor');
    }
};
