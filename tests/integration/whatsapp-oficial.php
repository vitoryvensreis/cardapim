<?php

declare(strict_types=1);

// WhatsApp oficial (Meta) como canal da loja: recebimento, bot, janela de 24 horas, modelos e renovacao da autorizacao.
// Precisa de banco (CI). Tudo dentro de uma transacao; nada sai para a internet (Graph API falsa).
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\MetaEvento;
use Cardapim\Modules\Integracoes\MetaOficialApi;
use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\MetaRestauranteRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Pedidos\AvisosWhatsApp;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Services\Plataforma\MetaRestaurantesConfig;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Services\WhatsApp\WhatsAppOficial;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RespostaHttp;
use Cardapim\Shared\Seguranca\Cripto;

$ok = static function (bool $certo, string $nome): void {
    if (!$certo) {
        throw new RuntimeException('FALHOU: ' . $nome);
    }
    echo "ok: $nome\n";
};

/** Graph API falsa: responde pelo caminho e guarda as chamadas. */
final class GraphFalsa extends ClienteHttp
{
    /** @var list<array{metodo:string,url:string,corpo:mixed}> */
    public array $chamadas = [];
    /** @var array<string, array{0:int,1:array<string,mixed>}> trecho da URL => resposta */
    public array $respostas = [];
    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->chamadas[] = compact('metodo', 'url', 'corpo');
        foreach ($this->respostas as $trecho => [$status, $dados]) {
            if (str_contains($url, $trecho)) {
                return new RespostaHttp($status, (string) json_encode($dados));
            }
        }
        return new RespostaHttp(200, '{"success":true,"messages":[{"id":"wamid.OK"}]}');
    }
    /** @return list<mixed> */
    public function enviadas(): array
    {
        return array_values(array_filter(array_column($this->chamadas, 'corpo'), static fn (mixed $c): bool => is_array($c) && isset($c['type'])));
    }
}

$db = Database::connect();
$db->beginTransaction();
try {
    $loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
    $outra = 987654322;
    $db->exec("UPDATE restaurantes SET sempre_aberto = 1, status_rest = 'ativo' WHERE id = $loja");
    $db->exec("DELETE FROM bot_conversas WHERE id_restaurante = $loja");
    $db->exec("DELETE FROM meta_restaurantes WHERE id_restaurante = $loja");
    $waba = '9876543210';
    $phone = '9876543211';
    $token = 'token-meta-loja-1234567890';
    $contas = new MetaRestauranteRepository($db);
    $integracoes = new IntegracaoRepository($db);

    /* Conexao mantendo o aplicativo: numero ja registrado; duas lojas na mesma conta, nunca no mesmo numero */
    $contas->vincular($loja, $waba, $phone, '+55 85 99999-0000', $token, true, time() + 60 * 86400);
    $conta = $contas->buscar($loja);
    $ok((int) $conta['registrado'] === 1 && (int) $conta['coexistencia'] === 1 && $conta['expira_em'] !== null, 'numero do aplicativo entra registrado e com validade');
    $contas->marcar($loja, 'inscrito', $conta);
    $contas->vincular($outra, $waba, '9876543299', '+55 85 98888-0000', 'token-da-outra-loja-123456');
    $contas->marcar($outra, 'inscrito', $contas->buscar($outra));
    $ok(count($contas->contasPorWaba($waba)) === 2, 'duas lojas na mesma conta com numeros diferentes');
    try {
        $contas->vincular($loja, $waba, '9876543000', 'x', $token);
        $ok(false, 'trocar de numero sem desconectar');
    } catch (DomainException) {
        $ok(true, 'trocar de numero exige desconectar antes');
    }

    $valor = static fn (array $v, string $campo = 'messages', ?string $p = null): array => ['id' => $waba, 'changes' => [['field' => $campo,
        'value' => ['metadata' => ['phone_number_id' => $p ?? $phone]] + $v]]];
    $msg = static fn (string $texto, string $id, string $de = '5585988887777'): array => ['from' => $de, 'id' => 'wamid.' . $id . '+/=', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $texto]];
    $conversas = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM bot_mensagens WHERE id_restaurante = $loja")->fetchColumn();

    /* Conectada mas nao escolhida: nada entra no bot */
    BotWhatsApp::salvar($db, $loja, ['liberado' => 1, 'ativo' => 1, 'pausado_ate' => null, 'espera_max' => 0]);
    $integracoes->limpar($loja, 'whatsapp_oficial');
    WhatsAppOficial::receber($db, $valor(['messages' => [$msg('oi', 'A0')]]));
    $ok($conversas() === 0 && !WhatsAppOficial::emUso($db, $loja), 'so vale depois que a loja escolhe usar');

    /* Em uso: a mensagem vai para o bot, sem repetir, e abre a janela */
    WhatsAppOficial::ligar($db, $loja, $contas->buscar($loja), $token);
    $entrada = $valor(['messages' => [$msg('Oi, boa noite!', 'A1')]]);
    WhatsAppOficial::receber($db, $entrada);
    WhatsAppOficial::receber($db, $entrada);
    $ok($conversas() === 1, 'webhook repetido grava uma vez');
    $ok(WhatsAppOficial::janelaAberta($db, $loja, '558588887777') && !WhatsAppOficial::janelaAberta($db, $loja, '5585977776666') && !WhatsAppOficial::janelaAberta($db, $outra, '5585988887777'),
        'janela de 24 horas por loja e contato, com ou sem o nono digito');
    WhatsAppOficial::receber($db, $valor(['messages' => [$msg('oi', 'B1')]], 'messages', '1112223334'));
    WhatsAppOficial::receber($db, $valor(['messages' => [$msg('oi', 'B2')]], 'messages', '9876543299'));
    $ok($conversas() === 1, 'numero desconhecido ou de outra loja nao entra nesta');

    $http = new GraphFalsa();
    $api = new MetaOficialApi($phone, $token, $http, $http);
    $rodar = static function () use ($db, $api): void {
        $db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE processar_em IS NOT NULL");
        foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
            BotWhatsApp::processarFila($db, $s, null, $api);
        }
    };
    $rodar();
    $enviadas = $http->enviadas();
    $ok(count($enviadas) === 1 && $enviadas[0]['to'] === '5585988887777' && str_contains($enviadas[0]['text']['body'], 'restaurante-modelo-cardapim'), 'bot responde pela API oficial com o link');
    $ok(($http->chamadas[0]['corpo']['status'] ?? '') === 'read' && $http->chamadas[0]['corpo']['message_id'] === 'wamid.A1+/=', 'marca como lida com o id original');

    /* Alguem da loja responde pelo celular: o bot sai da conversa */
    $db->exec("UPDATE bot_mensagens SET criado_em = '" . date('Y-m-d H:i:s', time() - 60) . "' WHERE id_restaurante = $loja");
    WhatsAppOficial::receber($db, $valor(['message_echoes' => [['from' => '5585999990000', 'to' => '5585988887777', 'id' => 'wamid.ECO1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Oi, aqui é a Ana']]]], 'smb_message_echoes'));
    $ok($db->query("SELECT motivo_pausa FROM bot_conversas WHERE id_restaurante = $loja AND telefone = '5585988887777'")->fetchColumn() === 'Alguém da loja respondeu', 'resposta pelo celular pausa o bot');

    /* Cliente com nome de usuario, sem telefone visivel */
    WhatsAppOficial::receber($db, $valor(['messages' => [['from_user_id' => 'BR.13491208655302', 'id' => 'wamid.USR1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'oi']]]]));
    $http->chamadas = [];
    $rodar();
    $enviadas = $http->enviadas();
    $ok(count($enviadas) === 1 && $enviadas[0]['recipient'] === 'BR.13491208655302' && !isset($enviadas[0]['to']), 'responde cliente sem telefone visivel');
    $ok(MetaEvento::usuario('5585988887777') === null && MetaEvento::usuario('123456789012@lid') === null, 'telefone e LID comum nao viram usuario da Meta');

    /* Avisos do pedido: texto da loja dentro das 24 horas, modelo fora delas */
    $pedido = static function (string $tel) use ($db, $loja): int {
        $db->prepare("INSERT INTO pedidos (id_restaurante, numero, origem, tipo, status, subtotal, total, forma_pagamento, cliente_nome, cliente_whatsapp, chave_idempotencia) VALUES (?, ?, 'cardapio', 'retirada', 'recebido', 10, 10, 'dinheiro', 'Ana', ?, ?)")
            ->execute([$loja, random_int(100000, 999999), $tel, bin2hex(random_bytes(16))]);
        return (int) $db->lastInsertId();
    };
    AvisosWhatsApp::salvarLigados($db, $loja, array_keys(AvisosWhatsApp::EVENTOS));
    $db->exec("DELETE FROM pedido_avisos WHERE id_restaurante = $loja");
    $http->chamadas = [];
    $dentro = $pedido('85988887777');
    $fora = $pedido('85977776666');
    $ok(AvisosWhatsApp::enfileirar($db, $loja, $dentro, 'recebido') && AvisosWhatsApp::enfileirar($db, $loja, $fora, 'recebido'), 'avisos entram na fila com o WhatsApp oficial');
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, $api);
    $enviadas = $http->enviadas();
    $ok(count($enviadas) === 2 && $enviadas[0]['type'] === 'text' && $enviadas[1]['type'] === 'template', 'texto dentro da janela, modelo fora dela');
    $m = $enviadas[1];
    $ok($m['template']['name'] === 'deliveryzim_v1_recebido' && count($m['template']['components'][0]['parameters']) === 3 && str_ends_with($m['template']['components'][0]['parameters'][2]['text'], '/pedido/' . $fora), 'modelo leva loja, numero e link do pedido certo');
    $ok((int) $db->query("SELECT COUNT(*) FROM pedido_avisos WHERE id_restaurante = $loja AND status = 'enviado'")->fetchColumn() === 2, 'avisos marcados como enviados');

    /* A Meta avisa depois que nao entregou */
    WhatsAppOficial::receber($db, $valor(['statuses' => [['id' => 'wamid.X', 'status' => 'failed', 'biz_opaque_callback_data' => $m['biz_opaque_callback_data']]]]));
    $ok($db->query("SELECT status FROM pedido_avisos WHERE id_pedido = $fora")->fetchColumn() === 'falhou', 'falha de entrega aparece para a loja');

    /* Janela fechou no caminho: cai no modelo */
    $http->respostas = [];
    $recusaTexto = new class extends ClienteHttp {
        public array $tipos = [];
        public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
        {
            $this->tipos[] = $corpo['type'];
            return $corpo['type'] === 'text' ? new RespostaHttp(400, '{"error":{"code":131047}}') : new RespostaHttp(200, '{"messages":[{"id":"wamid.M"}]}');
        }
    };
    AvisosWhatsApp::enfileirar($db, $loja, $dentro, 'cancelado');
    $db->exec("UPDATE pedidos SET status = 'cancelado' WHERE id = $dentro");
    $db->prepare("INSERT IGNORE INTO pedido_avisos (id_restaurante, id_pedido, evento, mensagem, status, tentativas, proxima_tentativa_em, criado_em) VALUES (?, ?, 'cancelado', 'x', 'pendente', 0, ?, ?)")
        ->execute([$loja, $dentro, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
    AvisosWhatsApp::enviarPendentes($db, $loja, 5, new MetaOficialApi($phone, $token, $recusaTexto));
    $ok($recusaTexto->tipos === ['text', 'template'], 'fora da janela segundo a Meta: tenta o modelo');

    /* Modelos: cria so os que faltam */
    $http->chamadas = [];
    $http->respostas = ['fields=name' => [200, ['data' => [['name' => 'deliveryzim_v1_recebido', 'status' => 'APPROVED', 'language' => 'pt_BR']]]]];
    $ok(WhatsAppOficial::criarModelos(new MetaRestauranteApi($http), $waba, $token) === count(AvisosWhatsApp::EVENTOS) - 1, 'cria os modelos que faltam');
    foreach (WhatsAppOficial::MODELOS as $evento => [$texto, $extras]) {
        $ok(preg_match_all('/\{\{\d\}\}/', $texto) === 3 + count($extras) && preg_match('/\A\{\{|\}\}\s*\.?\z/', $texto) !== 1, "modelo $evento com exemplos para todas as variaveis");
    }

    /* Autorizacao: renova antes de vencer, nos dois lugares */
    (new MetaWebhookRepository($db))->salvar(['waba_id' => '5555555555', 'app_secret' => str_repeat('a', 32), 'verify_token' => str_repeat('b', 32)]);
    $db->exec("UPDATE meta_restaurantes SET verificado_em = '" . date('Y-m-d H:i:s') . "'");
    $venceEm = static fn (int $dias): bool => $db->prepare('UPDATE meta_restaurantes SET expira_em = ?, verificado_em = NULL WHERE id_restaurante = ?')->execute([date('Y-m-d H:i:s', time() + $dias * 86400), $loja]);
    $novo = 'token-novo-da-meta-1234567890';
    $http->respostas = [
        'input_token=' . $token => [200, ['data' => ['is_valid' => true, 'expires_at' => time() + 10 * 86400]]],
        'input_token=' . $novo => [200, ['data' => ['is_valid' => true, 'expires_at' => time() + 60 * 86400]]],
        'fb_exchange_token' => [200, ['access_token' => $novo, 'expires_in' => 5183944]],
    ];
    $venceEm(10);
    $graph = new MetaRestauranteApi($http);
    $ok(WhatsAppOficial::manter($db, $graph) === 1 && WhatsAppOficial::manter($db, $graph) === 0, 'confere uma vez, nao a cada minuto');
    $conta = $contas->buscar($loja);
    $ok(Cripto::decifrar($conta['credenciais']) === $novo && $integracoes->credenciais($loja, 'whatsapp_oficial')['token'] === $novo && strtotime($conta['expira_em']) > time() + 59 * 86400 - 60 && $conta['alerta'] === null, 'renova sozinho e troca no canal em uso');

    /* Nao renovou: avisa perto do fim, sem parar; vencida: para e avisa */
    $http->respostas = ['input_token=' => [200, ['data' => ['is_valid' => true, 'expires_at' => time() + 5 * 86400]]], 'fb_exchange_token' => [400, ['error' => ['code' => 1]]]];
    $venceEm(5);
    WhatsAppOficial::manter($db, $graph);
    $ok(str_contains((string) $contas->buscar($loja)['alerta'], 'vence em') && $integracoes->buscar($loja, 'whatsapp_oficial')['status'] === 'conectado', 'perto de vencer: avisa e segue funcionando');
    $http->respostas = ['input_token=' => [200, ['data' => ['is_valid' => false]]]];
    $venceEm(-1);
    WhatsAppOficial::manter($db, $graph);
    $ok($integracoes->buscar($loja, 'whatsapp_oficial')['status'] === 'erro', 'vencida: a loja ve o alerta');
    WhatsAppOficial::ligar($db, $loja, $contas->buscar($loja), $novo);
    $http->respostas = ['input_token=' => [503, []]];
    $venceEm(5);
    WhatsAppOficial::manter($db, $graph);
    $ok($integracoes->buscar($loja, 'whatsapp_oficial')['status'] === 'conectado', 'Meta fora do ar nao derruba a loja');

    /* Desconectou no aplicativo do celular */
    WhatsAppOficial::receber($db, ['id' => $waba, 'changes' => [['field' => 'account_update', 'value' => ['event' => 'PARTNER_REMOVED', 'waba_info' => ['waba_id' => $waba]]]]]);
    $ok($integracoes->buscar($loja, 'whatsapp_oficial')['ultimo_erro'] === WhatsAppOficial::ALERTA_REMOVIDO, 'desconexao pelo celular vira alerta');
    WhatsAppOficial::receber($db, ['id' => $waba, 'changes' => [['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_RECONNECTED']]]]);
    $ok($integracoes->buscar($loja, 'whatsapp_oficial')['status'] === 'conectado', 'reconexao tira o alerta');

    /* Os dois numeros juntos: QR Code e oficial */
    $wahaFalso = new class extends WahaApi {
        public array $enviadas = [];
        public function configurado(): bool { return true; }
        public function visto(string $sessao, string $chat, array $ids): void {}
        public function digitando(string $sessao, string $chat, bool $ligar): void {}
        public function numeroDoLid(string $sessao, string $lid): ?string { return null; }
        public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void { $this->enviadas[] = $telefone; }
    };
    $integracoes->salvar($loja, 'whatsapp', ['status' => 'conectado', 'credenciais' => ['token' => 'tok'], 'dados' => ['sessao' => WhatsAppProvedores::novaSessao($loja), 'provedor' => 'waha', 'numero' => '5585966665555']]);
    $ok(array_keys($integracoes->whatsapps($loja)) === ['whatsapp', 'whatsapp_oficial'], 'QR Code e oficial conectados juntos');
    $sessaoQr = $integracoes->buscar($loja, 'whatsapp')['dados']['sessao'];
    $sessaoOficial = $integracoes->buscar($loja, 'whatsapp_oficial')['dados']['sessao'];
    $ok($integracoes->donoDaSessaoWhatsApp($sessaoQr) === ['id' => $loja, 'canal' => 'whatsapp'] && $integracoes->donoDaSessaoWhatsApp($sessaoOficial) === ['id' => $loja, 'canal' => 'whatsapp_oficial'], 'cada sessao sabe a sua conexao');

    $porQr = static fn (string $id, string $de = '5585944443333'): bool => BotWhatsApp::receber($db, $loja, ['id' => 'false_' . $de . '@c.us_' . $id, 'from' => $de . '@c.us', 'fromMe' => false, 'timestamp' => time(), 'body' => 'oi', 'hasMedia' => false]);
    $porOficial = static fn (string $id, string $de = '5585944443333') => WhatsAppOficial::receber($db, $valor(['messages' => [$msg('oi', $id, $de)]]));
    $canais = static fn (string $tel = '5585944443333'): string => (string) $db->query("SELECT GROUP_CONCAT(canal ORDER BY canal) FROM bot_conversas WHERE id_restaurante = $loja AND telefone = '$tel'")->fetchColumn();
    $limpar = static fn () => $db->exec("DELETE FROM bot_conversas WHERE id_restaurante = $loja");
    $limpar();
    $porQr('Q1');
    $porOficial('OF1');
    $ok($canais() === 'whatsapp,whatsapp_oficial', 'o mesmo cliente tem uma conversa em cada numero');
    $db->exec("UPDATE bot_conversas SET processar_em = NULL WHERE id_restaurante = $loja AND canal = 'whatsapp'");
    $http->chamadas = [];
    $http->respostas = [];
    $rodar();
    $ok(count($http->enviadas()) === 1 && $wahaFalso->enviadas === [], 'conversa do oficial responde pelo oficial');
    $db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE id_restaurante = $loja AND canal = 'whatsapp'");
    foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
        BotWhatsApp::processarFila($db, $s, null, $wahaFalso);
    }
    $ok($wahaFalso->enviadas === ['5585944443333'], 'conversa do QR Code responde pelo QR Code');

    foreach (['whatsapp' => 'QR Code', 'whatsapp_oficial' => 'oficial'] as $so => $nome) {
        $limpar();
        BotWhatsApp::salvar($db, $loja, ['canais' => $so]);
        $porQr('S1' . $so);
        $porOficial('S2');
        $ok($canais() === $so, "bot so no $nome: o outro numero fica sem bot");
    }
    BotWhatsApp::salvar($db, $loja, ['canais' => 'todos']);
    $limpar();
    $porQr('L1', '5585999990000');
    $porOficial('L2', '5585966665555');
    $ok((int) $db->query("SELECT COUNT(*) FROM bot_conversas WHERE id_restaurante = $loja")->fetchColumn() === 0, 'um numero da loja nao conversa com o bot do outro');

    /* Avisos: um numero so, a escolha da loja; pedido do bot segue na conversa dele */
    $enviarAviso = static function (int $id) use ($db, $loja, $http): string {
        $db->exec("DELETE FROM pedido_avisos WHERE id_restaurante = $loja");
        AvisosWhatsApp::enfileirar($db, $loja, $id, 'recebido');
        $http->chamadas = [];
        // Sem provedor injetado: a conexao escolhida aparece no erro de cada uma (nada sai para a internet).
        AvisosWhatsApp::enviarPendentes($db, $loja, 5);
        return (string) $db->query("SELECT CONCAT(status, '|', COALESCE(ultimo_erro, '')) FROM pedido_avisos WHERE id_restaurante = $loja")->fetchColumn();
    };
    $ok(AvisosWhatsApp::canal($db, $loja) === 'whatsapp', 'avisos saem pelo QR Code por padrao');
    $integracoes->salvar($loja, 'whatsapp', ['status' => 'erro']);
    $ok(str_contains($enviarAviso($pedido('85933332222')), 'desconectado'), 'QR Code caido: o aviso espera, nao vai pelo oficial sem a loja pedir');
    $integracoes->salvar($loja, 'whatsapp', ['status' => 'conectado']);
    AvisosWhatsApp::salvarCanal($db, $loja, 'whatsapp_oficial');
    $integracoes->salvar($loja, 'whatsapp_oficial', ['status' => 'erro']);
    $ok(AvisosWhatsApp::canal($db, $loja) === 'whatsapp_oficial' && str_contains($enviarAviso($pedido('85933332222')), 'desconectado'), 'avisos pelo oficial quando a loja escolhe');
    AvisosWhatsApp::salvarCanal($db, $loja, 'qualquer');
    $ok(AvisosWhatsApp::canal($db, $loja) === 'whatsapp_oficial', 'escolha invalida nao grava');
    AvisosWhatsApp::salvarCanal($db, $loja, 'whatsapp');
    $limpar();
    $integracoes->salvar($loja, 'whatsapp_oficial', ['status' => 'conectado']);
    $porOficial('PB', '5585922221111');
    $integracoes->salvar($loja, 'whatsapp_oficial', ['status' => 'erro']);
    $doBot = $pedido('85922221111');
    $db->exec("UPDATE pedidos SET origem = 'whatsapp' WHERE id = $doBot");
    $ok(str_contains($enviarAviso($doBot), 'desconectado'), 'pedido fechado com o bot avisa pela conversa dele');

    /* Boas-vindas saem pelo numero que recebeu */
    $integracoes->salvar($loja, 'whatsapp_oficial', ['status' => 'conectado']);
    BotWhatsApp::salvar($db, $loja, ['ativo' => 0]);
    SaudacaoWhatsApp::salvar($db, $loja, true, 'Oi {{cardapio}}');
    $db->exec("DELETE FROM whatsapp_saudacao_diaria WHERE id_restaurante = $loja");
    $porOficial('BV', '5585911112222');
    $ok($db->query("SELECT canal FROM whatsapp_saudacao_diaria WHERE id_restaurante = $loja")->fetchColumn() === 'whatsapp_oficial', 'boas-vindas pelo numero que recebeu');

    /* Deixar de usar um nao mexe no outro */
    $ok(WhatsAppOficial::desligar($db, $loja) && !WhatsAppOficial::emUso($db, $loja) && !empty($contas->buscar($loja)['credenciais']), 'parar de usar mantem o numero conectado');
    $ok($integracoes->buscar($loja, 'whatsapp')['status'] === 'conectado', 'nao mexe no WhatsApp por QR Code');

    /* Administracao desliga o oficial em uma loja so */
    $config = new MetaRestaurantesConfig($db);
    $config->salvar('1234567890', '9876543210', 'restaurante-modelo-cardapim', true, true);
    $ok($config->liberado('restaurante-modelo-cardapim'), 'liberado para todas');
    $db->exec("UPDATE restaurantes SET whatsapp_oficial = 0 WHERE id = $loja");
    $ok(!$config->liberado('restaurante-modelo-cardapim'), 'desligado nesta loja');
    echo "OK: WhatsApp oficial das lojas.\n";
} finally {
    $db->rollBack();
}
