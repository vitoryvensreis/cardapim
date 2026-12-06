<?php

declare(strict_types=1);

// Apoio de tests/http/isolamento.sh (somente banco de CI/local).
//   php tests/http/isolamento-ci.php alvos   -> linhas "chave=valor" com registros do restaurante modelo
//   php tests/http/isolamento-ci.php estado  -> retrato (JSON) dos mesmos registros, para comparar antes/depois
require dirname(__DIR__, 2) . '/bootstrap/app.php';

$db = \Cardapim\Core\Database::connect();
$idRest = static function (string $slug) use ($db): int {
    $q = $db->prepare('SELECT id FROM restaurantes WHERE slug = ?');
    $q->execute([$slug]);
    return (int) $q->fetchColumn();
};
$a = $idRest('restaurante-modelo-cardapim');
$b = $idRest('ci-outro-restaurante');
if ($a === 0 || $b === 0) {
    fwrite(STDERR, "Restaurantes de CI ausentes (rode tests/http/criar-contas-ci.php).\n");
    exit(1);
}
$um = static function (string $sql, array $p) use ($db): ?array {
    $q = $db->prepare($sql);
    $q->execute($p);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};
// Nome so com letras/numeros/espaco (aparece igual no HTML) e que NAO exista no outro restaurante.
$alvos = [
    'produto' => $um("SELECT id, nome FROM produtos WHERE id_restaurante = ? AND nome REGEXP '^[A-Za-z0-9 ]{4,}$'
        AND nome NOT IN (SELECT nome FROM produtos WHERE id_restaurante = ?) ORDER BY id LIMIT 1", [$a, $b]),
    'insumo' => $um("SELECT id, nome FROM insumos WHERE id_restaurante = ? AND excluido_em IS NULL AND nome REGEXP '^[A-Za-z0-9 ]{4,}$'
        AND nome NOT IN (SELECT nome FROM insumos WHERE id_restaurante = ?) ORDER BY id LIMIT 1", [$a, $b]),
    'grupo' => $um("SELECT id, nome FROM complemento_grupos WHERE id_restaurante = ? AND nome REGEXP '^[A-Za-z0-9 ]{4,}$'
        AND nome NOT IN (SELECT nome FROM complemento_grupos WHERE id_restaurante = ?) ORDER BY id LIMIT 1", [$a, $b]),
    'cupom' => $um("SELECT id, codigo AS nome FROM cupons WHERE id_restaurante = ? AND codigo REGEXP '^[A-Za-z0-9]{4,}$' ORDER BY id LIMIT 1", [$a]),
    'equipe' => $um("SELECT id, usuario AS nome FROM `user` WHERE id_restaurante = ? AND usuario = 'ci_garcom'", [$a]),
    'comanda' => $um("SELECT id, id AS nome FROM pedidos WHERE id_restaurante = ? AND tipo IN ('mesa', 'balcao') ORDER BY id DESC LIMIT 1", [$a]),
    'delivery' => $um("SELECT id, id AS nome FROM pedidos WHERE id_restaurante = ? AND tipo IN ('entrega', 'retirada') ORDER BY id DESC LIMIT 1", [$a]),
];

if (($argv[1] ?? '') === 'alvos') {
    foreach ($alvos as $chave => $linha) {
        echo $chave . '_id=' . ($linha['id'] ?? '') . "\n";
        echo $chave . '_nome=' . ($linha['nome'] ?? '') . "\n";
    }
    exit(0);
}
if (($argv[1] ?? '') === 'estado') {
    $estado = [];
    $ler = static function (string $sql, ?array $alvo) use ($um): ?array {
        return $alvo === null ? null : $um($sql, [(int) $alvo['id']]);
    };
    $estado['produto'] = $ler('SELECT nome, ativo FROM produtos WHERE id = ?', $alvos['produto']);
    $estado['insumo'] = $ler('SELECT nome, ativo, excluido_em FROM insumos WHERE id = ?', $alvos['insumo']);
    $estado['grupo'] = $ler('SELECT nome, ativo FROM complemento_grupos WHERE id = ?', $alvos['grupo']);
    $estado['cupom'] = $ler('SELECT codigo, ativo FROM cupons WHERE id = ?', $alvos['cupom']);
    $estado['equipe'] = $ler('SELECT usuario, ativo, senha_hash, excluido_em FROM `user` WHERE id = ?', $alvos['equipe']);
    $estado['comanda'] = $ler('SELECT status, cliente_nome, comanda_nome, total FROM pedidos WHERE id = ?', $alvos['comanda']);
    $estado['delivery'] = $ler('SELECT status, total, forma_pagamento FROM pedidos WHERE id = ?', $alvos['delivery']);
    echo json_encode($estado, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
fwrite(STDERR, "Uso: php tests/http/isolamento-ci.php alvos|estado\n");
exit(1);
