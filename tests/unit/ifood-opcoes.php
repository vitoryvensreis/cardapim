<?php

declare(strict_types=1);

// Escolhas de um item do iFood (sem banco): sabores do Meio a Meio separados de tamanho, massa e borda,
// fracao de cada sabor, complementos e bordas baixando a ficha tecnica.
// php tests/unit/ifood-opcoes.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Modules\Catalog\MeioAMeio as M;
use Cardapim\Services\Ifood\OpcoesIfood as O;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};

// Grupo "Sabores" como sai de MeioAMeio::carregar().
$sabor = static fn (int $id, string $nome, ?string $codigo = null): array => ['id' => M::OFFSET + $id, 'id_produto' => $id, 'nome' => $nome,
    'codigo' => $codigo, 'ficha' => [], 'disponivel' => true, 'vendavel' => true];
$grupo = ['id' => M::OFFSET, 'nome' => 'Sabores', 'minimo' => 1, 'maximo' => 3, 'meio' => ['regra' => 'fracionado', 'base' => 0],
    'opcoes' => [$sabor(11, 'Calabresa', 'PZ-CAL'), $sabor(12, 'Frango com Catupiry'), $sabor(13, 'Portuguesa')]];
// Opcao como sai de PedidoIfood::itens().
$op = static fn (string $nome, ?string $codigo = null, string $grupo = '', string $tipo = '', ?int $qtd = 1): array =>
    ['nome' => $nome, 'codigo' => $codigo, 'grupo' => $grupo, 'tipo' => $tipo, 'quantidade' => $qtd];

// Sabores.
$r = O::sabores($grupo, [$op('Calabresa', 'PZ-CAL', 'Sabores'), $op('Portuguesa', null, 'Sabores')]);
$ok($r['sabores'] === [11 => 500, 13 => 500] && $r['resto'] === [] && $r['nao_reconhecidos'] === [], 'dois sabores: 0,5 de cada (codigo e nome)');

$r = O::sabores($grupo, [$op('Grande', 'DZ-M7', 'Tamanho', 'SIZE'), $op('Tradicional', 'DZ-MASSA', 'Massa', 'CRUST'),
    $op('Borda de Cheddar', 'DZ-C40', 'Borda', 'EDGE'), $op('1/2 Calabresa', null, 'Sabores', 'TOPPING'), $op('1/2 Frango com Catupiry', null, 'Sabores', 'TOPPING')]);
$ok($r['sabores'] === [11 => 500, 12 => 500], 'pizza oficial: tamanho e massa ignorados, sabores 1/2 + 1/2');
$ok(count($r['resto']) === 1 && $r['resto'][0]['nome'] === 'Borda de Cheddar', 'a borda volta para os complementos');

$r = O::sabores($grupo, [$op('Calabresa', 'dz-p11', 'Sabores', '', 2), $op('Frango com Catupiry', 'DZ-P12', 'Sabores')]);
$ok($r['sabores'] === [11 => 667, 12 => 333], '2x Calabresa + 1x Frango: 2/3 e 1/3');

$r = O::sabores($grupo, [$op('2/3 Calabresa'), $op('1/3 Portuguesa')]);
$ok($r['sabores'] === [11 => 667, 13 => 333], 'fracao no nome (2/3 e 1/3)');

$r = O::sabores($grupo, [$op('1/3 Calabresa'), $op('1/3 Portuguesa'), $op('1/3 Frango com Catupiry')]);
$ok(array_sum($r['sabores']) === 1000 && count($r['sabores']) === 3, 'tres sabores somam 1000');

$r = O::sabores($grupo, [$op('Calabresa', null, 'Sabores'), $op('Marguerita', null, 'Sabores')]);
$ok($r['sabores'] === [11 => 500] && $r['nao_reconhecidos'] === ['Marguerita'], 'sabor desconhecido: baixa so a parte reconhecida e avisa');

$r = O::sabores($grupo, [$op('Calabresa'), $op('Bacon extra', 'DZ-C9', 'Adicionais')]);
$ok($r['sabores'] === [11 => 1000] && count($r['resto']) === 1, 'adicional fora do grupo de sabores vai para o resto');

$r = O::sabores($grupo, [$op('Calabresa', null, 'Sabores', '', null)]);
$ok($r['sabores'] === [11 => 1000], 'quantidade quebrada (null) conta como 1');

$ok(O::sabores($grupo, [])['sabores'] === [], 'sem opcoes: nada');

// Complementos.
$ficha = static fn (int $insumo, string $qtd, int $controla = 1): array => ['id_insumo' => $insumo, 'quantidade' => $qtd, 'linha_controla_estoque' => $controla];
$grupos = [
    ['id' => M::OFFSET, 'meio' => ['regra' => 'fracionado'], 'opcoes' => [['id' => 99, 'nome' => 'Calabresa', 'codigo' => null, 'ficha' => [$ficha(1, '1.000')]]]],
    ['id' => 5, 'nome' => 'Borda', 'opcoes' => [['id' => 40, 'nome' => 'Borda de Cheddar', 'codigo' => null, 'ficha' => [$ficha(7, '0.080')]]]],
    ['id' => 6, 'nome' => 'Adicionais', 'opcoes' => [
        ['id' => 41, 'nome' => 'Bacon', 'codigo' => 'BAC', 'ficha' => [$ficha(8, '0.030'), $ficha(9, '0.010', 0)]],
        ['id' => 42, 'nome' => 'Catupiry', 'codigo' => null, 'ficha' => [$ficha(10, '0.050')]],
    ]],
    ['id' => 7, 'nome' => 'Extras', 'opcoes' => [['id' => 43, 'nome' => 'Catupiry', 'codigo' => null, 'ficha' => [$ficha(10, '0.050')]]]],
];
$r = O::complementos($grupos, [$op('Borda de Cheddar', 'DZ-C40', 'Borda')]);
$ok($r['insumos'] === [7 => 80] && $r['nao_reconhecidos'] === [], 'borda pelo codigo DZ-C baixa a ficha');

$r = O::complementos($grupos, [$op('Bacon', 'bac', '', '', 2)]);
$ok($r['insumos'] === [8 => 60, 9 => 0], 'codigo do complemento, quantidade 2, linha sem controle nao baixa');

$r = O::complementos($grupos, [$op('Catupiry')]);
$ok($r['insumos'] === [] && $r['nao_reconhecidos'] === ['Catupiry'], 'nome repetido em dois grupos: nao chuta, avisa');

$r = O::complementos($grupos, [$op('Calabresa')]);
$ok($r['insumos'] === [] && $r['nao_reconhecidos'] === ['Calabresa'], 'grupo do Meio a Meio nunca entra como complemento');

$r = O::complementos($grupos, [$op('Grande', 'DZ-M3', 'Tamanho', 'SIZE'), $op('Fina', null, 'Massa')]);
$ok($r['insumos'] === [] && $r['nao_reconhecidos'] === [], 'tamanho e massa: sem baixa e sem aviso');

$r = O::complementos([], [$op('Molho da casa')]);
$ok($r['nao_reconhecidos'] === ['Molho da casa'], 'sem grupos: devolve como nao reconhecido (quem chama decide se avisa)');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
