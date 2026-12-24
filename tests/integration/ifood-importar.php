<?php

declare(strict_types=1);

// Integracao (MySQL): pedido do iFood com pizza Meio a Meio no formato oficial (tamanho, massa, borda, sabores),
// sabores com fracoes diferentes, sabor desconhecido e complemento. Confere o valor gravado e a baixa de estoque.
// A importacao abre a propria transacao, entao este teste grava num restaurante proprio e apaga tudo no final.
// php tests/integration/ifood-importar.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Catalog\MeioAMeio;
use Cardapim\Repositories\Estoque\ComplementoRepository;
use Cardapim\Services\Ifood\ImportarPedidoIfood;
use Cardapim\Shared\Esquema;

$db = Database::connect();
$exigir = static function (bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException($msg);
    }
    echo "  ok  $msg\n";
};
$id = static fn (): int => (int) $db->lastInsertId();
$saldo = static function (int $insumo) use ($db): string {
    $q = $db->prepare('SELECT estoque_atual FROM insumos WHERE id = ?');
    $q->execute([$insumo]);
    return (string) $q->fetchColumn();
};
$estoque = static function (int $insumo, string $esperado, string $msg) use ($saldo, $exigir): void {
    $atual = $saldo($insumo);
    $exigir($atual === $esperado, $msg . ($atual === $esperado ? '' : " (saldo $atual, esperado $esperado)"));
};

Esquema::esquecer();
if (!MeioAMeio::ativo($db) || !Esquema::tem($db, 'complementos')) {
    throw new RuntimeException('Migracoes do Meio a Meio e dos complementos nao aplicadas.');
}

$sufixo = (string) random_int(100000, 999999);
$planId = (int) $db->query('SELECT id FROM planos ORDER BY id LIMIT 1')->fetchColumn();
$db->prepare('INSERT INTO restaurantes (nome, slug, plano_id, status_rest) VALUES (?, ?, ?, ?)')
    ->execute(['CI iFood Importar', 'ci-ifood-importar-' . $sufixo, $planId, 'ativo']);
$rest = $id();

try {
    $ins = $db->prepare('INSERT INTO insumos (id_restaurante, nome, unidade, estoque_atual, estoque_minimo, ativo) VALUES (?, ?, ?, ?, 0, 1)');
    $ins->execute([$rest, 'Calabresa', 'kg', '10.000']);
    $insCalabresa = $id();
    $ins->execute([$rest, 'Frango', 'kg', '10.000']);
    $insFrango = $id();
    $ins->execute([$rest, 'Cheddar', 'kg', '10.000']);
    $insCheddar = $id();

    $prod = $db->prepare('INSERT INTO produtos (id_restaurante, nome, preco, controla_estoque, disponivel) VALUES (?, ?, ?, ?, 1)');
    $ficha = $db->prepare('INSERT INTO produto_insumos (id_restaurante, id_produto, id_insumo, quantidade) VALUES (?, ?, ?, ?)');
    $prod->execute([$rest, 'Calabresa', '40.00', 1]); // sabor com o mesmo nome do iFood
    $calabresa = $id();
    $ficha->execute([$rest, $calabresa, $insCalabresa, '0.200']);
    $prod->execute([$rest, 'Frango', '44.00', 1]);
    $frango = $id();
    $ficha->execute([$rest, $frango, $insFrango, '0.300']);
    $prod->execute([$rest, 'Pizza Meio a Meio', '0.00', 0]);
    $meio = $id();
    $db->prepare('INSERT INTO produto_meio_a_meio (id_produto, id_restaurante, minimo, maximo, regra) VALUES (?, ?, 1, 2, ?)')->execute([$meio, $rest, 'fracionado']);
    $sab = $db->prepare('INSERT INTO produto_meio_sabores (id_produto, id_sabor, id_restaurante) VALUES (?, ?, ?)');
    $sab->execute([$meio, $calabresa, $rest]);
    $sab->execute([$meio, $frango, $rest]);

    // Borda como complemento do produto, com ficha.
    $repo = new ComplementoRepository($db);
    $grupoBorda = $repo->criarGrupo($rest, 'Borda', 0, 1, 1);
    $bordaCheddar = $repo->criarOpcao($rest, $grupoBorda, ['nome' => 'Borda de Cheddar', 'descricao' => null, 'preco' => '8.00', 'codigo' => null, 'imagem_path' => null, 'disponivel' => 1, 'ordem' => 0]);
    $repo->salvarFicha($rest, $bordaCheddar, [$insCheddar => '0.050']);
    $repo->salvarGruposDoProduto($rest, $meio, [$grupoBorda]);

    // Item do iFood ja ligado ao produto Meio a Meio.
    $agora = date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO ifood_itens (id_restaurante, ifood_item_id, nome, id_produto, vinculo, visto_em, criado_em, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$rest, 'ci-pizza', 'Pizza Grande', $meio, 'manual', $agora, $agora, $agora]);

    $pedido = static function (string $idPedido, array $opcoes, int $qtd, float $unit) : array {
        $total = round($unit * $qtd, 2);
        return [
            'id' => $idPedido, 'displayId' => substr($idPedido, -4), 'orderType' => 'TAKEOUT', 'orderTiming' => 'IMMEDIATE', 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'customer' => ['name' => 'Cliente CI'],
            'items' => [['id' => 'ci-pizza', 'name' => 'Pizza Grande', 'unit' => 'UN', 'quantity' => $qtd, 'unitPrice' => $unit, 'optionsPrice' => 0, 'totalPrice' => $total, 'options' => $opcoes]],
            'total' => ['subTotal' => $total, 'deliveryFee' => 0, 'benefits' => 0, 'additionalFees' => 0, 'orderAmount' => $total],
            'payments' => ['prepaid' => $total, 'pending' => 0, 'methods' => [['method' => 'CREDIT', 'type' => 'ONLINE', 'prepaid' => true, 'value' => $total]]],
            'takeout' => ['mode' => 'DEFAULT'],
        ];
    };
    $op = static fn (string $nome, string $grupo, string $tipo, ?string $codigo = null, int $qtd = 1): array =>
        ['name' => $nome, 'groupName' => $grupo, 'type' => $tipo, 'externalCode' => $codigo, 'quantity' => $qtd, 'unitPrice' => 0, 'price' => 0];
    $avisos = static function (int $idPedido) use ($db): array {
        $q = $db->prepare('SELECT ifood_dados FROM pedidos WHERE id = ?');
        $q->execute([$idPedido]);
        return json_decode((string) $q->fetchColumn(), true)['avisos'] ?? [];
    };

    $imp = new ImportarPedidoIfood($db, $rest);

    // 1) 2 pizzas meia Calabresa / meia Frango, com tamanho, massa e borda: estoque de cada sabor pela metade, borda x2.
    $r = $imp->importar($pedido('ci-imp-' . $sufixo . '-1', [
        $op('Grande', 'Tamanho', 'SIZE'), $op('Tradicional', 'Massa', 'CRUST'), $op('Borda de Cheddar', 'Borda', 'EDGE', 'DZ-C' . $bordaCheddar),
        $op('1/2 Calabresa', 'Sabores', 'TOPPING'), $op('1/2 Frango', 'Sabores', 'TOPPING', 'DZ-P' . $frango),
    ], 2, 52.0), false);
    $exigir($r['novo'], 'pedido 1 gravado');
    $q = $db->prepare('SELECT total FROM pedidos WHERE id = ?');
    $q->execute([$r['id']]);
    $exigir((string) $q->fetchColumn() === '104.00', 'valor igual ao do iFood (2 x 52,00)');
    $estoque($insCalabresa, '9.800', 'Calabresa: 2 x 0,5 x 0,200 kg');
    $estoque($insFrango, '9.700', 'Frango: 2 x 0,5 x 0,300 kg');
    $estoque($insCheddar, '9.900', 'Borda de Cheddar: 2 x 0,050 kg');
    $exigir($avisos($r['id']) === [], 'sem aviso quando tudo foi reconhecido');

    // 2) 2x Calabresa + 1x Frango numa pizza: 2/3 e 1/3.
    $r = $imp->importar($pedido('ci-imp-' . $sufixo . '-2', [
        $op('Calabresa', 'Sabores', 'TOPPING', null, 2), $op('Frango', 'Sabores', 'TOPPING'),
    ], 1, 50.0), false);
    $estoque($insCalabresa, '9.667', 'Calabresa: 0,667 x 0,200 kg (arredondado ao grama)');
    $estoque($insFrango, '9.600', 'Frango: 0,333 x 0,300 kg');

    // 3) Sabor que nao existe aqui: o pedido entra, baixa a parte conhecida e avisa.
    $r = $imp->importar($pedido('ci-imp-' . $sufixo . '-3', [
        $op('1/2 Calabresa', 'Sabores', 'TOPPING'), $op('1/2 Marguerita', 'Sabores', 'TOPPING'),
    ], 1, 45.0), false);
    $exigir($r['novo'], 'pedido com sabor desconhecido entra');
    $estoque($insCalabresa, '9.567', 'Calabresa: so a metade dela');
    $exigir(count(array_filter($avisos($r['id']), static fn (string $a): bool => str_contains($a, 'Marguerita'))) === 1, 'aviso cita o sabor sem ligacao');

    // 4) O mesmo pedido de novo (evento repetido): nao grava nem baixa duas vezes.
    $r = $imp->importar($pedido('ci-imp-' . $sufixo . '-3', [$op('1/2 Calabresa', 'Sabores', 'TOPPING')], 1, 45.0), false);
    $exigir(!$r['novo'] && $saldo($insCalabresa) === '9.567', 'pedido repetido nao baixa de novo');

    // 5) Formato REAL do iFood (pedido #7732 de 24/12/2026): cada tamanho vem com id fora do cardapio, nome trocado em
    //    pedido de teste, massa e borda numa opcao so e o sabor repetido em duas linhas. Valor = sabor mais caro.
    $real = static function (string $fim, string $nome, array $opcoes, float $valor) use ($pedido, $sufixo): array {
        $p = $pedido('ci-imp-' . $sufixo . '-' . $fim, $opcoes, 1, $valor);
        $p['items'][0]['id'] = 'ci-fora-do-cardapio-' . $fim;
        $p['items'][0]['name'] = $nome;
        return $p;
    };
    $produtoGravado = static function (int $idPedido) use ($db): ?int {
        $q = $db->prepare('SELECT id_produto FROM pedido_itens WHERE id_pedido = ?');
        $q->execute([$idPedido]);
        $v = $q->fetchColumn();
        return $v === null || $v === false ? null : (int) $v;
    };
    $massa = $op('Massa Tradicional + Borda Tradicional', 'Escolha a sua Preferência', '');
    $r = $imp->importar($real('5', 'PEDIDO DE TESTE - NÃO ENTREGAR', [$massa,
        $op('1/3 Calabresa', 'Escolha um sabor', ''), $op('1/3 Frango', 'Escolha o segundo sabor', ''), $op('1/3 Frango', 'Escolha o terceiro sabor', '')], 54.0), false);
    $exigir($produtoGravado($r['id']) === $meio, 'pizza sem ligacao reconhecida pelos sabores');
    $estoque($insCalabresa, '9.500', 'Calabresa: 0,333 x 0,200 kg');
    $estoque($insFrango, '9.400', 'Frango em duas linhas: 0,667 x 0,300 kg');
    $exigir($avisos($r['id']) === [], 'massa e borda tradicionais nao geram aviso');

    // 6) Borda recheada junto com a massa: baixa a ficha da borda.
    $antes = $saldo($insCheddar);
    $r = $imp->importar($real('6', 'Pizzas MÉDIA (6 PEDAÇOS)', [$op('Massa Tradicional + Borda Cheddar', 'Escolha a sua Preferência', ''), $op('Calabresa', 'Escolha um sabor', '')], 48.0), false);
    $estoque($insCheddar, number_format((float) $antes - 0.05, 3, '.', ''), 'Borda Cheddar na opcao da massa: 0,050 kg');
    $exigir($avisos($r['id']) === [], 'pizza de um sabor com borda, sem aviso');

    // 7) Lanche com complemento de mesmo nome de um sabor NAO vira pizza.
    $r = $imp->importar($real('7', 'Sanduíche CI', [$op('Frango', 'Adicionais', '')], 20.0), false);
    $exigir($produtoGravado($r['id']) === null && count($avisos($r['id'])) === 1 && str_contains($avisos($r['id'])[0], 'Sem produto ligado'), 'lanche continua sem ligacao, com o aviso de sempre');

    // 7b) Pedidos reais #8339 e #8106 (24/12/2026): em pedido de teste TODO item se chama "PEDIDO DE TESTE - NAO ENTREGAR".
    //     A pizza inteira que chega depois de um combo nao pode ser confundida com ele.
    $prod->execute([$rest, 'Combo CI', '40.00', 0]);
    $combo = $id();
    $db->prepare('INSERT INTO combos (id_produto, id_restaurante, maximo) VALUES (?, ?, NULL)')->execute([$combo, $rest]);
    $db->prepare('INSERT INTO combo_itens (id_combo, id_produto, id_restaurante, quantidade) VALUES (?, ?, ?, 1)')->execute([$combo, $frango, $rest]);
    $db->prepare('INSERT INTO ifood_itens (id_restaurante, ifood_item_id, nome, id_produto, vinculo, visto_em, criado_em, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$rest, 'ci-combo', 'Combo CI', $combo, 'manual', $agora, $agora, $agora]);
    $antes = $saldo($insFrango);
    $pc = $real('7b', 'PEDIDO DE TESTE - NÃO ENTREGAR', [], 40.0);
    $pc['items'][0]['id'] = 'ci-combo';
    $r = $imp->importar($pc, false);
    $estoque($insFrango, number_format((float) $antes - 0.3, 3, '.', ''), 'combo de teste baixa o item incluso');
    $r = $imp->importar($real('7c', 'PEDIDO DE TESTE - NÃO ENTREGAR', [$massa, $op('Frango', 'Escolha um sabor', '', 'DZ-S' . $meio . '-' . $frango)], 34.0), false);
    $exigir($produtoGravado($r['id']) === $meio && $avisos($r['id']) === [], 'pizza inteira de teste depois do combo: reconhecida como pizza');
    $estoque($insFrango, number_format((float) $antes - 0.6, 3, '.', ''), 'pizza inteira baixa o sabor inteiro');
    // Pedido real #1474: o item da pizza ja estava gravado com a ligacao errada (combo), feita sozinha por um pedido anterior.
    // Os sabores valem mais que uma ligacao automatica, a ligacao e corrigida e nao depende do nome do grupo.
    $gravarItem = $db->prepare('INSERT INTO ifood_itens (id_restaurante, ifood_item_id, nome, id_produto, vinculo, visto_em, criado_em, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $gravarItem->execute([$rest, 'ci-fora-do-cardapio-7e', 'PEDIDO DE TESTE - NÃO ENTREGAR', $combo, 'automatico', $agora, $agora, $agora]);
    $antes = $saldo($insFrango);
    $r = $imp->importar($real('7e', 'PEDIDO DE TESTE - NÃO ENTREGAR', [$op('Massa Tradicional + Borda Tradicional', '', ''), $op('Frango', '', '')], 36.0), false);
    $exigir($produtoGravado($r['id']) === $meio && $avisos($r['id']) === [], 'ligacao automatica errada: os sabores mandam');
    $estoque($insFrango, number_format((float) $antes - 0.3, 3, '.', ''), 'sabor inteiro baixado');
    $q = $db->prepare('SELECT id_produto FROM ifood_itens WHERE id_restaurante = ? AND ifood_item_id = ?');
    $q->execute([$rest, 'ci-fora-do-cardapio-7e']);
    $exigir((int) $q->fetchColumn() === $meio, 'ligacao errada corrigida no cadastro');
    // Ligacao feita pelo gerente continua valendo.
    $gravarItem->execute([$rest, 'ci-fora-do-cardapio-7f', 'Pizza da casa', $frango, 'manual', $agora, $agora, $agora]);
    $r = $imp->importar($real('7f', 'Pizza da casa', [$massa, $op('Calabresa', 'Escolha um sabor', '')], 36.0), false);
    $exigir($produtoGravado($r['id']) === $frango, 'ligacao manual do gerente e respeitada');
    // Combo com escolha que nao existe aqui: entra numa linha so e avisa que os itens nao baixaram.
    $pc = $real('7d', 'Combo CI', [$op('Molho estranho', 'Molhos', '', 'X-1')], 40.0);
    $pc['items'][0]['id'] = 'ci-combo';
    $r = $imp->importar($pc, false);
    $exigir(str_contains(implode(' ', $avisos($r['id'])), 'Combo não separado'), 'combo com escolha desconhecida avisa');

    // 8) Dois Meio a Meio com os mesmos sabores (um por tamanho): decide pelo nome; na duvida, nao adivinha.
    $prod->execute([$rest, 'Pizza Meio a Meio Grande', '0.00', 0]);
    $meioG = $id();
    $db->prepare('INSERT INTO produto_meio_a_meio (id_produto, id_restaurante, minimo, maximo, regra) VALUES (?, ?, 1, 2, ?)')->execute([$meioG, $rest, 'maior']);
    $sab->execute([$meioG, $calabresa, $rest]);
    $sab->execute([$meioG, $frango, $rest]);
    $sabores = [$op('1/2 Calabresa', 'Escolha um sabor', ''), $op('1/2 Frango', 'Escolha o segundo sabor', '')];
    $r = $imp->importar($real('8', 'Pizza Meio a Meio Grande 2 SABORES (8 PEDAÇOS)', $sabores, 54.0), false);
    $exigir($produtoGravado($r['id']) === $meioG, 'dois tamanhos: usa o de nome mais completo');
    $antes = $saldo($insCalabresa);
    $r = $imp->importar($real('9', 'PEDIDO DE TESTE - NÃO ENTREGAR', $sabores, 54.0), false);
    $exigir($produtoGravado($r['id']) === null && $saldo($insCalabresa) === $antes && str_contains($avisos($r['id'])[0] ?? '', 'Pizza sem ligação'), 'em duvida entre dois: nao baixa e avisa');
} finally {
    // Limpa o restaurante de teste (ordem das chaves estrangeiras).
    foreach (['outbox_eventos', 'pedido_eventos', 'pedido_itens', 'ifood_acoes'] as $tabela) {
        try {
            $db->prepare("DELETE FROM $tabela WHERE id_restaurante = ?")->execute([$rest]);
        } catch (PDOException) {
        }
    }
    foreach (['pedidos', 'ifood_itens', 'produto_complemento_grupos', 'complemento_insumos', 'complemento_opcoes', 'complemento_grupos', 'complementos',
        'combo_itens', 'combos', 'produto_meio_sabores', 'produto_meio_a_meio', 'produto_insumos', 'produtos', 'insumos'] as $tabela) {
        try {
            $db->prepare("DELETE FROM $tabela WHERE id_restaurante = ?")->execute([$rest]);
        } catch (PDOException) {
        }
    }
    try {
        $db->prepare('DELETE FROM restaurantes WHERE id = ?')->execute([$rest]);
    } catch (PDOException) {
        // Sobra de teste num banco de CI descartavel: nao mascara o resultado acima.
    }
}
echo "iFood: pedido com Meio a Meio, borda e sabores reconhecido; valor e estoque conferidos.\n";
