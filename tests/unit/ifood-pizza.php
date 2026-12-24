<?php

declare(strict_types=1);

// Meio a Meio como pizza do iFood (sem banco): quatro grupos, precos pela regra, bordas, codigos unicos, avisos e volta do pedido.
// php tests/unit/ifood-pizza.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\OpcoesIfood;
use Cardapim\Services\Ifood\PizzaIfood as P;
use Cardapim\Services\Ifood\PrecoIfood;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};

$sabor = static fn (int $id, string $nome, int $centavos, bool $vende = true): array => ['id' => 9000 + $id, 'id_produto' => $id, 'nome' => $nome, 'descricao' => '',
    'sabor_centavos' => $centavos, 'codigo' => null, 'imagem_path' => null, 'vendavel' => $vende];
$meio = static fn (string $regra, int $min = 1, int $max = 2): array => ['id' => 9000, 'nome' => 'Sabores', 'minimo' => $min, 'maximo' => $max, 'meio' => ['regra' => $regra, 'base' => 6000],
    'opcoes' => [$sabor(11, 'Calabresa', 4000), $sabor(12, 'Frango', 5000, false)]];
$borda = ['id' => 5, 'nome' => 'Bordas', 'minimo' => 0, 'maximo' => 1, 'opcoes' => [['id' => 71, 'nome' => 'Borda de cheddar', 'descricao' => null, 'preco' => '8.00', 'vendavel' => true, 'codigo' => null, 'ficha' => [['id_insumo' => 3, 'quantidade' => '0.050']]]]];
$extra = ['id' => 6, 'nome' => 'Molhos', 'minimo' => 0, 'maximo' => 1, 'opcoes' => [['id' => 80, 'nome' => 'Alho', 'preco' => '1.00', 'vendavel' => true]]];
$p = ['id' => 372, 'nome' => 'Pizza Grande', 'descricao' => '', 'preco' => '60.00', 'codigo' => null];
$igual = PrecoIfood::regra(null);
$montar = static fn (array $grupos, array $regra, array $prod = []): array => P::montar($prod + $p, $grupos, $regra, 'item-1', 'prod-1', 'DZ-P372', null);
$por = static fn (array $r): array => array_column($r['options'], null, 'externalCode');

$r = $montar([$meio('maior'), $borda, $extra], $igual);
$ok(array_column($r['optionGroups'], 'optionGroupType') === ['SIZE', 'CRUST', 'EDGE', 'TOPPING'], 'os quatro grupos exigidos, sem o grupo de molhos');
$o = $por($r);
$ok($o['DZ-M372']['fractions'] === [1, 2] && $o['DZ-M372']['price']['value'] === 0.0, 'tamanho aceita 1 ou 2 sabores e nao soma preco');
$ok($o['DZ-S372-11']['price']['value'] === 40.0 && $o['DZ-S372-12']['price']['value'] === 50.0, 'cada sabor com o preco da pizza inteira');
$ok($o['DZ-S372-12']['status'] === 'UNAVAILABLE' && $o['DZ-S372-11']['status'] === 'AVAILABLE', 'sabor sem estoque vai pausado');
$ok(count($r['options']) === 6 && $o['DZ-B372-71']['price']['value'] === 8.0 && $o['DZ-MBORDA372']['price']['value'] === 0.0, 'borda paga e a tradicional sem custo');
$codigos = array_column($r['products'], 'externalCode');
$ok(count($codigos) === count(array_unique($codigos)), 'codigos nunca repetem');
$ok(array_column($r['products'], 'name') === ['Pizza Grande', 'Grande', 'Tradicional', 'Tradicional', 'Cheddar', 'Calabresa', 'Frango'], 'nomes: tamanho tirado do produto e borda sem a palavra repetida');
$ids = array_column($r['options'], 'id');
$ok($ids === array_column($montar([$meio('maior'), $borda], $igual)['options'], 'id') && count(array_unique($ids)) === 6, 'reenviar usa os mesmos ids');
$lig = P::ligarAosTamanhos($r, ['DEFAULT', 'WHITELABEL']);
$ligO = array_column($lig['options'], null, 'externalCode');
$sab = array_values(array_filter($ligO, static fn (array $x): bool => str_starts_with($x['externalCode'], 'DZ-S')));
$ok($sab !== [] && array_filter($sab, static fn (array $x): bool => array_column($x['contextModifiers'], 'catalogContext') !== ['DEFAULT', 'WHITELABEL']
    || array_unique(array_column($x['contextModifiers'], 'parentOptionId')) !== [$ligO['DZ-M372']['id']] || $x['contextModifiers'][0]['price'] !== $x['price']) === [], 'sabor ligado ao tamanho em todos os canais, com o preco dele');
$ok(!isset($ligO['DZ-M372']['contextModifiers']), 'so o sabor leva a ligacao');
$outra = P::montar(['id' => 400] + $p, [$meio('maior')], $igual, 'item-2', 'prod-2', 'DZ-P400', null);
$ok(array_intersect($ids, array_column($outra['options'], 'id')) === [], 'o mesmo sabor em duas pizzas tem ids diferentes');
$ok(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $ids[0]) === 1, 'id em formato UUID v4 (o iFood recusa outro)');

$o = $por($montar([$meio('personalizado', 2, 3)], $igual));
$ok($o['DZ-M372']['price']['value'] === 60.0 && $o['DZ-S372-11']['price']['value'] === 0.0 && $o['DZ-M372']['fractions'] === [2, 3], 'preco do produto vai no tamanho; minimo de 2 sabores respeitado');
$o = $por($montar([$meio('maior'), $borda], PrecoIfood::regra(['tipo' => 'valor', 'valor' => 3])));
$ok($o['DZ-S372-11']['price']['value'] === 43.0 && $o['DZ-B372-71']['price']['value'] === 8.0, '+ R$ 3 vale na pizza e nao na borda');
$obrig = ['minimo' => 1] + $borda;
$ok(!isset($por($montar([$meio('maior'), $obrig], $igual))['DZ-MBORDA372']), 'borda obrigatoria aqui: sem opcao tradicional inventada');

$ok(P::avaliar([$meio('maior'), $borda]) === ['situacao' => 'pronto', 'motivos' => []], 'sabor mais caro: pronto, mesmo preco do balcao');
$m = P::avaliar([$meio('fracionado')]);
$ok($m['situacao'] === 'ajuste' && str_contains($m['motivos'][0], 'R$ 45,00 aqui e R$ 50,00 no iFood'), 'media: avisa com exemplo real');
$ok(P::avaliar([$meio('maior'), $extra])['situacao'] === 'ajuste', 'grupo extra opcional: avisa que nao vai');
$ok(P::avaliar([$meio('maior'), ['minimo' => 1] + $extra])['situacao'] === 'nao', 'grupo extra obrigatorio: nao publica');
$ok(P::avaliar([['opcoes' => []] + $meio('maior')])['situacao'] === 'nao', 'sem sabores: nao publica');
$ok(P::faixa([$meio('maior')], $igual, 0.0) === 'No iFood: sabores de R$ 40,00 a R$ 50,00', 'faixa de preco na tela');

// Volta do pedido: os codigos publicados aqui sao reconhecidos.
$op = static fn (string $nome, ?string $codigo): array => ['nome' => $nome, 'codigo' => $codigo, 'quantidade' => 1, 'grupo' => '', 'tipo' => ''];
$volta = [$op('Massa Tradicional + Borda Cheddar', 'DZ-MASSA372'), $op('1/2 Nome trocado', 'DZ-S372-11'), $op('1/2 Frango', 'DZ-S372-12')];
$s = OpcoesIfood::sabores($meio('maior'), $volta);
$ok($s['sabores'] === [11 => 500, 12 => 500] && $s['nao_reconhecidos'] === [], 'sabores reconhecidos pelo codigo da pizza');
$c = OpcoesIfood::complementos([$borda], $s['resto']);
$ok(array_keys($c['insumos']) === [3] && $c['nao_reconhecidos'] === [], 'borda junto com a massa baixa a ficha');
$c = OpcoesIfood::complementos([$borda], [$op('Borda Cheddar', 'DZ-B372-71')]);
$ok(array_keys($c['insumos']) === [3], 'borda reconhecida pelo codigo');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
