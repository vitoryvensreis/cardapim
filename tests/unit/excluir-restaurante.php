<?php

declare(strict_types=1);

// Teste sem banco: php tests/unit/excluir-restaurante.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Repositories\Plataforma\ExclusaoRestauranteRepository;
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

$ok(OrdemExclusao::emCiclo(['a', 'b', 'c'], [['a', 'b'], ['b', 'a'], ['c', 'a']]) === ['a', 'b'] || OrdemExclusao::emCiclo(['a', 'b', 'c'], [['a', 'b'], ['b', 'a'], ['c', 'a']]) === ['b', 'a'], 'detecta so as tabelas do ciclo');
$ok(OrdemExclusao::emCiclo($tabelas, $arestas) === [], 'sem ciclo no caso real');

/* Catalogo fechado = toda tabela com id_restaurante criada nas migrations (tabela nova sem classificar trava a exclusao) */
$comRestaurante = [];
foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.php') as $arquivo) {
    $sql = (string) file_get_contents($arquivo);
    preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*?)\)\s*ENGINE/si', $sql, $m, PREG_SET_ORDER);
    foreach ($m as [, $tabela, $corpo]) {
        if (preg_match('/^\s*`?id_restaurante`?\s+BIGINT/mi', $corpo) === 1) {
            $comRestaurante[$tabela] = true;
        }
    }
    preg_match_all('/ALTER TABLE\s+`?(\w+)`?[^;]*?ADD COLUMN(?: IF NOT EXISTS)?\s+`?id_restaurante`?/si', $sql, $m, PREG_SET_ORDER);
    foreach ($m as [, $tabela]) {
        $comRestaurante[$tabela] = true;
    }
}
unset($comRestaurante['restaurantes']);
$faltando = array_diff(array_keys($comRestaurante), ExclusaoRestauranteRepository::TABELAS);
$sobrando = array_diff(ExclusaoRestauranteRepository::TABELAS, array_keys($comRestaurante));
$ok($faltando === [], 'tabela com id_restaurante fora do catalogo: ' . implode(', ', $faltando));
$ok($sobrando === [], 'tabela no catalogo que nao existe nas migrations: ' . implode(', ', $sobrando));
$ok(count(array_unique(ExclusaoRestauranteRepository::TABELAS)) === count(ExclusaoRestauranteRepository::TABELAS), 'catalogo sem repeticao');
$ok(!in_array('log_user', ExclusaoRestauranteRepository::TABELAS, true) && !in_array('clientes', ExclusaoRestauranteRepository::TABELAS, true)
    && !in_array('planos', ExclusaoRestauranteRepository::TABELAS, true), 'auditoria, clientes e planos nunca sao apagados');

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
$ok(str_contains((string) RestauranteAdminService::motivoNaoExcluir(['integracoes' => ['whatsapp_oficial']] + $m), 'WhatsApp oficial'), 'WhatsApp oficial ligado impede');
$ok(RestauranteAdminService::STATUS_PARA_APAGAR_HISTORICO === ['suspenso', 'inativo'], 'historico so com restaurante fora do ar');

if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s)\n");
    exit(1);
}
echo "OK: excluir restaurante\n";
