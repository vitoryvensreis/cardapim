<?php

declare(strict_types=1);

/**
 * Programa de influenciadores (docs/architecture/influenciadores.md). So cria tabelas novas; nada existente muda.
 * Dinheiro sempre em DECIMAL. O extrato (lancamentos) nunca e apagado: correcao e uma linha nova.
 * As chaves unicas sao a ultima barreira contra duplicar: 1 comissao por pedido, 1 fatura por restaurante e mes,
 * 1 saque por influenciador e mes.
 */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS influenciadores (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        usuario VARCHAR(30) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
        email VARCHAR(190) NOT NULL,
        senha_hash VARCHAR(255) NOT NULL,
        nome VARCHAR(120) NOT NULL,
        nascimento DATE NOT NULL,
        cpf_cifrado VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        cpf_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        cpf_final CHAR(2) CHARACTER SET ascii NOT NULL,
        cnpj CHAR(14) CHARACTER SET ascii NULL DEFAULT NULL,
        razao_social VARCHAR(140) NULL DEFAULT NULL,
        whatsapp VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        rede VARCHAR(160) NOT NULL,
        cep CHAR(8) CHARACTER SET ascii NOT NULL,
        logradouro VARCHAR(160) NOT NULL,
        numero VARCHAR(20) NOT NULL,
        complemento VARCHAR(80) NULL DEFAULT NULL,
        bairro VARCHAR(100) NOT NULL,
        cidade VARCHAR(100) NOT NULL,
        estado CHAR(2) CHARACTER SET ascii NOT NULL,
        pix_tipo ENUM('cpf','cnpj','email','celular','aleatoria') NULL DEFAULT NULL,
        pix_cifrada VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        pix_mudou_em DATETIME NULL DEFAULT NULL,
        status ENUM('pendente','aprovado','recusado','bloqueado') NOT NULL DEFAULT 'pendente',
        status_motivo VARCHAR(200) NULL DEFAULT NULL,
        email_confirmado_em DATETIME NULL DEFAULT NULL,
        codigo_hash CHAR(64) CHARACTER SET ascii NULL DEFAULT NULL,
        codigo_para VARCHAR(20) CHARACTER SET ascii NULL DEFAULT NULL,
        codigo_expira_em DATETIME NULL DEFAULT NULL,
        codigo_tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
        sessao_versao INT UNSIGNED NOT NULL DEFAULT 1,
        termos_em DATETIME NOT NULL,
        termos_ip VARCHAR(45) NULL DEFAULT NULL,
        ultimo_acesso_em DATETIME NULL DEFAULT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influenciadores_usuario (usuario),
        UNIQUE KEY uq_influenciadores_email (email),
        UNIQUE KEY uq_influenciadores_cpf (cpf_hash),
        UNIQUE KEY uq_influenciadores_whatsapp (whatsapp),
        KEY idx_influenciadores_status (status, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $oferta = "desconto_tipo ENUM('percentual','fixo') NOT NULL DEFAULT 'percentual',
        desconto_valor DECIMAL(10,2) NOT NULL DEFAULT 10.00,
        comissao_tipo ENUM('percentual','fixo') NOT NULL DEFAULT 'percentual',
        comissao_valor DECIMAL(10,2) NOT NULL DEFAULT 5.00,
        pedido_minimo DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        limite_usos INT UNSIGNED NULL DEFAULT NULL,
        um_por_cliente TINYINT(1) NOT NULL DEFAULT 0,
        teto_mensal DECIMAL(10,2) NULL DEFAULT NULL,
        vale_online TINYINT(1) NOT NULL DEFAULT 1,
        vale_loja TINYINT(1) NOT NULL DEFAULT 1";
    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_programas (
        id_restaurante BIGINT UNSIGNED NOT NULL,
        liberacao ENUM('padrao','liberado','bloqueado') NOT NULL DEFAULT 'padrao',
        ativo TINYINT(1) NOT NULL DEFAULT 0,
        $oferta,
        forma_cobranca ENUM('pix','boleto') NOT NULL DEFAULT 'pix',
        termos_em DATETIME NULL DEFAULT NULL,
        termos_por BIGINT UNSIGNED NULL DEFAULT NULL,
        termos_dados TEXT NULL DEFAULT NULL,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id_restaurante),
        CONSTRAINT fk_influ_programa_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_parcerias (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        id_influenciador BIGINT UNSIGNED NOT NULL,
        id_cupom BIGINT UNSIGNED NULL DEFAULT NULL,
        codigo VARCHAR(20) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
        status ENUM('pedido','proposta','ativa','pausada','encerrada','recusada') NOT NULL DEFAULT 'pedido',
        $oferta,
        pausada_adm TINYINT(1) NOT NULL DEFAULT 0,
        alerta VARCHAR(200) NULL DEFAULT NULL,
        motivo VARCHAR(200) NULL DEFAULT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influ_parceria (id_restaurante, id_influenciador),
        UNIQUE KEY uq_influ_parceria_cupom (id_cupom),
        KEY idx_influ_parceria_influenciador (id_influenciador, status),
        CONSTRAINT fk_influ_parceria_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id),
        CONSTRAINT fk_influ_parceria_influenciador FOREIGN KEY (id_influenciador) REFERENCES influenciadores (id),
        CONSTRAINT fk_influ_parceria_cupom FOREIGN KEY (id_cupom, id_restaurante) REFERENCES cupons (id, id_restaurante)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Comissao que valia em cada momento: a venda usa a do instante em que o cupom entrou no pedido.
    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_valores (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        id_parceria BIGINT UNSIGNED NOT NULL,
        comissao_tipo ENUM('percentual','fixo') NOT NULL,
        comissao_valor DECIMAL(10,2) NOT NULL,
        vale_de DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_influ_valores_restaurante (id_restaurante),
        KEY idx_influ_valores_parceria (id_parceria, vale_de, id),
        CONSTRAINT fk_influ_valores_parceria FOREIGN KEY (id_parceria) REFERENCES influenciador_parcerias (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_faturas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        competencia CHAR(7) CHARACTER SET ascii NOT NULL,
        comissoes DECIMAL(12,2) NOT NULL,
        taxa_plataforma DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        tarifa DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        total DECIMAL(12,2) NOT NULL,
        forma ENUM('pix','boleto') NOT NULL,
        status ENUM('aberta','pendente','paga','estornada','cancelada') NOT NULL DEFAULT 'aberta',
        vencimento DATE NOT NULL,
        ambiente VARCHAR(10) CHARACTER SET ascii NULL DEFAULT NULL,
        asaas_id VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        link VARCHAR(500) NULL DEFAULT NULL,
        erro VARCHAR(250) NULL DEFAULT NULL,
        tentado_em DATETIME NULL DEFAULT NULL,
        aviso TINYINT UNSIGNED NOT NULL DEFAULT 0,
        paga_em DATETIME NULL DEFAULT NULL,
        paga_por BIGINT UNSIGNED NULL DEFAULT NULL,
        observacao VARCHAR(200) NULL DEFAULT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influ_fatura (id_restaurante, competencia),
        UNIQUE KEY uq_influ_fatura_asaas (asaas_id),
        KEY idx_influ_fatura_status (status, vencimento),
        CONSTRAINT fk_influ_fatura_restaurante FOREIGN KEY (id_restaurante) REFERENCES restaurantes (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_lancamentos (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_restaurante BIGINT UNSIGNED NOT NULL,
        id_influenciador BIGINT UNSIGNED NOT NULL,
        id_parceria BIGINT UNSIGNED NOT NULL,
        id_pedido BIGINT UNSIGNED NULL DEFAULT NULL,
        id_fatura BIGINT UNSIGNED NULL DEFAULT NULL,
        tipo ENUM('comissao','contestacao','ajuste') NOT NULL,
        venda DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        valor DECIMAL(12,2) NOT NULL,
        taxa_plataforma DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        competencia CHAR(7) CHARACTER SET ascii NOT NULL,
        descricao VARCHAR(200) NOT NULL,
        contestacao ENUM('aberta','aceita','recusada') NULL DEFAULT NULL,
        contestacao_motivo VARCHAR(200) NULL DEFAULT NULL,
        id_user BIGINT UNSIGNED NULL DEFAULT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influ_lancamento_pedido (id_pedido, tipo),
        KEY idx_influ_lancamento_restaurante (id_restaurante, id_fatura, competencia),
        KEY idx_influ_lancamento_influenciador (id_influenciador, id),
        KEY idx_influ_lancamento_parceria (id_parceria, competencia),
        CONSTRAINT fk_influ_lancamento_parceria FOREIGN KEY (id_parceria) REFERENCES influenciador_parcerias (id),
        CONSTRAINT fk_influ_lancamento_fatura FOREIGN KEY (id_fatura) REFERENCES influenciador_faturas (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // mes_ativo fica vazio no saque recusado: o influenciador pode pedir de novo no mesmo mes.
    $db->exec("CREATE TABLE IF NOT EXISTS influenciador_saques (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        id_influenciador BIGINT UNSIGNED NOT NULL,
        competencia CHAR(7) CHARACTER SET ascii NOT NULL,
        mes_ativo CHAR(7) CHARACTER SET ascii NULL DEFAULT NULL,
        valor DECIMAL(12,2) NOT NULL,
        pix_tipo VARCHAR(12) CHARACTER SET ascii NOT NULL,
        pix_cifrada VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        status ENUM('pedido','pago','recusado') NOT NULL DEFAULT 'pedido',
        codigo_pix VARCHAR(80) CHARACTER SET ascii NULL DEFAULT NULL,
        motivo VARCHAR(200) NULL DEFAULT NULL,
        pedido_em DATETIME NOT NULL,
        decidido_em DATETIME NULL DEFAULT NULL,
        decidido_por BIGINT UNSIGNED NULL DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_influ_saque_mes (id_influenciador, mes_ativo),
        UNIQUE KEY uq_influ_saque_codigo (codigo_pix),
        KEY idx_influ_saque_status (status, id),
        CONSTRAINT fk_influ_saque_influenciador FOREIGN KEY (id_influenciador) REFERENCES influenciadores (id),
        CONSTRAINT chk_influ_saque_valor CHECK (valor > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
