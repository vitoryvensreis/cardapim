<?php

declare(strict_types=1);

// Cuidados contra bloqueio do WhatsApp da loja: PARAR/VOLTAR, menos avisos, ritmo de envio e freio. Banco de CI, em transacao.
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Pedidos\AvisosWhatsApp;
use Cardapim\Services\WhatsApp\FilaWhatsApp;
use Cardapim\Services\WhatsApp\SaidaWhatsApp;

$ok = static function (bool $certo, string $nome): void {
    if (!$certo) {
        throw new RuntimeException('FALHOU: ' . $nome);
    }
    echo "ok: $nome\n";
};
$waha = new class extends WahaApi {
    public array $enviadas = [];
    public ?IntegracaoErro $erro = null;
    public ?string $pn = null;
    public function configurado(): bool { return true; }
    public function numeroDoLid(string $sessao, string $lid): ?string { return $this->pn; }
    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        if ($this->erro !== null) {
            throw $this->erro;
        }
        $this->enviadas[] = [$telefone, $mensagem];
    }
};

/* Comando: so a mensagem inteira */
foreach (['PARAR', 'Parar.', 'não quero receber mais mensagens', 'sair'] as $t) {
    $ok(SaidaWhatsApp::comando($t) === 'parar', "entende: $t");
}
$ok(SaidaWhatsApp::comando('Voltar') === 'voltar' && SaidaWhatsApp::comando('pode parar no portão') === null && SaidaWhatsApp::comando('quando vai sair?') === null && SaidaWhatsApp::comando('quero uma pizza') === null, 'conversa normal nao e pedido de saida');

$db = Database::connect();
$db->beginTransaction();
$batida = null;
try {
    $loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
    $outra = (int) $db->query("SELECT id FROM restaurantes WHERE id <> $loja LIMIT 1")->fetchColumn();
    $repo = new IntegracaoRepository($db);
    $sessao = 'deliveryzim_r' . $loja . '_a1b2c3d4';
    $repo->salvar($loja, 'whatsapp', ['status' => 'conectado', 'credenciais' => ['token' => 'tok'], 'dados' => ['sessao' => $sessao, 'provedor' => 'waha']]);
    $repo->limpar($loja, 'whatsapp_oficial');
    $msg = static fn (string $texto, string $de = '558588887777@c.us'): array => ['id' => 'false_' . $de . '_X', 'from' => $de, 'fromMe' => false, 'timestamp' => time(), 'body' => $texto];
    $pedido = static function (string $tel, string $tipo = 'retirada') use ($db, $loja): int {
        $db->prepare("INSERT INTO pedidos (id_restaurante, numero, origem, tipo, status, subtotal, total, forma_pagamento, cliente_nome, cliente_whatsapp, chave_idempotencia) VALUES (?, ?, 'cardapio', 'retirada', 'recebido', 10, 10, 'dinheiro', 'Ana', ?, ?)")
            ->execute([$loja, random_int(100000, 999999), $tel, bin2hex(random_bytes(16))]);
        return (int) $db->lastInsertId();
    };
    $limpar = static fn () => $db->exec("DELETE FROM pedido_avisos WHERE id_restaurante = $loja");
    $situacao = static fn (int $id): string => (string) $db->query("SELECT CONCAT(status, '|', COALESCE(ultimo_erro, '')) FROM pedido_avisos WHERE id_pedido = $id")->fetchColumn();
    $limpar();
    $db->exec("DELETE FROM whatsapp_saidas WHERE id_restaurante IN ($loja, $outra)");

    /* Avisos padrao de loja nova e escolha da loja */
    $db->exec("DELETE FROM restaurante_avisos_whatsapp WHERE id_restaurante = $loja");
    $ok(AvisosWhatsApp::ligados($db, $loja) === ['recebido', 'agendado', 'pronto', 'saiu_entrega', 'cancelado'] && AvisosWhatsApp::prontoSoRetirada($db, $loja), 'loja nova comeca com menos avisos');
    AvisosWhatsApp::salvarLigados($db, $loja, array_keys(AvisosWhatsApp::EVENTOS));
    $ok(count(AvisosWhatsApp::ligados($db, $loja)) === count(AvisosWhatsApp::EVENTOS) && !AvisosWhatsApp::prontoSoRetirada($db, $loja), 'escolha da loja vale');
    AvisosWhatsApp::salvarLigados($db, $loja, ['pronto'], true);
    $ok(AvisosWhatsApp::ligados($db, $loja) === ['pronto'] && AvisosWhatsApp::enfileirar($db, $loja, $pedido('85988887777'), 'pronto'), 'retirada recebe o aviso de pronto');
    AvisosWhatsApp::salvarLigados($db, $loja, array_keys(AvisosWhatsApp::EVENTOS), true);

    /* PARAR: avisos, com ou sem o nono digito, so nesta loja */
    $limpar();
    $ok(!SaidaWhatsApp::receber($db, $loja, $msg('oi')), 'mensagem comum segue para o bot');
    $ok(SaidaWhatsApp::receber($db, $loja, $msg('PARAR')) && SaidaWhatsApp::receber($db, $loja, $msg('oi')), 'depois de PARAR nada automatico responde');
    $ok(SaidaWhatsApp::telefoneSaiu($db, $loja, '85988887777') && !SaidaWhatsApp::telefoneSaiu($db, $outra, '85988887777') && SaidaWhatsApp::total($db, $loja) === 1, 'vale so nesta loja');
    $p = $pedido('85988887777');
    AvisosWhatsApp::enfileirar($db, $loja, $p, 'recebido');
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $waha);
    $ok($waha->enviadas === [] && str_starts_with($situacao($p), 'ignorado|O cliente pediu'), 'aviso nao sai para quem pediu para parar');
    $ok(!SaidaWhatsApp::receber($db, $loja, ['fromMe' => true] + $msg('PARAR', '5585911112222@c.us')) && !SaidaWhatsApp::receber($db, $loja, $msg('PARAR', '1203630@g.us')), 'mensagem da loja e grupo nao contam');
    SaidaWhatsApp::receber($db, $loja, $msg('voltar'));
    $ok(!SaidaWhatsApp::telefoneSaiu($db, $loja, '85988887777') && !SaidaWhatsApp::receber($db, $loja, $msg('oi')), 'VOLTAR desfaz');

    /* Contato sem numero visivel: a saida vale tambem para o telefone */
    $lid = '123456789012345@lid';
    SaidaWhatsApp::receber($db, $loja, $msg('parar', $lid));
    $waha->pn = '5585977776666';
    SaidaWhatsApp::enviarConfirmacao($db, $loja, $lid, $sessao, false, $waha);
    $ok($waha->enviadas[0][0] === $lid && str_contains($waha->enviadas[0][1], 'VOLTAR') && SaidaWhatsApp::telefoneSaiu($db, $loja, '85977776666'), 'confirma uma vez e bloqueia o telefone do contato');

    /* Ritmo: com a fila propria rodando, um aviso por vez */
    $limpar();
    $waha->enviadas = [];
    $batida = FilaWhatsApp::arquivo(FilaWhatsApp::slot($loja), 'heartbeat');
    $criei = !is_file($batida);
    @mkdir(dirname($batida), 0775, true);
    touch($batida);
    $a = $pedido('85911110001');
    $b = $pedido('85911110002');
    AvisosWhatsApp::enfileirar($db, $loja, $a, 'recebido');
    AvisosWhatsApp::enfileirar($db, $loja, $b, 'recebido');
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $waha);
    $ok(count($waha->enviadas) === 1 && $situacao($b) === 'pendente|', 'segundo aviso espera alguns segundos');
    $ok((int) $db->query("SELECT tentativas FROM pedido_avisos WHERE id_pedido = $b")->fetchColumn() === 0, 'esperar nao gasta tentativa');
    $db->exec("UPDATE pedido_avisos SET enviado_em = '" . date('Y-m-d H:i:s', time() - 10) . "' WHERE id_pedido = $a");
    $db->exec("UPDATE pedido_avisos SET proxima_tentativa_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE id_pedido = $b");
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $waha);
    $ok(count($waha->enviadas) === 2, 'e sai em seguida');
    if ($criei) {
        unlink($batida);
    }
    $batida = null;

    /* Freio: 5 falhas seguidas pausam, sem perder o que estava na fila */
    $limpar();
    $waha->enviadas = [];
    $waha->erro = new IntegracaoErro('Recusado', IntegracaoErro::ENVIO_INCERTO);
    $ids = [];
    for ($i = 1; $i <= 6; $i++) {
        $ids[] = $x = $pedido('8592222000' . $i);
        AvisosWhatsApp::enfileirar($db, $loja, $x, 'recebido');
    }
    AvisosWhatsApp::enviarPendentes($db, $loja, 10, $waha);
    $ok(AvisosWhatsApp::freio($repo->buscar($loja, 'whatsapp')) !== null && $situacao($ids[4]) !== 'pendente|' && $situacao($ids[5]) === 'pendente|', 'cinco falhas seguidas pausam os avisos');
    $waha->erro = null;
    $db->exec("UPDATE pedido_avisos SET proxima_tentativa_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE status = 'pendente' AND id_restaurante = $loja");
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $waha);
    $ok($waha->enviadas === [], 'pausado: nada sai');
    $dados = $repo->buscar($loja, 'whatsapp')['dados'];
    $dados['avisos_pausados_ate'] = date('Y-m-d H:i:s', time() - 1);
    $repo->salvar($loja, 'whatsapp', ['dados' => $dados]);
    $db->exec("UPDATE pedido_avisos SET proxima_tentativa_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE status = 'pendente' AND id_restaurante = $loja");
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $waha);
    $ok(count($waha->enviadas) === 1 && AvisosWhatsApp::freio($repo->buscar($loja, 'whatsapp')) === null, 'passou a pausa: volta sozinho');
    echo "OK: cuidados contra bloqueio do WhatsApp.\n";
} finally {
    $db->rollBack();
    if ($batida !== null) {
        @unlink($batida);
    }
}
