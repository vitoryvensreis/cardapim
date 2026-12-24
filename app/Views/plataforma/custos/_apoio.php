<?php
/** Funcoes de exibicao dos custos das APIs. Espera: $config, $nomes, $r. */
use Cardapim\Core\Icon;
use Cardapim\Services\Plataforma\CustosApi;

$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$n = static fn (int $v): string => number_format($v, 0, ',', '.');
$reais = CustosApi::reais(...);
$nomeLoja = static fn (int $id): string => $id === 0 ? 'Plataforma' : ($nomes[$id] ?? 'Loja excluída (' . $id . ')');
$nomeMes = static fn (string $m): string => ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'][(int) substr($m, 5) - 1] . ' de ' . substr($m, 0, 4);
$recurso = static fn (string $item): string => [
    'google_rotas:geral' => 'Rota calculada', 'meta:codigo' => 'Código de acesso', 'meta:mensagem_loja' => 'Mensagens das lojas (a Meta cobra da loja)', 'meta:consulta' => 'Consultas (grátis)',
    'asaas:pix' => 'Recebimento por Pix', 'asaas:boleto' => 'Recebimento por boleto', 'asaas:credit_card' => 'Recebimento por cartão', 'asaas:geral' => 'Consultas (grátis)',
][$item] ?? (str_ends_with($item, ':geral') ? 'Chamadas' : explode(':', $item, 2)[1]);
$tempo = static fn (int $s): string => $s >= 3600 ? number_format($s / 3600, 1, ',', '.') . ' h' : ($s >= 60 ? intdiv($s, 60) . ' min' : $s . ' s');
/** @param array<string,mixed> $x */
$uso = static function (string $api, array $x) use ($n, $tempo): string {
    $partes = [$n($x['chamadas']) . ($x['chamadas'] === 1 ? ' chamada' : ' chamadas')];
    if ($x['entrada'] + $x['saida'] > 0) {
        $partes[] = $n($x['entrada']) . ' tokens de entrada e ' . $n($x['saida']) . ' de saída';
    }
    if ($x['segundos'] > 0) {
        $partes[] = $tempo($x['segundos']) . ' de áudio';
    }
    if ($api === 'asaas' && ($x['quantidade'] ?? 0) > 0) {
        $partes = [$n($x['quantidade']) . ($x['quantidade'] === 1 ? ' pagamento' : ' pagamentos')];
    }
    if ($x['erros'] > 0) {
        $partes[] = $n($x['erros']) . ' com erro';
    }
    return implode(' · ', $partes);
};
/** Etiqueta de situacao da API. */
$situacao = static function (string $api) use ($config, $r): string {
    $limite = (float) ($config['limites'][$api] ?? 0);
    [$classe, $icone, $texto] = match (true) {
        in_array($api, $config['desligadas'], true) => ['etiqueta-neutra', 'power', 'Desligada'],
        $limite > 0 && $r['apis'][$api]['custo'] >= $limite && in_array($api, $config['parar'], true) => ['etiqueta-alerta', 'pause', 'Parada no limite'],
        $limite > 0 && $r['apis'][$api]['custo'] >= $limite => ['etiqueta-alerta', 'triangle-exclamation-point', 'Passou do limite'],
        default => ['etiqueta-ok', 'circle-check', 'Ligada'],
    };
    return '<span class="etiqueta ' . $classe . '">' . Icon::svg($icone, 'icon-sm') . $texto . '</span>';
};
$grafico = static function (array $dias, string $mes): array {
    $barras = [];
    $ultimo = (int) date('t', (int) strtotime($mes . '-01'));
    for ($d = 1; $d <= $ultimo; $d++) {
        $dia = sprintf('%s-%02d', $mes, $d);
        $v = (float) ($dias[$dia] ?? 0);
        $barras[] = ['rotulo' => $d === 1 || $d % 5 === 0 ? (string) $d : '', 'valor' => (int) round($v * 10000), 'dica' => sprintf('%02d/%s', $d, substr($mes, 5)) . ': ' . CustosApi::reais($v), 'destaque' => $dia === date('Y-m-d')];
    }
    return $barras;
};
