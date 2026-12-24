<?php

declare(strict_types=1);

// Datas da API sao instantes UTC; as pausas usam sempre o horario de Brasilia (decisao do produto:
// nenhum endereco muda o fuso). Este teste trava essa regra.
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Ifood\FusoLojaIfood;

$erros = 0;
$verificar = static function (bool $sim, string $descricao) use (&$erros): void {
    if (!$sim) {
        fwrite(STDERR, "FALHOU: $descricao\n");
        $erros++;
    }
};

$acre = ['address' => ['city' => 'Bujari', 'state' => 'AC']];
$ceara = ['address' => ['city' => 'Fortaleza', 'state' => 'CE']];
$manaus = ['address' => ['city' => 'Manaus', 'state' => 'AM']];
$tabatinga = ['address' => ['city' => 'Tabatinga', 'state' => 'AM']];
$noronha = ['address' => ['city' => 'Fernando de Noronha', 'state' => 'PE']];

$verificar(FusoLojaIfood::sugerir($acre) === 'America/Sao_Paulo', 'Acre tambem usa Brasilia');
$verificar(FusoLojaIfood::sugerir($ceara) === 'America/Sao_Paulo', 'Ceara UTC-03');
$verificar(FusoLojaIfood::sugerir($manaus) === 'America/Sao_Paulo', 'Manaus tambem usa Brasilia');
$verificar(FusoLojaIfood::sugerir($tabatinga) === 'America/Sao_Paulo', 'Amazonas ocidental tambem usa Brasilia');
$verificar(FusoLojaIfood::sugerir($noronha) === 'America/Sao_Paulo', 'Noronha tambem usa Brasilia');
$verificar(FusoLojaIfood::timezone('America/Rio_Branco')->getName() === 'America/Sao_Paulo', 'fuso pedido por fora e ignorado');
$verificar(!FusoLojaIfood::valido('Mars/Phobos'), 'fuso arbitrario rejeitado');

$instante = IfoodApi::data('2026-11-17T17:46:01');
$verificar($instante !== null, 'data da resposta iFood reconhecida');
$verificar($instante?->getTimestamp() === strtotime('2026-11-17T17:46:01Z'), 'sem offset interpretado em UTC observado no Postman');
$verificar($instante?->setTimezone(FusoLojaIfood::timezone('America/Rio_Branco'))->format('H:i') === '14:46', 'fuso de fora nao muda a hora exibida');
$verificar($instante?->setTimezone(FusoLojaIfood::timezone('America/Sao_Paulo'))->format('H:i') === '14:46', 'mesmo instante exibido em Fortaleza');

$padrao = IfoodLojaService::novaPausa('America/Rio_Branco');
$inicio = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $padrao['inicio'], FusoLojaIfood::timezone('America/Rio_Branco'));
$fim = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $padrao['fim'], FusoLojaIfood::timezone('America/Rio_Branco'));
$verificar($inicio !== false && $fim !== false && $fim->getTimestamp() - $inicio->getTimestamp() === 3600, 'intervalo inicial de 60 minutos');

$horaFortaleza = new DateTimeImmutable('2026-11-17T15:40:00', FusoLojaIfood::timezone('America/Sao_Paulo'));
$verificar(IfoodLojaService::utc($horaFortaleza) === '2026-11-17T18:40:00Z', 'hora Fortaleza se normaliza para UTC com +3 horas, nao eh bug');
$horaAcre = new DateTimeImmutable('2026-11-17T15:40:00', FusoLojaIfood::timezone('America/Rio_Branco'));
$verificar(IfoodLojaService::utc($horaAcre) === '2026-11-17T18:40:00Z', 'fuso de fora normaliza como Brasilia (+3 horas)');

$localCru = '2026-11-17T16:52:20';
$normalizado = IfoodApi::normalizarPausa($localCru, 'America/Sao_Paulo');
$verificar($normalizado === '2026-11-17T16:52:20-03:00', 'GET sem fuso fica horario local do Merchant');
$verificar(IfoodApi::normalizarPausa('2026-11-17T19:52:20Z', 'America/Sao_Paulo') === '2026-11-17T19:52:20Z', 'GET com Z nao e convertido duas vezes');
$verificar(IfoodApi::normalizarPausa($localCru, null) === $localCru, 'sem referencia de fuso preserva valor bruto');
$verificar(IfoodApi::data($normalizado)?->getTimestamp() === strtotime('2026-11-17T19:52:20Z'), 'hora local e UTC representam mesmo instante');

if ($erros !== 0) {
    exit(1);
}
echo "OK: horarios Merchant sempre no horario de Brasilia.\n";
