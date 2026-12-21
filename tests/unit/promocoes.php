<?php

declare(strict_types=1);

// Promocoes das assinaturas: codigo do cupom, valor com desconto, beneficio em texto e situacao (sem banco).
// php tests/unit/promocoes.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Plataforma\PromocaoService as P;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    if (!$cond) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

$ok(P::normalizarCodigo(' natal 2026! ') === 'NATAL2026', 'codigo em maiusculas, sem espaco e simbolo');
$ok(P::sugerirCodigo('Promoção de Verão') === 'PROMOCAODEVERAO', 'codigo sugerido sem acentos');
$ok(strlen(P::normalizarCodigo(str_repeat('A', 50))) === 30, 'codigo com no maximo 30 caracteres');

$ok(P::valorComDesconto('99.90', 'percentual', '50.00') === '49.95', '50% de 99,90');
$ok(P::valorComDesconto('100.00', 'percentual', '33.33') === '66.67', 'percentual arredonda em centavos');
$ok(P::valorComDesconto('100.00', 'valor', '30.00') === '70.00', 'R$ 30 de desconto');
$ok(P::valorComDesconto('10.00', 'valor', '9.00') === '5.00', 'nunca abaixo de R$ 5,00 (minimo do Asaas)');
$ok(P::valorComDesconto('4.00', 'percentual', '50.00') === '4.00', 'plano abaixo do minimo nao sobe de valor');
$ok(P::valorComDesconto('100.00', 'percentual', '95.00') === '10.00', 'percentual limitado a 90%');
$ok(P::valorComDesconto('100.00', 'nenhum', '0.00') === '100.00', 'sem desconto mantem o valor');

$ok(P::beneficio(['dias_gratis' => 7, 'desconto_tipo' => 'nenhum', 'desconto_valor' => '0', 'desconto_faturas' => 0]) === '7 dias grátis', 'beneficio so dias');
$ok(P::beneficio(['dias_gratis' => 0, 'desconto_tipo' => 'percentual', 'desconto_valor' => '50.00', 'desconto_faturas' => 3]) === '50% de desconto nas 3 primeiras cobranças', 'beneficio percentual');
$ok(P::beneficio(['dias_gratis' => 30, 'desconto_tipo' => 'valor', 'desconto_valor' => '30.00', 'desconto_faturas' => 1]) === '30 dias grátis + R$ 30,00 de desconto na 1ª cobrança', 'beneficio combinado');
$ok(P::beneficio(['dias_gratis' => 0, 'desconto_tipo' => 'percentual', 'desconto_valor' => '12.50', 'desconto_faturas' => 2]) === '12,5% de desconto nas 2 primeiras cobranças', 'percentual com decimal');

$base = ['ativo' => 1, 'valida_ate' => null, 'limite_usos' => null, 'usos' => 0];
$ok(P::situacao($base, '2026-12-21')['chave'] === 'ativa', 'sem limites: ativa');
$ok(P::situacao(['ativo' => 0] + $base, '2026-12-21')['chave'] === 'pausada', 'pausada');
$ok(P::situacao(['valida_ate' => '2026-12-20'] + $base, '2026-12-21')['chave'] === 'expirada', 'data de fim no passado: expirada');
$ok(P::situacao(['valida_ate' => '2026-12-21'] + $base, '2026-12-21')['chave'] === 'ativa', 'vale ate o fim do ultimo dia');
$ok(P::situacao(['limite_usos' => 5, 'usos' => 5] + $base, '2026-12-21')['chave'] === 'esgotada', 'limite atingido: esgotada');
$ok(P::situacao(['limite_usos' => 5, 'usos' => 4] + $base, '2026-12-21')['rotulo'] === 'Ativa', 'abaixo do limite: ativa');

if ($falhas > 0) {
    fwrite(STDERR, "Promocoes: $falhas falha(s).\n");
    exit(1);
}
echo "Promocoes OK\n";
