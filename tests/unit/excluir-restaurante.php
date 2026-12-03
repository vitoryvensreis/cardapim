<?php

declare(strict_types=1);

// Teste sem banco: php tests/unit/excluir-restaurante.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Repositories\Plataforma\OrdemExclusao;
use Cardapim\Services\Plataforma\RestauranteAdminService;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    if (!$cond) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};
$antes = static fn (array $ordem, string $a, string $b): bool => array_search($a, $ordem, true) < array_search($b, $ordem, true);

/* Ordem: filhos antes dos pais */
$tabelas = ['user', 'pedidos', 'pedido_itens', 'pedido_item_complementos', 'produtos', 'fiscal_eventos', 'fiscal_documentos', 'mesas'];
$arestas = [
    ['pedido_itens', 'pedidos'], ['pedido_itens', 'produtos'], ['pedido_item_complementos', 'pedido_itens'],
    ['pedidos', 'user'], ['pedido_itens', 'user'], ['fiscal_eventos', 'fiscal_documentos'], ['fiscal_documentos', 'pedidos'],
    ['pedidos', 'clientes'], // pai fora da lista: ignorado
    ['pedidos', 'pedidos'],  // auto-referencia: ignorada
];
$o = OrdemExclusao::ordenar($tabelas, $arestas);
$ok(count($o) === count($tabelas) && array_diff($tabelas, $o) === [], 'todas as tabelas, sem repetir');
$ok($antes($o, 'pedido_item_complementos', 'pedido_itens'), 'complementos do item antes do item');
$ok($antes($o, 'pedido_itens', 'pedidos') && $antes($o, 'pedido_itens', 'produtos'), 'itens antes de pedidos e produtos');
$ok($antes($o, 'fiscal_eventos', 'fiscal_documentos') && $antes($o, 'fiscal_documentos', 'pedidos'), 'fiscal antes do pedido');
$ok($antes($o, 'pedidos', 'user'), 'pedidos antes das contas');
$ok(!in_array('clientes', $o, true), 'nao apaga tabela de fora');

/* Ciclo: nao trava, tudo entra */
$c = OrdemExclusao::ordenar(['a', 'b', 'c'], [['a', 'b'], ['b', 'a'], ['c', 'a']]);
$ok(count($c) === 3 && $c[0] === 'c', 'ciclo vai para o fim sem perder tabela');

/* Regras */
$m = ['pedidos' => 0, 'caixas' => 0, 'contas_financeiras' => 0, 'faturas_pagas' => 0, 'notas_fiscais' => 0, 'integracoes' => []];
$ok(RestauranteAdminService::motivoNaoExcluir($m) === null && RestauranteAdminService::historico($m) === null, 'cadastro limpo: exclui direto');

$teste = ['pedidos' => 7, 'caixas' => 1, 'contas_financeiras' => 2] + $m;
$ok(RestauranteAdminService::motivoNaoExcluir($teste) === null, 'pedidos, caixa e financeiro nao impedem mais');
$ok(RestauranteAdminService::historico($teste) === '7 pedidos, 1 caixa e contas no financeiro', 'historico em texto');
$ok(RestauranteAdminService::historico(['pedidos' => 1] + $m) === '1 pedido', 'um pedido no singular');

$ok(str_contains((string) RestauranteAdminService::motivoNaoExcluir(['notas_fiscais' => 2] + $teste), '2 notas fiscais'), 'NFC-e de producao impede');
$ok(str_contains((string) RestauranteAdminService::motivoNaoExcluir(['faturas_pagas' => 1] + $m), 'mensalidades pagas'), 'fatura paga impede');
$ok(str_contains((string) RestauranteAdminService::motivoNaoExcluir(['integracoes' => ['ifood']] + $m), 'iFood'), 'integracao ligada impede');

if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s)\n");
    exit(1);
}
echo "OK: excluir restaurante\n";
