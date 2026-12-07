<?php

declare(strict_types=1);

// Teste sem banco: php tests/unit/ifood-chat.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Services\Ifood\ChatIfood;
use Cardapim\Services\Ifood\IfoodConta;

$falhas = 0;
$ok = static function (string $nome, bool $condicao) use (&$falhas): void {
    if (!$condicao) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

$widget = '1A2B3C4D-1a2b-1a2b-1a2b-1a2b3c4d5e6f';
$loja = '7c575ed3-c479-4093-803a-c59d86ba0a20';

$ok('UUID valido', ChatIfood::idValido($loja));
foreach (['', 'abc', $loja . 'x', ' ' . $loja, "$loja\n", '7c575ed3c4794093803ac59d86ba0a20', '"><script>'] as $ruim) {
    $ok('recusa id ' . json_encode($ruim), !ChatIfood::idValido($ruim));
}

$cfg = ChatIfood::montar($widget, [$loja], true, true);
$ok('conectada e ligada: carrega', $cfg !== null);
$ok('widget em minusculo', ($cfg['widget_id'] ?? '') === strtolower($widget));
$ok('loja do restaurante', ($cfg['lojas'] ?? []) === [$loja]);

$ok('sem Widget ID: nada', ChatIfood::montar('', [$loja], true, true) === null);
$ok('Widget ID invalido: nada', ChatIfood::montar('xyz', [$loja], true, true) === null);
$ok('iFood desconectado: nada', ChatIfood::montar($widget, [$loja], false, true) === null);
$ok('opcao desligada pelo gerente: nada', ChatIfood::montar($widget, [$loja], true, false) === null);
$ok('sem loja escolhida: nada', ChatIfood::montar($widget, [], true, true) === null);
$ok('loja invalida descartada', ChatIfood::montar($widget, ['loja-x'], true, true) === null);

$muitas = [];
for ($i = 0; $i < 15; $i++) {
    $muitas[] = sprintf('00000000-0000-0000-0000-%012d', $i);
}
$muitas[] = strtoupper($muitas[0]);
$varias = ChatIfood::montar($widget, $muitas, true, true);
$ok('no maximo 10 lojas (limite do iFood)', count($varias['lojas'] ?? []) === ChatIfood::MAX_LOJAS);
$ok('sem loja repetida', count(array_unique($varias['lojas'] ?? [])) === count($varias['lojas'] ?? []));

$ok('opcao do gerente nasce ligada', (IfoodConta::OPCOES['chat_widget'] ?? null) === true);
$ok('script oficial do iFood em HTTPS', ChatIfood::SCRIPT === 'https://widgets.ifood.com.br/widget.js');

// O JS da tela usa o mesmo endereco e o mesmo limite.
$js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/ifood-chat.js');
$ok('JS usa o script oficial', str_contains($js, ChatIfood::SCRIPT));
$ok('JS respeita 10 lojas', str_contains($js, 'MAX_LOJAS = ' . ChatIfood::MAX_LOJAS));
$ok('JS inicia uma vez por pagina', str_contains($js, '__deliveryzimChatIfood'));

if ($falhas > 0) {
    exit(1);
}
echo "iFood: chat (Widget) so com Widget ID valido, loja conectada e opcao ligada; ate 10 lojas; script oficial.\n";
