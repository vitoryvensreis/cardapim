<?php

declare(strict_types=1);

// Traducao do produto para o iFood (sem banco): pronto, com ajuste e nao da; inclusos do combo e limite do grupo.
// php tests/unit/ifood-traducao.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\TraducaoIfood as T;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    echo ($cond ? '  ok  ' : '  FALHOU  ') . $nome . "\n";
    $falhas += $cond ? 0 : 1;
};

$comFoto = ['nome' => 'X-Burger', 'unidade_venda' => 'un', 'imagem_path' => 'x.jpg'];
$grupo = ['id' => 1, 'nome' => 'Bebida', 'minimo' => 1, 'maximo' => 3, 'opcoes' => [['id' => 9, 'nome' => 'Coca']]];

$ok(T::avaliar($comFoto, false, null, [$grupo]) === ['situacao' => 'pronto', 'motivos' => []], 'produto com foto: pronto');
$ok(T::avaliar(['unidade_venda' => 'un'] + $comFoto, true, null, [])['situacao'] === 'nao', 'Meio a Meio: nao da (por enquanto)');
$ok(T::avaliar(['unidade_venda' => 'kg'] + $comFoto, false, null, [])['situacao'] === 'nao', 'por quilo: nao da');
$semFoto = T::avaliar(['imagem_path' => null] + $comFoto, false, null, []);
$ok($semFoto['situacao'] === 'ajuste' && str_contains($semFoto['motivos'][0], 'foto'), 'sem foto: ajuste com o motivo');

// Limite do combo = inclusos + escolhas (igual ao caixa): 3 inclusos + 2 escolhas.
$combo = ['maximo' => 5, 'fixos' => [['nome' => 'Hambúrguer', 'quantidade' => 1], ['nome' => 'Batata', 'quantidade' => 2]],
    'grupos' => [['nome' => 'Bebida', 'opcoes' => [['nome' => 'Coca', 'maximo' => null]]]]];
$r = T::avaliar($comFoto, false, $combo, [$grupo]);
$ok($r['situacao'] === 'ajuste' && count($r['motivos']) === 2, 'combo com inclusos e limite: ajuste explicado');
$ok(T::descricao('Combo da casa', $combo) === 'Combo da casa. Acompanha: 1x Hambúrguer, 2x Batata.', 'inclusos na descricao');
$ok(T::descricao('', $combo) === 'Acompanha: 1x Hambúrguer, 2x Batata.' && T::descricao('Igual', null) === 'Igual', 'descricao sem combo nao muda');
$max = static fn (array $grupos, ?array $combo): array => array_map(static fn (array $l): int => $l['maximo'], T::limites($grupos, $combo));
$ok(T::escolhasDoCombo($combo) === 2 && T::escolhasDoCombo(null) === null, 'escolhas do combo = limite menos inclusos');
$ok($max([$grupo], $combo) === [1 => 2], 'um grupo: as escolhas do combo viram o maximo');
$ok($max([$grupo], null) === [1 => 3], 'produto comum: maximo igual');
$ok(T::limites([['minimo' => 2] + $grupo], ['maximo' => 4] + $combo) === [1 => ['minimo' => 2, 'maximo' => 2]], 'maximo nunca fica abaixo do minimo');
$bebida = $grupo;
$molho = ['id' => 2, 'nome' => 'Molho', 'minimo' => 0, 'maximo' => 5, 'opcoes' => [['id' => 10, 'nome' => 'Alho']]];
$doce = ['id' => 3, 'nome' => 'Doce', 'minimo' => 0, 'maximo' => 1, 'opcoes' => [['id' => 11, 'nome' => 'Pudim']]];
$quatro = ['maximo' => 7] + $combo;
$ok($max([$bebida, $molho, $doce], $quatro) === [1 => 2, 2 => 1, 3 => 1], 'varios grupos: a soma dos maximos e o limite');
$ok($max([$bebida, $molho, $doce], ['maximo' => 20] + $combo) === [1 => 3, 2 => 5, 3 => 1], 'limite folgado nao muda os grupos');
$ok($max([$bebida, $molho], ['maximo' => 4] + $combo) === [1 => 1, 2 => 0], 'sem escolha sobrando: o grupo opcional fica com 0');
$noCombo = $quatro; $noCombo['maximo'] = null; $noCombo['grupos'] = [['id' => 2, 'nome' => 'Molho', 'minimo' => 1, 'maximo' => 2, 'opcoes' => []]];
$ok(T::limites([$molho], $noCombo) === [2 => ['minimo' => 1, 'maximo' => 2]], 'vale o limite do grupo dentro do combo');
$r = T::avaliar($comFoto, false, $quatro, [$bebida, $molho, $doce]);
$ok(str_contains(implode(' ', $r['motivos']), 'Para não passar de 4, lá fica: Bebida até 2, Molho até 1, Doce até 1.'), 'a tela explica como ficou cada grupo');
$porOpcao = $combo; $porOpcao['grupos'][0]['opcoes'][0]['maximo'] = 1;
$ok(count(array_filter(T::avaliar($comFoto, false, $porOpcao, [$grupo])['motivos'], static fn (string $m): bool => str_contains($m, 'por opção'))) === 1, 'limite por opcao avisado');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
