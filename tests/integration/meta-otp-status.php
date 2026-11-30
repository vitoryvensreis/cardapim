<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Repositories\Plataforma\MetaOtpEnvioRepository;

$db = Database::connect();
$repo = new MetaOtpEnvioRepository($db);
$id = bin2hex(random_bytes(16));
$teste = bin2hex(random_bytes(16));
$phone = '123456789';
$msg = 'wamid.ci.' . $id;
$db->beginTransaction();
try {
    $repo->criar($id, $phone, 'login');
    $repo->criar($teste, $phone, 'teste');
    $repo->registrar($id, 'outro', $msg, 3);
    if ($repo->falhou($id)) {
        throw new RuntimeException('Evento de remetente diferente não pode alterar envio.');
    }
    $repo->registrar($id, $phone, $msg, 3);
    $repo->registrar($id, $phone, $msg, 1);
    if (!$repo->falhou($id)) {
        throw new RuntimeException('Aceite tardio não pode apagar falha.');
    }
    $repo->registrarPorMensagem($phone, $msg, 4);
    $repo->registrarPorMensagem($phone, $msg, 3);
    $q = $db->prepare('SELECT situacao FROM meta_otp_envios WHERE id = ?');
    $q->execute([$id]);
    if ((int) $q->fetchColumn() !== 4) {
        throw new RuntimeException('Entrega não pode regredir.');
    }
    $repo->registrar($id, $phone, 'wamid.errado', 5);
    $q->execute([$id]);
    if ((int) $q->fetchColumn() !== 4) {
        throw new RuntimeException('Outro ID de mensagem não pode alterar envio.');
    }
    $repo->registrarPorMensagem($phone, $msg, 5);
    $repo->registrarPorMensagem($phone, $msg, 5);
    $q->execute([$id]);
    if ((int) $q->fetchColumn() !== 5) {
        throw new RuntimeException('Leitura deve ser idempotente.');
    }
    $repo->falhaImediata($teste);
    if ($repo->falhou($teste)) {
        throw new RuntimeException('Teste não pode alterar fallback de login.');
    }
    echo "OK: estados Meta OTP, isolamento e idempotência.\n";
} finally {
    $db->rollBack();
}
