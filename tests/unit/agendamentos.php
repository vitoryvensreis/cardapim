<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Agendamentos\RegrasAgendamento as Regras;

$falhas = 0;
$ok = static function (bool $condicao, string $descricao) use (&$falhas): void {
    if (!$condicao) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $descricao\n");
    }
};
$erro = static function (callable $f): bool {
    try {
        $f();
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};

$entrada = ['permite_agendamento' => '1', 'agendamento_antecedencia' => '24',
    'agendamento_antecedencia_unidade' => 'horas', 'agendamento_prazo_maximo' => '30',
    'agendamento_prazo_maximo_unidade' => 'dias'];
$config = Regras::configuracao($entrada);
$ok($config['erros'] === [] && $config['dados']['agendamento_antecedencia_minutos'] === 1440
    && $config['dados']['agendamento_prazo_maximo_minutos'] === 43200, 'converte prazos');
$ok(Regras::configuracao([])['dados']['permite_agendamento'] === 0, 'desativado por padrao');
$ok(Regras::configuracao(['agendamento_prazo_maximo' => '0'] + $entrada)['erros'] !== [], 'prazo zero');
$ok(Regras::configuracao(['agendamento_antecedencia' => '31', 'agendamento_antecedencia_unidade' => 'dias'] + $entrada)['erros'] !== [], 'prazo invertido');
$ok(Regras::configuracao(['agendamento_prazo_maximo' => '9999999999999999'] + $entrada)['erros'] !== [], 'overflow');
$ok(Regras::paraFormulario($config['dados'])['permite_agendamento'] === '1', 'persiste flag no formulario');
$agora = new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('America/Fortaleza'));
$ok(Regras::validarData('2026-12-03', '10:00', 1440, 43200, $agora)->format('Y-m-d H:i') === '2026-12-03 10:00', 'limite minimo');
$ok($erro(fn () => Regras::validarData('2026-12-02', '09:00', 0, 43200, $agora)), 'passado');
$ok($erro(fn () => Regras::validarData('2026-12-03', '09:59', 1440, 43200, $agora)), 'antecedencia');
$ok($erro(fn () => Regras::validarData('2027-02-01', '10:00', 1440, 43200, $agora)), 'prazo maximo');
$ok($erro(fn () => Regras::validarData('2026-12-32', '10:00', 0, 43200, $agora)), 'data invalida');
$ok($erro(fn () => Regras::validarData('2026-12-03', '25:00', 0, 43200, $agora)), 'hora invalida');
Regras::validarExclusividade(1, true);
Regras::validarExclusividade(2, false);
$ok($erro(fn () => Regras::validarExclusividade(2, true)), 'sacola exclusiva');
$linha = ['id' => 1, 'quantidade' => 3, 'agendamento' => '2026-12-03T10:00'];
$ok(\Cardapim\Services\Pedidos\LinhasSacola::formato([$linha], 50)[0]['agendamento'] === $linha['agendamento'], 'sacola preserva data');
$ok(\Cardapim\Services\Pedidos\LinhasSacola::formato([$linha, ['id' => 2, 'quantidade' => 1]], 50) === null, 'API recusa sacola mista');
$ok(\Cardapim\Services\Pedidos\LinhasSacola::formato([['agendamento' => 'invalido'] + $linha], 50) === null, 'API recusa data invalida');
if ($falhas > 0) exit(1);
echo "Agendamentos: configuração, datas e exclusividade validadas.\n";
