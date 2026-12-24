<?php

declare(strict_types=1);

// Rotina do iFood (cron a cada minuto, usuario do site): recebe os pedidos e avisos do iFood a cada 30 segundos
// (o iFood exige essa frequencia para manter a loja aberta), envia o que a loja fez (aceitar, pronto,
// despachar, cancelar) e a disponibilidade dos itens pelo estoque.
// Uso: * * * * * php8.4 /home/<usuario>/apps/cardapim/current/bin/ifood.php >> /home/<usuario>/apps/cardapim/shared/storage/logs/ifood.log 2>&1
// Opcao --uma-vez: uma rodada so (testes).
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\RotinaIfood;

if (!IfoodApi::disponivel()) {
    exit(0); // app do iFood ainda nao configurado (painel da plataforma ou shared/.env): nada a fazer
}

// Processo auxiliar (--lojas=1,2,3 --rodada=N --total=T): atende so estas lojas, uma rodada, e sai. Chamado pelo principal.
$opcoes = getopt('', ['lojas:', 'rodada:', 'total:', 'uma-vez']);
$pasta = sys_get_temp_dir() . '/cardapim-ifood-' . md5(dirname(__DIR__));

/** Atende uma loja com trava propria: se outro processo ainda estiver nela, pula (nunca duas ao mesmo tempo). */
$atender = static function (PDO $db, int $id, bool $situacao) use ($pasta): void {
    $trava = fopen($pasta . '-loja-' . $id . '.lock', 'c');
    if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
        return;
    }
    try {
        $r = (new RotinaIfood($db))->rodar($id, $situacao);
        if ($r['avisos'] > 0 || $r['acoes'] > 0 || $r['itens'] > 0 || $r['erro'] !== null) {
            echo date('Y-m-d H:i:s') . sprintf(' iFood restaurante %d: %d aviso(s), %d tratado(s), %d acao(oes), %d item(ns)%s', $id, $r['avisos'], $r['tratados'], $r['acoes'], $r['itens'],
                $r['erro'] !== null ? '. Erro: ' . $r['erro'] : '') . "\n";
        }
    } finally {
        flock($trava, LOCK_UN);
        fclose($trava);
    }
};

if (isset($opcoes['lojas'])) {
    $db = Database::connect();
    foreach (explode(',', (string) $opcoes['lojas']) as $par) { // "posicao:id"
        [$posicao, $id] = array_map('intval', explode(':', $par) + [0, 0]);
        if ($id > 0) {
            $atender($db, $id, RotinaIfood::consultaSituacao($posicao, (int) ($opcoes['total'] ?? 1), (int) ($opcoes['rodada'] ?? 0)));
        }
    }
    exit(0);
}

// Uma rotina principal por vez: se a anterior ainda estiver rodando, esta sai sem fazer nada.
$trava = fopen($pasta . '.lock', 'c');
if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$rodadas = isset($opcoes['uma-vez']) ? 1 : 2;
$inicio = time();
try {
    for ($rodada = 0; $rodada < $rodadas; $rodada++) {
        if ($rodada > 0) {
            $espera = $inicio + 30 - time();
            if ($espera > 0) {
                sleep($espera);
            }
        }
        $db = Database::connect();
        $lojas = IfoodConta::restaurantesConectados($db);
        $numero = intdiv(time(), 30); // numero da rodada desde sempre: reveza a consulta da situacao
        $partes = RotinaIfood::dividir($lojas);
        if (count($partes) === 1) {
            foreach ($lojas as $posicao => $id) {
                $atender($db, $id, isset($opcoes['uma-vez']) || RotinaIfood::consultaSituacao($posicao, count($lojas), $numero));
            }
            continue;
        }
        $posicoes = array_flip($lojas);
        $processos = [];
        foreach ($partes as $parte) {
            $lista = implode(',', array_map(static fn (int $id): string => $posicoes[$id] . ':' . $id, $parte));
            $p = proc_open([PHP_BINARY, __FILE__, '--lojas=' . $lista, '--rodada=' . $numero, '--total=' . count($lojas)], [1 => STDOUT, 2 => STDERR], $canos);
            if (is_resource($p)) {
                $processos[] = $p;
            }
        }
        foreach ($processos as $p) {
            proc_close($p); // espera terminar: o limite de tempo de cada chamada ao iFood impede ficar preso
        }
    }
} catch (Throwable $exception) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' Rotina do iFood falhou: ' . get_class($exception) . ': ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    flock($trava, LOCK_UN);
}
