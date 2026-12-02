<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/app.php';
$db = \Cardapim\Core\Database::connect();
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    throw new RuntimeException('Fixture exclusiva do CI.');
}
$q = $db->prepare('SELECT id FROM restaurantes WHERE slug = ?');
$q->execute([$argv[1] ?? '']);
$r = (int) $q->fetchColumn();
if ($r < 1) throw new RuntimeException('Restaurante de teste inexistente.');
$nome = 'CI Encomenda ' . ($argv[2] ?? '') . ' ' . bin2hex(random_bytes(3));
$db->beginTransaction();
$db->prepare('INSERT INTO insumos (id_restaurante, nome, unidade, estoque_atual, estoque_minimo, custo_unitario, ativo) VALUES (?, ?, ?, 0, 0, 1, 1)')->execute([$r, $nome, 'un']);
$i = (int) $db->lastInsertId();
$db->prepare('INSERT INTO produtos (id_restaurante, nome, preco, controla_estoque, permite_agendamento, agendamento_antecedencia_minutos, agendamento_prazo_maximo_minutos, vende_delivery) VALUES (?, ?, 10, 1, 1, 60, 43200, 1)')->execute([$r, $nome]);
$p = (int) $db->lastInsertId();
$db->prepare('INSERT INTO produto_insumos (id_restaurante, id_produto, id_insumo, quantidade) VALUES (?, ?, ?, 1)')->execute([$r, $p, $i]);
$db->commit();
echo "$p $i\n";
