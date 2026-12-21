<?php

declare(strict_types=1);

// Conferencia read-only das promocoes das assinaturas (CI e deploy).
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') {
    fwrite(STDERR, "Uso: php8.4 database/verify-promocoes.php --verify\n");
    exit(2);
}
require dirname(__DIR__) . '/bootstrap/app.php';
try {
    $db = \Cardapim\Core\Database::connect();
    $esperado = [
        'promocoes' => ['id', 'nome', 'codigo', 'dias_gratis', 'desconto_tipo', 'desconto_valor', 'desconto_faturas', 'valida_ate',
            'limite_usos', 'usos', 'ativo', 'criado_por', 'criado_em', 'atualizado_em'],
        'promocao_planos' => ['id_promocao', 'plano_id'],
        'assinaturas' => ['id_promocao', 'promo_desconto_tipo', 'promo_desconto_valor', 'promo_desconto_faturas', 'promo_faturas_usadas'],
        'assinatura_faturas' => ['valor_original'],
    ];
    foreach ($esperado as $tabela => $colunas) {
        $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$tabela]);
        $faltam = array_diff($colunas, $q->fetchAll(PDO::FETCH_COLUMN));
        if ($faltam !== []) {
            throw new RuntimeException("Faltam colunas em $tabela: " . implode(', ', $faltam));
        }
    }
    $q = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'promocoes' AND INDEX_NAME = 'uq_promocoes_codigo' AND NON_UNIQUE = 0");
    if ((int) $q->fetchColumn() !== 1) {
        throw new RuntimeException('O codigo da promocao precisa ser unico.');
    }
    echo "Promocoes confirmadas.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Promocoes: falha de verificacao: ' . $e->getMessage() . "\n");
    exit(1);
}
