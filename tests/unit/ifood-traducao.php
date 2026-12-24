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

$combo = ['maximo' => 2, 'fixos' => [['nome' => 'Hambúrguer', 'quantidade' => 1], ['nome' => 'Batata', 'quantidade' => 2]],
    'grupos' => [['nome' => 'Bebida', 'opcoes' => [['nome' => 'Coca', 'maximo' => null]]]]];
$r = T::avaliar($comFoto, false, $combo, [$grupo]);
$ok($r['situacao'] === 'ajuste' && count($r['motivos']) === 2, 'combo com inclusos e limite: ajuste explicado');
$ok(T::descricao('Combo da casa', $combo) === 'Combo da casa. Acompanha: 1x Hambúrguer, 2x Batata.', 'inclusos na descricao');
$ok(T::descricao('', $combo) === 'Acompanha: 1x Hambúrguer, 2x Batata.' && T::descricao('Igual', null) === 'Igual', 'descricao sem combo nao muda');
$ok(T::maximoGrupo($grupo, $combo, 1) === 2, 'um grupo de escolha: limite do combo vira o maximo do grupo');
$ok(T::maximoGrupo($grupo, $combo, 2) === 3, 'varios grupos: maximo de cada grupo fica');
$ok(T::maximoGrupo($grupo, null, 1) === 3, 'produto comum: maximo igual');
$ok(T::maximoGrupo(['minimo' => 2, 'maximo' => 3], ['maximo' => 1], 1) === 2, 'limite do combo nunca fica abaixo do minimo');
$porOpcao = $combo; $porOpcao['grupos'][0]['opcoes'][0]['maximo'] = 1;
$ok(count(array_filter(T::avaliar($comFoto, false, $porOpcao, [$grupo])['motivos'], static fn (string $m): bool => str_contains($m, 'por opção'))) === 1, 'limite por opcao avisado');

echo $falhas === 0 ? "\nTudo certo.\n" : "\n{$falhas} falha(s).\n";
exit($falhas === 0 ? 0 : 1);
