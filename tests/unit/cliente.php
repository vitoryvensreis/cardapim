<?php

declare(strict_types=1);

// Teste sem banco e sem rede do cardapio publico e do cliente final: php tests/unit/cliente.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Cardapio\CardapioPublico;
use Cardapim\Services\Cliente\CadastroCliente;
use Cardapim\Services\Cliente\ClienteSessao;
use Cardapim\Services\Cliente\CodigoVerificacao;

$falhas = 0;
$ok = static function (bool $condicao, string $descricao) use (&$falhas): void {
    if (!$condicao) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $descricao\n");
    }
};

// Valores monetarios sempre em centavos inteiros (sem float).
$ok(CardapioPublico::centavos('12.90') === 1290, 'centavos 12.90');
$ok(CardapioPublico::centavos('7.5') === 750, 'centavos 7.5');
$ok(CardapioPublico::centavos('30') === 3000, 'centavos 30');
$ok(CardapioPublico::centavos('0.01') === 1, 'centavos 0.01');
$ok(CardapioPublico::centavos('abc') === 0, 'centavos invalido');
$ok(CardapioPublico::centavos('-5.00') === 0, 'centavos negativo recusado');

// Nome do cliente.
$ok(CadastroCliente::nomeValido('  Maria   da  Silva ') === 'Maria da Silva', 'nome normaliza espacos');
$ok(CadastroCliente::nomeValido("João D'Ávila-Souza") === "João D'Ávila-Souza", 'nome com acento e apostrofo');
$ok(CadastroCliente::nomeValido('A') === null, 'nome curto');
$ok(CadastroCliente::nomeValido('Maria123') === null, 'nome com numero');
$ok(CadastroCliente::nomeValido('<script>') === null, 'nome com html');
$ok(CadastroCliente::nomeValido(str_repeat('a', 81)) === null, 'nome longo');

// Dados enviados ao navegador: nunca CPF nem endereco.
$publico = ClienteSessao::publico(['nome' => 'Maria da Silva', 'whatsapp' => '85999990000', 'cpf' => '12345678909', 'logradouro' => 'Rua A']);
$ok($publico === ['nome' => 'Maria da Silva', 'primeiro_nome' => 'Maria', 'whatsapp' => '(85) 99999-0000'], 'dados publicos do cliente');
$ok(ClienteSessao::publico(null) === null, 'sem cliente');

// Mensagem do codigo.
$mensagem = CodigoVerificacao::mensagem('123456');
$ok(str_starts_with($mensagem, '*123456*'), 'codigo em destaque na mensagem');
$ok(str_contains($mensagem, '10 minutos'), 'validade informada');

$r = \Cardapim\Services\Cliente\RoteamentoOtp::class;
$ok($r::prioridades(true, null, 70, 70) === ['waha', 'meta', 'sms'], 'seleção inicial auxiliar');
$ok($r::prioridades(true, null, 70, 71) === ['meta', 'waha', 'sms'], 'seleção inicial oficial');
$ok($r::prioridades(false, null, 70, 1) === ['sms', 'meta'], 'auxiliar offline não recebe tentativa');
$ok($r::prioridades(false, 'sms', 70, 1) === ['meta', 'sms'], 'reenvio após SMS prefere oficial');
$ok($r::prioridades(true, 'waha', 70, 1) === ['sms', 'meta', 'waha'], 'reenvio após WhatsApp prefere SMS');
$ok($r::prioridades(true, null, 0, 1)[0] === 'meta' && $r::prioridades(true, null, 100, 100)[0] === 'waha', 'limites do percentual');
$m = \Cardapim\Repositories\Plataforma\OtpConfiguracaoRepository::class;
$ok($m::modeloValido($m::PADRAO), 'modelo padrão válido');
$ok(!$m::modeloValido('{{codigo}}') && !$m::modeloValido('{{codigo}} {{marca}} https://exemplo.com'), 'modelo sem identidade ou com link recusado');
$ok(!$m::modeloValido('{{codigo}} {{codigo}} {{marca}}'), 'modelo não repete OTP');

$smsModelo = \Cardapim\Services\Cliente\SmsPlataforma::renderizarModelo($m::PADRAO, '482915');
$ok(is_string($smsModelo) && str_contains($smsModelo, '482915') && strlen($smsModelo) <= 160, 'modelo SMS curto mantém código');
$ok(\Cardapim\Services\Cliente\SmsPlataforma::renderizarModelo(str_repeat('a', 200) . ' {{codigo}} {{marca}}', '482915') === null, 'modelo longo usa SMS padrão');
$curto = 'a123456789abcdef';
$longo = 'b123456789abcdef';
$cfg = ['modelo' => 'inexistente', 'modelo_sms' => $longo, 'modelos' => [
    'padrao' => $m::PADRAO, $curto => 'Código {{codigo}} de {{marca}}',
    $longo => str_repeat('a', 200) . ' {{codigo}} {{marca}}',
    'c123456789abcdef' => 'inválido',
]];
$ok(array_keys($r::modelosElegiveis($cfg, 'waha', '482915')) === ['padrao', $curto, $longo], 'todos os modelos válidos participam do sorteio WAHA');
$ok(array_keys($r::modelosElegiveis($cfg, 'sms', '482915')) === ['padrao', $curto], 'SMS exclui textos longos antes do sorteio');
$ok($r::sortearModelo($cfg, 'meta', '482915') === null, 'Meta não participa do catálogo');
$ok($r::sortearModelo(['modelos' => []], 'sms', '482915') === null, 'catálogo vazio aciona contingência');
$unico = $r::sortearModelo(['modelos' => [$curto => $cfg['modelos'][$curto], $longo => $cfg['modelos'][$longo]]], 'sms', '482915');
$ok($unico['id'] === $curto && str_contains($unico['mensagem'], '482915'), 'único elegível selecionado e renderizado');
foreach (['waha', 'sms'] as $canal) {
    $elegiveis = $r::modelosElegiveis($cfg, $canal, '482915');
    for ($i = 0; $i < 20; $i++) {
        $sorteado = $r::sortearModelo($cfg, $canal, '482915');
        $ok(isset($elegiveis[$sorteado['id']]) && $elegiveis[$sorteado['id']] === $sorteado['mensagem'], 'sorteio retorna texto de modelo elegível');
    }
}
if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s).\n");
    exit(1);
}
echo "OK: cliente final (centavos, nome, dados publicos e mensagem do codigo).\n";
