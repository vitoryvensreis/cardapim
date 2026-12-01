<?php

declare(strict_types=1);

// WAHA (motor GOWS) sem rede: cliente HTTP falso, escolha do servidor, assinatura e conversao do webhook.
// php tests/unit/whatsapp-waha.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\RecuperacaoDeSessao;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Modules\Integracoes\WebhookDeMensagens;
use Cardapim\Modules\Integracoes\WhatsAppProvedores as P;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use Cardapim\Services\WhatsApp\EventoWaha as E;
use Cardapim\Services\WhatsApp\VigiaWhatsApp as V;
use Cardapim\Services\WhatsApp\TesteWhatsApp as T;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RespostaHttp;

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    if (!$cond) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};
$erro = static function (callable $f): ?string {
    try {
        $f();
    } catch (IntegracaoErro $e) {
        return $e->getMessage();
    }
    return null;
};

final class ClienteFalsoWaha extends ClienteHttp
{
    /** @var list<array{metodo:string,url:string,cabecalhos:array<string,string>,corpo:mixed}> */
    public array $pedidos = [];

    /** @param list<RespostaHttp> $respostas */
    public function __construct(private array $respostas)
    {
        parent::__construct(1);
    }

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->pedidos[] = compact('metodo', 'url', 'cabecalhos', 'corpo');
        return array_shift($this->respostas) ?? new RespostaHttp(500, '');
    }
}
$falso = static fn (RespostaHttp ...$r): ClienteFalsoWaha => new ClienteFalsoWaha($r);

putenv('APP_URL=https://deliveryzim.com.br');
putenv('WAHA_URL=https://waha.exemplo/');
putenv('WAHA_API_KEY=chave-waha');
putenv('WAHA_WEBHOOK_TOKEN=' . str_repeat('b', 40));

/* ---------- Escolha do servidor ---------- */
$ok(P::padrao()->id() === 'waha', 'conexoes novas no WAHA');
$ok(P::daIntegracao(['provedor' => 'waha'])->id() === 'waha' && P::daIntegracao([])->id() === 'waha', 'todo WhatsApp usa o WAHA');
$ok(!P::legado(['provedor' => 'waha', 'sessao' => 'deliveryzim_r6_ab12cd34']), 'conexao no WAHA nao e legado');
$ok(P::legado(['sessao' => 'deliveryzim_r6_ab12cd34']) && P::legado(['provedor' => 'evolution', 'sessao' => 'deliveryzim_r6_ab12cd34']), 'conexao da Evolution precisa conectar de novo');
$ok(!P::legado([]), 'sem sessao nao e legado');
$ok(count(P::configurados()) === 1, 'um servidor configurado');
$ok(P::recebimentoConfigurado(), 'recebimento configurado pelo WAHA');
$ok((new WahaApi()) instanceof WebhookDeMensagens, 'WAHA ajusta o recebimento pelo painel');

/* ---------- Criar sessao ---------- */
$h = $falso(new RespostaHttp(201, '{"name":"deliveryzim_r6_ab12cd34","status":"STOPPED"}'));
$token = (new WahaApi($h))->criarSessao('deliveryzim_r6_ab12cd34');
$p = $h->pedidos[0];
$ok(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 'token da sessao gerado aqui (64 hex)');
$ok($p['metodo'] === 'POST' && $p['url'] === 'https://waha.exemplo/api/sessions', 'URL de criacao');
$ok($p['cabecalhos']['X-Api-Key'] === 'chave-waha', 'chave do servidor no X-Api-Key');
$ok($p['corpo']['name'] === 'deliveryzim_r6_ab12cd34' && $p['corpo']['start'] === false, 'sessao criada parada (o QR sai no iniciar)');
$w = $p['corpo']['config']['webhooks'][0] ?? [];
$ok(($w['url'] ?? '') === 'https://deliveryzim.com.br/webhooks/waha/' . str_repeat('b', 40) && ($w['events'] ?? []) === ['message'], 'webhook da loja: so mensagens recebidas');
$ok(($w['hmac']['key'] ?? '') === $token, 'webhook assinado com o token da loja');
$h = $falso(new RespostaHttp(201, '{}'));
(new WahaApi($h))->criarSessao('deliveryzim_plataforma_ab12cd34');
$ok($h->pedidos[0]['corpo']['config']['webhooks'] === [], 'sessao da plataforma sem webhook');
$ok($erro(fn () => (new WahaApi($falso(new RespostaHttp(401, '{}'))))->criarSessao('deliveryzim_r6_ab12cd34')) !== null, 'chave errada vira erro claro');
$ok($erro(fn () => (new WahaApi($falso()))->criarSessao('../etc')) !== null, 'nome invalido recusado antes de chamar');

/* ---------- Iniciar e situacao ---------- */
$h = $falso(new RespostaHttp(201, '{}'));
(new WahaApi($h))->iniciar('deliveryzim_r6_ab12cd34', $token);
$ok($h->pedidos[0]['metodo'] === 'POST' && $h->pedidos[0]['url'] === 'https://waha.exemplo/api/sessions/deliveryzim_r6_ab12cd34/start', 'iniciar = start');
$api = static fn (RespostaHttp ...$r): WahaApi => new WahaApi($falso(...$r));
$ok($api(new RespostaHttp(200, '{"status":"WORKING"}'))->estado('deliveryzim_r6_ab12cd34', $token) === ['status' => 'CONNECTED', 'qrcode' => null], 'WORKING = conectado');
$e = $api(new RespostaHttp(200, '{"status":"SCAN_QR_CODE"}'), new RespostaHttp(200, '{"mimetype":"image/png","data":"iVBORw0KGgo="}'))->estado('deliveryzim_r6_ab12cd34', $token);
$ok($e === ['status' => 'QRCODE', 'qrcode' => 'data:image/png;base64,iVBORw0KGgo='], 'SCAN_QR_CODE devolve o QR em base64');
$ok($api(new RespostaHttp(200, '{"status":"SCAN_QR_CODE"}'), new RespostaHttp(500, ''))->estado('x_sessao', $token)['status'] === 'INITIALIZING', 'QR ainda nao pronto = preparando');
$ok($api(new RespostaHttp(200, '{"status":"STARTING"}'))->estado('x_sessao', $token)['status'] === 'INITIALIZING', 'STARTING = preparando');
$ok($api(new RespostaHttp(200, '{"status":"PASSKEY_REQUIRED"}'))->estado('x_sessao', $token)['status'] === 'PASSKEY', 'passkey pendente = confirmar no celular');
$ok($api(new RespostaHttp(200, '{"status":"PASSKEY_CONFIRMATION_REQUIRED"}'))->estado('x_sessao', $token) === ['status' => 'PASSKEY', 'qrcode' => null], 'confirmacao de passkey = confirmar no celular');
$h = $falso(new RespostaHttp(422, '{"error":"already started"}'), new RespostaHttp(201, '{}'));
(new WahaApi($h))->iniciar('deliveryzim_r6_ab12cd34', $token);
$ok(count($h->pedidos) === 2 && str_ends_with($h->pedidos[1]['url'], '/api/sessions/deliveryzim_r6_ab12cd34/restart'), 'sessao ja iniciada: reinicia para gerar QR novo');

/* ---------- Recuperacao: reiniciar e codigo de conexao ---------- */
$ok((new WahaApi()) instanceof RecuperacaoDeSessao, 'WAHA permite reiniciar e conectar com codigo');
$h = $falso(new RespostaHttp(201, '{}'));
(new WahaApi($h))->reiniciar('deliveryzim_r6_ab12cd34', $token);
$ok($h->pedidos[0]['metodo'] === 'POST' && $h->pedidos[0]['url'] === 'https://waha.exemplo/api/sessions/deliveryzim_r6_ab12cd34/restart', 'reiniciar = restart');
$ok($erro(fn () => (new WahaApi($falso(new RespostaHttp(500, ''))))->reiniciar('x_sessao', $token)) !== null, 'restart recusado vira erro');
$h = $falso(new RespostaHttp(200, '{"code":"abcd-efgh"}'));
$codigo = (new WahaApi($h))->pedirCodigo('deliveryzim_r6_ab12cd34', $token, '5585988811631');
$ok($codigo === 'ABCD-EFGH', 'codigo formatado (ABCD-EFGH)');
$ok($h->pedidos[0]['url'] === 'https://waha.exemplo/api/deliveryzim_r6_ab12cd34/auth/request-code' && $h->pedidos[0]['corpo'] === ['phoneNumber' => '5585988811631'], 'pede o codigo com o numero (so digitos)');
$ok(str_contains((string) $erro(fn () => (new WahaApi($falso(new RespostaHttp(422, '{}'))))->pedirCodigo('x_sessao', $token, '5585988811631')), 'Gerar novo QR Code'), 'sessao fora da espera: orienta gerar novo QR');
$ok($erro(fn () => (new WahaApi($falso(new RespostaHttp(200, '{"code":"x"}'))))->pedirCodigo('x_sessao', $token, '5585988811631')) !== null, 'codigo estranho recusado');
$ok($erro(fn () => (new WahaApi($falso()))->pedirCodigo('x_sessao', $token, '123')) !== null, 'numero invalido recusado antes de chamar');

/* ---------- Vigia: o que fazer em cada situacao ---------- */
$d = V::decidir('CONNECTED', 'conectado', 0);
$ok($d === ['falhas' => 0, 'reiniciar' => false, 'alerta' => null, 'recuperou' => false], 'conectado: nada a fazer');
$ok(V::decidir('CONNECTED', 'erro', 4)['recuperou'] === true && V::decidir('CONNECTED', 'erro', 4)['falhas'] === 0, 'voltou sozinho: tira o alerta e zera as falhas');
$d = V::decidir('CLOSED', 'conectado', 0);
$ok($d['reiniciar'] && $d['alerta'] === null && $d['falhas'] === 1, 'caiu: reinicia sem alarmar');
$ok(V::decidir('CLOSED', 'conectado', 1)['alerta'] === null, 'segunda rodada caida: ainda sem alerta');
$d = V::decidir('CLOSED', 'conectado', 2);
$ok($d['reiniciar'] && $d['alerta'] !== null && $d['falhas'] === 3, 'terceira rodada caida: reinicia e avisa a loja');
$ok(!V::decidir('CLOSED', 'erro', 7)['reiniciar'] && V::decidir('CLOSED', 'erro', 9)['reiniciar'], 'caida ha muito tempo: reinicia de 10 em 10 minutos');
$d = V::decidir('QRCODE', 'conectado', 0);
$ok(!$d['reiniciar'] && str_contains((string) $d['alerta'], 'conecte de novo'), 'celular desvinculado: avisa na hora, sem reiniciar');
$ok(V::decidir('CLOSED', 'erro', 3, $d['alerta'])['alerta'] === $d['alerta'] && !V::decidir('CLOSED', 'erro', 3, $d['alerta'])['reiniciar'], 'desvinculado e depois parado: mantem o aviso de conectar de novo');
$ok(str_contains((string) V::decidir('PASSKEY', 'conectado', 0)['alerta'], 'confirmação no celular') && !V::decidir('PASSKEY', 'conectado', 0)['reiniciar'], 'passkey: avisa para confirmar no celular');
$ok(!V::decidir('INITIALIZING', 'conectado', 0)['reiniciar'] && V::decidir('INITIALIZING', 'conectado', 1)['reiniciar'], 'iniciando: espera uma rodada, depois reinicia');
$ok(V::decidir('CONNECTED', 'erro', 0, V::ALERTA_NAO_RECEBE)['recuperou'] === true, 'alerta legado: confirma conexao sem afirmar recebimento');

/* ---------- Compatibilidade com testes antigos ---------- */
$ok(T::mensagemLegada('Teste automático. Pode ignorar. DZT-ABC123'), 'teste antigo nao gera saudacao');
$ok(!T::mensagemLegada('Oi, quero pedir uma pizza DZT-ABC123') && !T::mensagemLegada(null), 'mensagem real nao vira teste');
$ok($erro(fn () => $api(new RespostaHttp(500, '{}'))->estado('x_sessao', $token)) !== null, 'falha HTTP nao significa sessao fechada');
$ok($erro(fn () => $api(new RespostaHttp(200, '{"status":"UNKNOWN"}'))->estado('x_sessao', $token)) !== null, 'estado desconhecido nao causa restart');
$ok($api(new RespostaHttp(200, '{"status":"FAILED"}'))->estado('x_sessao', $token)['status'] === 'CLOSED', 'FAILED = desconectado');
$ok($api(new RespostaHttp(200, '{"status":"STOPPED"}'))->estado('x_sessao', $token)['status'] === 'CLOSED', 'STOPPED = desconectado');
$ok($api(new RespostaHttp(404, '{}'))->estado('x_sessao', $token)['status'] === 'CLOSED', 'sessao apagada = desconectado');
$ok($api(new RespostaHttp(200, '{"status":"WORKING","me":{"id":"558588811631@c.us","pushName":"Mana"}}'))->numero('x_sessao', $token) === '558588811631', 'numero do aparelho');
$ok($api(new RespostaHttp(200, '{"status":"WORKING","me":null}'))->numero('x_sessao', $token) === null, 'sem aparelho, sem numero');

/* ---------- Enviar ---------- */
$h = $falso(new RespostaHttp(200, '{"numberExists":true,"chatId":"558588811631@c.us"}'), new RespostaHttp(201, '{"id":"true_558588811631@c.us_ABC"}'));
(new WahaApi($h))->enviarTexto('deliveryzim_r6_ab12cd34', $token, '5585988811631', 'Oi');
$ok(str_starts_with($h->pedidos[0]['url'], 'https://waha.exemplo/api/contacts/check-exists?phone=5585988811631&session=deliveryzim_r6_ab12cd34'), 'confere a conversa certa do numero (9 extra)');
$ok($h->pedidos[1]['url'] === 'https://waha.exemplo/api/sendText' && $h->pedidos[1]['corpo'] === ['session' => 'deliveryzim_r6_ab12cd34', 'chatId' => '558588811631@c.us', 'text' => 'Oi'], 'envia para a conversa devolvida pelo WhatsApp');
$ok($erro(fn () => (new WahaApi($falso(new RespostaHttp(200, '{"numberExists":false}'))))->enviarTexto('x_sessao', $token, '5585999999999', 'Oi')) === 'Este número não tem WhatsApp.', 'numero sem WhatsApp vira erro');
try {
    (new WahaApi($falso(new RespostaHttp(200, '{"numberExists":false}'))))->enviarTexto('x_sessao', $token, '5585999999999', 'Oi');
    $ok(false, 'numero sem WhatsApp deveria falhar');
} catch (IntegracaoErro $e) {
    $ok($e->destinoInvalido(), 'numero sem WhatsApp: erro definitivo (nao tenta de novo)');
}
try {
    (new WahaApi($falso(new RespostaHttp(200, '{"numberExists":true,"chatId":"558588811631@c.us"}'), new RespostaHttp(500, ''))))->enviarTexto('x_sessao', $token, '5585988811631', 'Oi');
} catch (IntegracaoErro $e) {
    $ok(!$e->destinoInvalido() && $e->envioIncerto(), 'falha depois da chamada de envio: resultado incerto, nao repetir');
}
$h = $falso(new RespostaHttp(500, ''), new RespostaHttp(201, '{}'));
(new WahaApi($h))->enviarTexto('x_sessao', $token, '5585988811631', 'Oi');
$ok($h->pedidos[1]['corpo']['chatId'] === '5585988811631@c.us', 'consulta fora do ar: usa o numero como veio');
$h = $falso(new RespostaHttp(201, '{}'));
(new WahaApi($h))->enviarTexto('x_sessao', $token, '123456789012345@lid', 'Oi');
$ok(count($h->pedidos) === 1 && $h->pedidos[0]['corpo']['chatId'] === '123456789012345@lid', 'contato com LID: envia direto, sem consultar');
$ok($erro(fn () => (new WahaApi($falso(new RespostaHttp(200, '{"numberExists":true,"chatId":"558588811631@c.us"}'), new RespostaHttp(500, ''))))->enviarTexto('x_sessao', $token, '5585988811631', 'Oi')) !== null, 'falha no envio vira erro');

/* ---------- Fila e agrupamento ---------- */
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::slot(9) === 1, 'loja sempre pertence ao mesmo worker');
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::prazoSaudacao(100, 100) === 102, 'janela curta de agrupamento');
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::prazoSaudacao(104, 100) === 105, 'agrupamento nunca ultrapassa limite');
putenv('WHATSAPP_SAUDACAO_JANELA=3');
putenv('WHATSAPP_SAUDACAO_LIMITE=8');
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::prazoSaudacao(104, 100) === 107, 'janela configurável acompanha novas mensagens');
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::prazoSaudacao(107, 100) === 108, 'limite configurável evita adiamento infinito');
putenv('WHATSAPP_SAUDACAO_JANELA=999');
putenv('WHATSAPP_SAUDACAO_LIMITE=999');
$ok(\Cardapim\Services\WhatsApp\FilaWhatsApp::janelaAgrupamento() === 5 && \Cardapim\Services\WhatsApp\FilaWhatsApp::limiteAgrupamento() === 10, 'limites seguros de configuração');
putenv('WHATSAPP_SAUDACAO_JANELA');
putenv('WHATSAPP_SAUDACAO_LIMITE');
$h = $falso(new RespostaHttp(200, '{"numberExists":true,"chatId":"558588811631@c.us"}'), new RespostaHttp(201, '{}'), new RespostaHttp(201, '{}'));
$w = new WahaApi($h);
$w->enviarTexto('x_sessao', $token, '5585988811631', 'Oi');
$w->enviarTexto('x_sessao', $token, '5585988811631', 'Pedido recebido');
$ok(count($h->pedidos) === 3, 'cache de conversa evita consulta repetida na mesma sessao');

/* ---------- Presença e leitura da saudação ---------- */
putenv('WHATSAPP_SAUDACAO_DIGITACAO=1');
putenv('WHATSAPP_SAUDACAO_LEITURA=1');
$chat = '123456789012345@lid';
$ref = ['chat' => $chat, 'id' => 'false_' . $chat . '_ABC123'];
$h = $falso(new RespostaHttp(201, '{}'));
$sinais = $falso(new RespostaHttp(200, '{}'), new RespostaHttp(200, '{}'), new RespostaHttp(200, '{}'));
(new WahaApi($h, $sinais))->enviarSaudacao('deliveryzim_r6_ab12cd34', $token, $chat, 'Oi', $ref);
$ok(count($h->pedidos) === 1 && count($sinais->pedidos) === 3, 'saudacao envia texto e sinaliza atendimento');
$ok(array_column($sinais->pedidos, 'url') === ['https://waha.exemplo/api/startTyping', 'https://waha.exemplo/api/stopTyping', 'https://waha.exemplo/api/sendSeen'], 'indicador encerrado e leitura depois do envio');
$ok($sinais->pedidos[2]['corpo'] === ['session' => 'deliveryzim_r6_ab12cd34', 'chatId' => $chat, 'messageIds' => [$ref['id']]], 'confirma somente mensagem atendida');
$h = $falso(new RespostaHttp(500, '{}'));
$sinais = $falso(new RespostaHttp(503, '{}'), new RespostaHttp(503, '{}'));
$ok($erro(fn () => (new WahaApi($h, $sinais))->enviarSaudacao('deliveryzim_r6_ab12cd34', $token, $chat, 'Oi', $ref)) !== null && count($sinais->pedidos) === 2, 'falha de envio encerra indicador sem marcar leitura');
$h = $falso(new RespostaHttp(201, '{}'));
$sinais = $falso();
(new WahaApi($h, $sinais))->enviarSaudacao('deliveryzim_r6_ab12cd34', $token, $chat, 'Oi', ['chat' => $chat, 'id' => 'false_999999@lid_X']);
$ok($sinais->pedidos === [], 'ID de outro chat nunca aciona sinais');
$h = $falso(new RespostaHttp(201, '{}'));
$sinais = $falso();
putenv('WHATSAPP_SAUDACAO_DIGITACAO=0');
putenv('WHATSAPP_SAUDACAO_LEITURA=0');
(new WahaApi($h, $sinais))->enviarSaudacao('deliveryzim_r6_ab12cd34', $token, $chat, 'Oi', $ref);
$ok($sinais->pedidos === [], 'desativacao independente preserva envio');
putenv('WHATSAPP_SAUDACAO_DIGITACAO');
putenv('WHATSAPP_SAUDACAO_LEITURA');

/* ---------- Webhook da sessao ---------- */
$url = 'https://deliveryzim.com.br/webhooks/waha/' . str_repeat('b', 40);
$ok($api(new RespostaHttp(200, json_encode(['config' => ['webhooks' => [['url' => $url, 'events' => ['message']]]]])))->situacaoWebhook('x_sessao', $token) === 'ok', 'webhook certo = ok');
$ok($api(new RespostaHttp(200, json_encode(['config' => ['webhooks' => [['url' => 'https://outro', 'events' => ['message']]]]])))->situacaoWebhook('x_sessao', $token) === 'errado', 'outro endereco = errado');
$ok($api(new RespostaHttp(200, '{"config":{"webhooks":[]}}'))->situacaoWebhook('x_sessao', $token) === 'errado', 'sem webhook = errado');
$ok($api(new RespostaHttp(503, ''))->situacaoWebhook('x_sessao', $token) === 'desconhecido', 'servidor sem resposta = desconhecido');
$h = $falso(new RespostaHttp(200, '{}'));
(new WahaApi($h))->configurarWebhook('deliveryzim_r6_ab12cd34', $token);
$ok($h->pedidos[0]['metodo'] === 'PUT' && $h->pedidos[0]['corpo']['config']['webhooks'][0]['hmac']['key'] === $token, 'corrigir grava o webhook assinado de novo');

/* ---------- Sair, listar e limpeza ---------- */
$h = $falso(new RespostaHttp(201, '{}'), new RespostaHttp(200, '{}'));
$ok((new WahaApi($h))->sair('deliveryzim_r6_ab12cd34', $token) && $h->pedidos[0]['url'] === 'https://waha.exemplo/api/sessions/deliveryzim_r6_ab12cd34/logout' && $h->pedidos[1]['metodo'] === 'DELETE', 'sair = logout + apagar');
$ok((new WahaApi($falso(new RespostaHttp(404, ''))))->encerrar('deliveryzim_r6_ab12cd34'), 'sessao ja apagada conta como encerrada');
$ok((new WahaApi($falso(new RespostaHttp(200, '[{"name":"deliveryzim_r6_ab12cd34"},{"name":"teste"},{"name":"../x"}]'))))->sessoesNoServidor() === ['deliveryzim_r6_ab12cd34', 'teste'], 'lista as sessoes (nomes validos)');

/* ---------- Assinatura ---------- */
$corpo = '{"event":"message","session":"deliveryzim_r6_ab12cd34"}';
$ok(WahaApi::assinaturaValida($corpo, $token, hash_hmac('sha512', $corpo, $token)), 'assinatura certa aceita');
$ok(WahaApi::assinaturaValida($corpo, $token, strtoupper(hash_hmac('sha512', $corpo, $token))), 'assinatura em maiusculas aceita');
$ok(!WahaApi::assinaturaValida($corpo . ' ', $token, hash_hmac('sha512', $corpo, $token)), 'corpo alterado recusado');
$ok(!WahaApi::assinaturaValida($corpo, $token, null) && !WahaApi::assinaturaValida($corpo, '', 'x'), 'sem assinatura ou sem token recusado');

/* ---------- Conversao do webhook ---------- */
$msg = static fn (array $payload, string $evento = 'message'): array => ['id' => 'evt_1', 'event' => $evento, 'session' => 'deliveryzim_r6_ab12cd34', 'payload' => $payload];
$c = E::paraSaudacao($msg(['from' => '5585988811631@c.us', 'fromMe' => false, 'timestamp' => 1795864000]));
$ok($c === ['event' => 'onmessage', 'session' => 'deliveryzim_r6_ab12cd34', 'from' => '5585988811631@c.us', 'fromMe' => false, 'isGroupMsg' => false, 'isStatus' => false, 't' => 1795864000, 'body' => null], 'mensagem recebida convertida');
$ok(E::paraSaudacao($msg(['from' => '5585988811631@c.us', 'fromMe' => false, 'timestamp' => 1, 'body' => 'Oi']))['body'] === 'Oi', 'texto da mensagem disponivel para compatibilidade');
$referencia = E::paraSaudacao($msg(['from' => '123456789012345@lid', 'fromMe' => false, 'timestamp' => 1, 'id' => 'false_123456789012345@lid_ABC', 'fromAlt' => '5585988811631@c.us']));
$ok($referencia['from'] === '5585988811631@c.us' && $referencia['chatOriginal'] === '123456789012345@lid' && $referencia['messageId'] === 'false_123456789012345@lid_ABC', 'preserva chat original para confirmação exata');
$ok(SaudacaoWhatsApp::destinatarioDireto($c) === '5585988811631', 'saudacao aceita o numero do WAHA');
$ok(SaudacaoWhatsApp::destinatarioDireto(E::paraSaudacao($msg(['from' => '5585988811631@c.us', 'timestamp' => 1]))) === null, 'fromMe ausente nao dispara saudacao');
$ok(E::paraSaudacao($msg(['from' => '5585988811631@c.us', 'fromMe' => false, 'timestamp' => 1795864000123]))['t'] === 1795864000, 'timestamp em milissegundos vira segundos');
$ok(E::paraSaudacao($msg(['from' => '558588811631@s.whatsapp.net', 'fromMe' => false, 'timestamp' => 1]))['from'] === '558588811631@c.us', '@s.whatsapp.net vira @c.us');
$lid = E::paraSaudacao($msg(['from' => '217763549327461@lid', 'fromMe' => false, 'timestamp' => 1, '_data' => ['Info' => ['SenderAlt' => '558588428661@s.whatsapp.net']]]));
$ok($lid['from'] === '558588428661@c.us', 'LID com numero alternativo usa o numero');
$ok(E::paraSaudacao($msg(['from' => '217763549327461@lid', 'fromMe' => false, 'timestamp' => 1]))['from'] === '217763549327461@lid', 'LID sem numero segue como LID');
$ok(SaudacaoWhatsApp::destinatarioDireto(E::paraSaudacao($msg(['from' => '217763549327461@lid', 'fromMe' => false, 'timestamp' => 1]))) === '217763549327461@lid', 'saudacao aceita LID do WAHA');
$ok(E::paraSaudacao($msg(['from' => '120363000000000000@g.us', 'fromMe' => false, 'timestamp' => 1]))['isGroupMsg'] === true, 'grupo marcado');
$ok(E::paraSaudacao($msg(['from' => 'status@broadcast', 'fromMe' => false, 'timestamp' => 1]))['isStatus'] === true, 'status marcado');
$ok(E::paraSaudacao($msg(['from' => '5585988811631@c.us', 'fromMe' => true, 'timestamp' => 1]))['fromMe'] === true, 'mensagem da propria loja marcada');
$ok(E::paraSaudacao($msg(['from' => '5585988811631@c.us'], 'session.status')) === null, 'outros eventos ignorados');
$ok(E::paraSaudacao(['event' => 'message', 'session' => '', 'payload' => ['from' => 'x']]) === null && E::paraSaudacao(['event' => 'message', 'session' => 's', 'payload' => []]) === null, 'evento incompleto ignorado');

if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s) no WAHA.\n");
    exit(1);
}
echo "OK: WAHA (servidor, sessao, envio, webhook assinado, conversao, codigo de conexao e vigia).\n";
