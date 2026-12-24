<?php

declare(strict_types=1);

// Servidor FALSO de iFood, Asaas, WAHA (WhatsApp) e SMSGate, somente para testes automaticos (CI/local).
// Uso: php -S 127.0.0.1:18099 tests/fakes/integracoes-fake.php
// Nunca usar em producao. Estado guardado em arquivos temporarios.

$pasta = sys_get_temp_dir() . '/cardapim-fake-integracoes';
if (!is_dir($pasta)) {
    mkdir($pasta, 0700, true);
}
$metodo = $_SERVER['REQUEST_METHOD'];
$caminho = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$corpo = (string) file_get_contents('php://input');
$json = json_decode($corpo, true) ?: [];
parse_str($corpo, $form);
$cab = static fn (string $nome): string => (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $nome))] ?? '');
$responder = static function (int $status, array $dados): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($dados);
    exit;
};
$guardar = static fn (string $nome, mixed $valor) => file_put_contents($pasta . '/' . $nome, json_encode($valor));
$ler = static fn (string $nome): mixed => is_file($pasta . '/' . $nome) ? json_decode((string) file_get_contents($pasta . '/' . $nome), true) : null;

/* ---------- Asaas ---------- */
if (preg_match('~\A/asaas/v3(/.*)\z~', $caminho, $m)) {
    if ($cab('User-Agent') === '') {
        $responder(400, ['errors' => [['description' => 'User-Agent obrigatorio']]]);
    }
    if (!str_starts_with($cab('access_token'), '$aact_ci_valida')) {
        $responder(401, ['errors' => [['code' => 'invalid_access_token', 'description' => 'A chave de API fornecida é inválida']]]);
    }
    if ($metodo === 'GET' && $m[1] === '/finance/balance') {
        $responder(200, ['balance' => 150.5]);
    }
    if ($metodo === 'GET' && $m[1] === '/myAccount/commercialInfo') {
        $responder(200, ['companyName' => 'Restaurante CI Ltda', 'email' => 'financeiro@example.test']);
    }
    if ($metodo === 'POST' && $m[1] === '/webhooks') {
        if (strlen((string) ($json['authToken'] ?? '')) < 32 || !str_starts_with((string) ($json['url'] ?? ''), 'https://')) {
            $responder(400, ['errors' => [['description' => 'authToken ou url invalidos']]]);
        }
        $guardar('asaas-webhook.json', $json);
        $responder(200, ['id' => 'wh_ci_' . substr(md5((string) $json['url']), 0, 8)] + $json);
    }
    if ($metodo === 'DELETE' && str_starts_with($m[1], '/webhooks/')) {
        $responder(200, ['deleted' => true]);
    }
    // Situacao do webhook (ativo / fila pausada) e reativacao.
    if (preg_match('~\A/webhooks/(wh_ci_[a-f0-9]+)\z~', $m[1], $wm)) {
        $wh = $ler('asaas-webhook.json');
        if (!is_array($wh)) {
            $responder(404, ['errors' => [['description' => 'Webhook nao encontrado']]]);
        }
        if ($metodo === 'PUT') {
            $wh['interrupted'] = (bool) ($json['interrupted'] ?? false);
            $wh['enabled'] = (bool) ($json['enabled'] ?? true);
            $guardar('asaas-webhook.json', $wh);
        }
        $responder(200, ['id' => $wm[1], 'enabled' => $wh['enabled'] ?? true, 'interrupted' => $wh['interrupted'] ?? false, 'events' => $wh['events'] ?? []]);
    }
    // Aprovacao da conta e chaves Pix (checklist da plataforma). Chave com "pendente" = conta em analise e sem chave Pix.
    if ($metodo === 'GET' && $m[1] === '/myAccount/status') {
        $pendente = str_contains($cab('access_token'), 'pendente');
        $responder(200, ['id' => 'acc_ci', 'commercialInfo' => 'APPROVED', 'bankAccountInfo' => $pendente ? 'PENDING' : 'APPROVED',
            'documentation' => $pendente ? 'AWAITING_APPROVAL' : 'APPROVED', 'general' => $pendente ? 'AWAITING_APPROVAL' : 'APPROVED']);
    }
    if ($metodo === 'GET' && str_starts_with($m[1], '/pix/addressKeys')) {
        $pendente = str_contains($cab('access_token'), 'pendente');
        $responder(200, ['object' => 'list', 'hasMore' => false, 'totalCount' => $pendente ? 0 : 1, 'data' => $pendente ? [] : [['id' => 'key_ci', 'status' => 'ACTIVE', 'type' => 'EVP']]]);
    }
    // Clientes e cobrancas Pix (pedidos do cardapio online).
    $clientes = $ler('asaas-clientes.json') ?? [];
    if ($metodo === 'GET' && $m[1] === '/customers') {
        $lista = array_values(array_filter($clientes, static fn (array $c): bool =>
            ($c['externalReference'] ?? '') === ($_GET['externalReference'] ?? '') && ($c['cpfCnpj'] ?? '') === ($_GET['cpfCnpj'] ?? '')));
        $responder(200, ['object' => 'list', 'hasMore' => false, 'data' => $lista]);
    }
    if ($metodo === 'POST' && $m[1] === '/customers') {
        if (trim((string) ($json['name'] ?? '')) === '' || preg_match('/\A(\d{11}|\d{14})\z/', (string) ($json['cpfCnpj'] ?? '')) !== 1) {
            $responder(400, ['errors' => [['description' => 'Nome e CPF/CNPJ obrigatorios']]]);
        }
        if (str_contains((string) $json['name'], 'Falha Pix')) {
            $responder(400, ['errors' => [['description' => 'Cliente recusado (teste)']]]);
        }
        $id = 'cus_ci_' . substr(md5((string) $json['cpfCnpj'] . $json['name']), 0, 10);
        $clientes[$id] = ['id' => $id] + $json;
        $guardar('asaas-clientes.json', $clientes);
        $responder(200, $clientes[$id]);
    }
    if ($metodo === 'GET' && $m[1] === '/myAccount/fees') {
        $responder(200, ['payment' => ['bankSlip' => ['defaultValue' => 3.49, 'discountValue' => 1.99, 'expirationDate' => '2020-01-01 00:00:00'],
            'pix' => ['fixedFeeValue' => null, 'fixedFeeValueWithDiscount' => null, 'percentageFee' => 0.99, 'minimumFeeValue' => 0.29, 'maximumFeeValue' => 1.99, 'discountExpiration' => null]]]);
    }
    $cobrancas = $ler('asaas-cobrancas.json') ?? [];
    if ($metodo === 'GET' && $m[1] === '/payments') {
        $responder(200, ['data' => array_values(array_filter($cobrancas, static fn (array $c): bool => ($c['externalReference'] ?? '') === ($_GET['externalReference'] ?? '') && $c['status'] !== 'DELETED'))]);
    }
    if ($metodo === 'POST' && $m[1] === '/payments') {
        if (!str_starts_with((string) ($json['customer'] ?? ''), 'cus_') || !in_array($json['billingType'] ?? '', ['PIX', 'BOLETO'], true) || (float) ($json['value'] ?? 0) <= 0
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string) ($json['dueDate'] ?? '')) !== 1) {
            $responder(400, ['errors' => [['description' => 'Cobranca invalida']]]);
        }
        $id = 'pay_ci_' . (count($cobrancas) + 1) . substr(md5((string) microtime(true)), 0, 6);
        $cobrancas[$id] = ['id' => $id, 'status' => 'PENDING', 'value' => (float) $json['value'], 'externalReference' => (string) ($json['externalReference'] ?? ''), 'customer' => $json['customer'],
            'dueDate' => $json['dueDate'], 'billingType' => $json['billingType'], 'invoiceUrl' => 'https://sandbox.asaas.com/i/' . $id];
        $guardar('asaas-cobrancas.json', $cobrancas);
        $responder(200, $cobrancas[$id]);
    }
    // Assinaturas recorrentes (plataforma): a primeira fatura nasce junto, como no Asaas.
    $assinaturas = $ler('asaas-assinaturas.json') ?? [];
    if ($metodo === 'GET' && $m[1] === '/subscriptions') {
        $lista = array_values(array_filter($assinaturas, static fn (array $s): bool =>
            ($s['externalReference'] ?? '') === ($_GET['externalReference'] ?? '')
            && ($s['customer'] ?? '') === ($_GET['customer'] ?? '') && $s['status'] === 'ACTIVE'));
        $responder(200, ['object' => 'list', 'hasMore' => false, 'data' => $lista]);
    }
    if ($metodo === 'POST' && $m[1] === '/subscriptions') {
        if (!str_starts_with((string) ($json['customer'] ?? ''), 'cus_') || !in_array($json['billingType'] ?? '', ['PIX', 'BOLETO', 'CREDIT_CARD', 'UNDEFINED'], true)
            || (float) ($json['value'] ?? 0) <= 0 || !in_array($json['cycle'] ?? '', ['MONTHLY', 'SEMIANNUALLY', 'YEARLY'], true)
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string) ($json['nextDueDate'] ?? '')) !== 1) {
            $responder(400, ['errors' => [['description' => 'Assinatura invalida']]]);
        }
        $id = 'sub_ci_' . (count($assinaturas) + 1) . substr(md5((string) microtime(true)), 0, 6);
        $assinaturas[$id] = ['id' => $id, 'status' => 'ACTIVE'] + $json;
        $guardar('asaas-assinaturas.json', $assinaturas);
        $pid = 'pay_ci_s' . (count($cobrancas) + 1) . substr(md5((string) microtime(true)), 0, 6);
        $cobrancas[$pid] = ['id' => $pid, 'status' => 'PENDING', 'value' => (float) $json['value'], 'dueDate' => $json['nextDueDate'], 'billingType' => $json['billingType'],
            'subscription' => $id, 'customer' => $json['customer'], 'externalReference' => (string) ($json['externalReference'] ?? ''),
            'invoiceUrl' => 'https://sandbox.asaas.com/i/' . $pid, 'bankSlipUrl' => 'https://sandbox.asaas.com/b/pdf/' . $pid];
        $guardar('asaas-cobrancas.json', $cobrancas);
        if (str_contains((string) ($json['description'] ?? ''), 'Recuperacao CI')) {
            // Provedor gravou a assinatura, mas a resposta da criacao falhou.
            $responder(503, ['errors' => [['description' => 'Resposta perdida (teste)']]]);
        }
        $responder(200, $assinaturas[$id]);
    }
    if (preg_match('~\A/subscriptions/([A-Za-z0-9_-]+)(/payments)?\z~', $m[1], $sm)) {
        if (!isset($assinaturas[$sm[1]])) {
            $responder(404, ['errors' => [['description' => 'Assinatura nao encontrada']]]);
        }
        if ($metodo === 'GET' && ($sm[2] ?? '') === '/payments') {
            $lista = array_values(array_filter($cobrancas, static fn (array $c): bool => ($c['subscription'] ?? '') === $sm[1] && $c['status'] !== 'DELETED'));
            $responder(200, ['object' => 'list', 'hasMore' => false, 'totalCount' => count($lista), 'data' => $lista]);
        }
        if ($metodo === 'GET') {
            $responder(200, $assinaturas[$sm[1]]);
        }
        if ($metodo === 'PUT') {
            foreach (['value', 'cycle', 'description', 'callback'] as $campo) {
                if (isset($json[$campo])) {
                    $assinaturas[$sm[1]][$campo] = $json[$campo];
                }
            }
            if (!empty($json['updatePendingPayments'])) {
                foreach ($cobrancas as $cid => $c) {
                    if (($c['subscription'] ?? '') === $sm[1] && $c['status'] === 'PENDING' && isset($json['value'])) {
                        $cobrancas[$cid]['value'] = (float) $json['value'];
                    }
                }
                $guardar('asaas-cobrancas.json', $cobrancas);
            }
            $guardar('asaas-assinaturas.json', $assinaturas);
            $responder(200, $assinaturas[$sm[1]]);
        }
        if ($metodo === 'DELETE') {
            $assinaturas[$sm[1]]['status'] = 'DELETED';
            foreach ($cobrancas as $cid => $c) {
                if (($c['subscription'] ?? '') === $sm[1] && in_array($c['status'], ['PENDING', 'OVERDUE'], true)) {
                    $cobrancas[$cid]['status'] = 'DELETED';
                }
            }
            $guardar('asaas-cobrancas.json', $cobrancas);
            $guardar('asaas-assinaturas.json', $assinaturas);
            $responder(200, ['deleted' => true, 'id' => $sm[1]]);
        }
    }
    if (preg_match('~\A/payments/([A-Za-z0-9_-]+)(/pixQrCode)?\z~', $m[1], $pm)) {
        $c = $cobrancas[$pm[1]] ?? null;
        if ($c === null) {
            $responder(404, ['errors' => [['description' => 'Cobranca nao encontrada']]]);
        }
        if ($metodo === 'GET' && ($pm[2] ?? '') === '/pixQrCode') {
            $responder(200, ['encodedImage' => '', 'payload' => '00020126580014br.gov.bcb.pix0136ci-' . $pm[1] . '5204000053039865802BR6304ABCD', 'expirationDate' => '2027-11-10 23:59:59']);
        }
        if ($metodo === 'GET') {
            $responder(200, $c);
        }
        if ($metodo === 'PUT' && array_keys($json) === ['dueDate']) {
            $cobrancas[$pm[1]]['dueDate'] = $json['dueDate'];
            $guardar('asaas-cobrancas.json', $cobrancas);
            $responder(200, $cobrancas[$pm[1]]);
        }
        if ($metodo === 'PUT' && array_keys($json) === ['value']) {
            // Desconto de promocao nas primeiras faturas: so cobranca em aberto muda de valor.
            if (!in_array($c['status'], ['PENDING', 'OVERDUE'], true)) {
                $responder(400, ['errors' => [['description' => 'Cobrança já paga não pode ser alterada']]]);
            }
            $cobrancas[$pm[1]]['value'] = (float) $json['value'];
            $guardar('asaas-cobrancas.json', $cobrancas);
            $responder(200, $cobrancas[$pm[1]]);
        }
        if ($metodo === 'PUT' && in_array($c['status'], ['PENDING', 'OVERDUE'], true) && isset($json['callback'])) {
            if (array_keys($json) !== ['callback']) {
                $responder(400, ['errors' => [['description' => 'Teste de callback não pode alterar outros campos']]]);
            }
            $cobrancas[$pm[1]]['callback'] = $json['callback'];
            $guardar('asaas-cobrancas.json', $cobrancas);
            $responder(200, $cobrancas[$pm[1]]);
        }
        if ($metodo === 'DELETE') {
            $cobrancas[$pm[1]]['status'] = 'DELETED';
            $guardar('asaas-cobrancas.json', $cobrancas);
            $responder(200, ['deleted' => true, 'id' => $pm[1]]);
        }
    }
    $responder(404, ['errors' => [['description' => 'nao encontrado']]]);
}
if (preg_match('~\A/_teste/asaas-pagar/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $cobrancas = $ler('asaas-cobrancas.json') ?? [];
    if (!isset($cobrancas[$m[1]])) {
        $responder(404, []);
    }
    $cobrancas[$m[1]]['status'] = 'RECEIVED';
    $guardar('asaas-cobrancas.json', $cobrancas);
    $responder(200, $cobrancas[$m[1]]);
}
// Paga (ou vence) a fatura em aberto da assinatura e devolve o "payment" para o teste montar o aviso.
if (preg_match('~\A/_teste/asaas-assinatura-(pagar|vencer)/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $cobrancas = $ler('asaas-cobrancas.json') ?? [];
    foreach ($cobrancas as $cid => $c) {
        if (($c['subscription'] ?? '') === $m[2] && in_array($c['status'], ['PENDING', 'OVERDUE'], true)) {
            $cobrancas[$cid]['status'] = $m[1] === 'pagar' ? 'RECEIVED' : 'OVERDUE';
            if ($m[1] === 'pagar') {
                $cobrancas[$cid]['paymentDate'] = date('Y-m-d');
            }
            $guardar('asaas-cobrancas.json', $cobrancas);
            $responder(200, $cobrancas[$cid]);
        }
    }
    $responder(404, []);
}
// Mudança de estado financeiro exclusivamente no provedor falso.
if (preg_match('~\A/_teste/asaas-estado/(REFUNDED|CHARGEBACK_REQUESTED|CHARGEBACK_DISPUTE|AWAITING_CHARGEBACK_REVERSAL|RECEIVED)/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $cobrancas = $ler('asaas-cobrancas.json') ?? [];
    if (!isset($cobrancas[$m[2]])) {
        $responder(404, []);
    }
    $cobrancas[$m[2]]['status'] = $m[1];
    $guardar('asaas-cobrancas.json', $cobrancas);
    $responder(200, $cobrancas[$m[2]]);
}
if ($caminho === '/_teste/asaas-assinaturas') {
    $responder(200, $ler('asaas-assinaturas.json') ?? []);
}
if ($caminho === '/_teste/asaas-cobrancas') {
    $responder(200, $ler('asaas-cobrancas.json') ?? []);
}

/* ---------- CEP e mapa (BrasilAPI, ViaCEP, Nominatim) ---------- */
$enderecos = [
    '01310100' => ['Avenida Paulista', 'Bela Vista', -23.5614, -46.6559],
    '01414000' => ['Rua Haddock Lobo', 'Cerqueira César', -23.5600, -46.6650],
    '05422000' => ['Rua dos Pinheiros', 'Pinheiros', -23.5670, -46.6830],
    '04538133' => ['Avenida Brigadeiro Faria Lima', 'Itaim Bibi', -23.5900, -46.6870],
];
if (preg_match('~\A/brasilapi/cep/v2/(\d{8})\z~', $caminho, $m)) {
    $d = $enderecos[$m[1]] ?? null;
    if ($d === null) {
        $responder(404, ['message' => 'CEP nao encontrado']);
    }
    // Como na BrasilAPI real, as coordenadas nem sempre vem: so no CEP do restaurante.
    $coord = $m[1] === '01310100' ? ['latitude' => (string) $d[2], 'longitude' => (string) $d[3]] : [];
    $responder(200, ['cep' => $m[1], 'state' => 'SP', 'city' => 'São Paulo', 'neighborhood' => $d[1], 'street' => $d[0], 'service' => 'fake', 'location' => ['type' => 'Point', 'coordinates' => $coord]]);
}
if (preg_match('~\A/viacep/ws/(\d{8})/json/\z~', $caminho, $m)) {
    $d = $enderecos[$m[1]] ?? null;
    $responder(200, $d === null ? ['erro' => 'true'] : ['cep' => $m[1], 'logradouro' => $d[0], 'bairro' => $d[1], 'localidade' => 'São Paulo', 'uf' => 'SP']);
}
// Busca de rua na cidade (ViaCEP /ws/UF/Cidade/Rua/json/): a entrega feita no caixa preenche o bairro pela rua.
// "Rua Augusta" passa por dois bairros (o caixa escolhe); as ruas da lista acima, por um.
if (preg_match('~\A/viacep/ws/([A-Z]{2})/([^/]+)/([^/]+)/json/\z~', $caminho, $m)) {
    $rua = mb_strtolower(rawurldecode($m[3]));
    $achados = [];
    if (str_contains('rua augusta', $rua)) {
        $achados[] = ['cep' => '01305-000', 'logradouro' => 'Rua Augusta', 'bairro' => 'Consolação', 'localidade' => 'São Paulo', 'uf' => 'SP'];
        $achados[] = ['cep' => '01412-000', 'logradouro' => 'Rua Augusta', 'bairro' => 'Cerqueira César', 'localidade' => 'São Paulo', 'uf' => 'SP'];
    }
    foreach ($enderecos as $cep => $d) {
        if (str_contains(mb_strtolower($d[0]), $rua)) {
            $achados[] = ['cep' => substr((string) $cep, 0, 5) . '-' . substr((string) $cep, 5), 'logradouro' => $d[0], 'bairro' => $d[1], 'localidade' => 'São Paulo', 'uf' => 'SP'];
        }
    }
    $responder(200, $achados);
}
if ($caminho === '/nominatim/search') {
    if (!str_contains($cab('User-Agent'), 'Cardapim')) {
        $responder(403, []);
    }
    $rua = mb_strtolower((string) ($_GET['street'] ?? ''));
    foreach ($enderecos as $d) {
        if ($rua !== '' && str_contains($rua, mb_strtolower($d[0]))) {
            $responder(200, [['lat' => (string) $d[2], 'lon' => (string) $d[3], 'display_name' => $d[0]]]);
        }
    }
    $responder(200, []);
}
if ($caminho === '/_teste/asaas-webhook-pausar') {
    $wh = $ler('asaas-webhook.json') ?? [];
    $wh['interrupted'] = true;
    $guardar('asaas-webhook.json', $wh);
    $responder(200, $wh);
}
if ($caminho === '/_teste/asaas-webhook') {
    $responder(200, $ler('asaas-webhook.json') ?? []);
}

/* ---------- IA do bot do WhatsApp (formato chat/completions) ---------- */
if ($metodo === 'POST' && preg_match('~\A/ia/(gemini|groq)/chat/completions\z~', $caminho) === 1) {
    if (!str_contains($cab('Authorization'), 'valida')) {
        $responder(401, ['error' => ['message' => 'Invalid key']]);
    }
    $responder(200, ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Temos sim! Quer que eu monte o pedido?']]], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 20]]);
}

/* ---------- WAHA (WhatsApp) ---------- */
// Estado de cada sessao em wpp-{sessao}.json: {"state": "close" | "connecting" | "open", "config": {...}}.
// Mensagens enviadas em wpp-mensagens.log: sessao|numero (ou @lid)|texto (lido pelos testes HTTP).
$wahaQr = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
$wahaStatus = ['close' => 'STOPPED', 'connecting' => 'SCAN_QR_CODE', 'open' => 'WORKING'];
$wahaInfo = static function (string $nome, array $e) use ($wahaStatus): array {
    return ['name' => $nome, 'status' => $wahaStatus[$e['state'] ?? 'close'] ?? 'STOPPED', 'config' => $e['config'] ?? new stdClass(),
        'me' => ($e['state'] ?? '') === 'open' ? ['id' => '5585999990000@c.us', 'pushName' => 'Loja CI'] : null];
};
if (str_starts_with($caminho, '/waha/')) {
    if ($cab('X-Api-Key') !== 'chave-waha-ci') {
        $responder(401, ['message' => 'Unauthorized']);
    }
    $rota = substr($caminho, 5);
    if ($rota === '/api/sessions' && $metodo === 'POST') {
        $nome = (string) ($json['name'] ?? '');
        if (preg_match('/\A[A-Za-z0-9_-]{3,60}\z/', $nome) !== 1) {
            $responder(400, ['message' => 'Bad Request']);
        }
        if (is_file($pasta . '/wpp-' . $nome . '.json')) {
            $responder(422, ['message' => 'Session already exists']);
        }
        $guardar('wpp-' . $nome . '.json', ['state' => 'close', 'config' => is_array($json['config'] ?? null) ? $json['config'] : []]);
        $responder(201, ['name' => $nome, 'status' => 'STOPPED']);
    }
    if ($rota === '/api/sessions' && $metodo === 'GET') {
        $nomes = array_values(array_filter(array_map(static fn (string $f): string => substr(basename($f, '.json'), 4), glob($pasta . '/wpp-*.json') ?: [])));
        $responder(200, array_map(static fn (string $n): array => $wahaInfo($n, $ler('wpp-' . $n . '.json') ?? []), $nomes));
    }
    if (preg_match('~\A/api/sessions/([A-Za-z0-9_-]+)(/(start|stop|restart|logout))?\z~', $rota, $m)) {
        $nome = $m[1];
        $acao = $m[3] ?? '';
        $e = $ler('wpp-' . $nome . '.json');
        if ($e === null) {
            $responder(404, ['message' => 'Session not found']);
        }
        if ($acao === '' && $metodo === 'GET') {
            $responder(200, $wahaInfo($nome, $e));
        }
        if ($acao === '' && $metodo === 'PUT') {
            $guardar('wpp-' . $nome . '.json', ['config' => is_array($json['config'] ?? null) ? $json['config'] : []] + $e);
            $responder(200, $wahaInfo($nome, $e));
        }
        if ($acao === '' && $metodo === 'DELETE') {
            @unlink($pasta . '/wpp-' . $nome . '.json');
            $responder(200, ['ok' => true]);
        }
        if ($acao === 'start' && $metodo === 'POST') {
            if (($e['state'] ?? '') !== 'close') {
                $responder(422, ['message' => 'Session already started']);
            }
            $guardar('wpp-' . $nome . '.json', ['state' => 'connecting'] + $e);
            $responder(201, ['name' => $nome, 'status' => 'STARTING']);
        }
        if ($acao === 'restart' && $metodo === 'POST') {
            $guardar('wpp-' . $nome . '.json', ['state' => ($e['state'] ?? '') === 'open' ? 'open' : 'connecting'] + $e);
            $responder(201, ['name' => $nome, 'status' => 'STARTING']);
        }
        if ($acao === 'stop' && $metodo === 'POST') {
            $guardar('wpp-' . $nome . '.json', ['state' => 'close'] + $e);
            $responder(201, ['name' => $nome, 'status' => 'STOPPED']);
        }
        if ($acao === 'logout' && $metodo === 'POST') {
            $guardar('wpp-' . $nome . '.json', ['state' => 'close'] + $e);
            $responder(201, ['name' => $nome, 'status' => 'STOPPED']);
        }
    }
    if (preg_match('~\A/api/([A-Za-z0-9_-]+)/auth/(qr|request-code)\z~', $rota, $m)) {
        $e = $ler('wpp-' . $m[1] . '.json');
        if ($e === null || ($e['state'] ?? '') !== 'connecting') {
            $responder(422, ['message' => 'Session is not in SCAN_QR_CODE state']);
        }
        $responder(200, $m[2] === 'qr' ? ['mimetype' => 'image/png', 'data' => $wahaQr] : ['code' => 'ABCD1234']);
    }
    if ($rota === '/api/contacts/check-exists' && $metodo === 'GET') {
        $fone = preg_replace('/\D+/', '', (string) ($_GET['phone'] ?? '')) ?? '';
        $responder(200, ['numberExists' => strlen($fone) >= 12, 'chatId' => $fone . '@c.us']);
    }
    if (in_array($rota, ['/api/startTyping', '/api/stopTyping', '/api/sendSeen'], true) && $metodo === 'POST') {
        $nome = (string) ($json['session'] ?? '');
        $e = $ler('wpp-' . $nome . '.json');
        if (($e['state'] ?? '') !== 'open' || !is_string($json['chatId'] ?? null)) {
            $responder(400, ['message' => 'Bad Request']);
        }
        if ($rota === '/api/sendSeen' && (($json['messageIds'] ?? []) === [] || !str_starts_with($json['messageIds'][0], 'false_' . $json['chatId'] . '_'))) {
            $responder(400, ['message' => 'Invalid message']);
        }
        file_put_contents($pasta . '/wpp-sinais.log', json_encode(['rota' => $rota, 'dados' => $json], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        $responder(200, ['ok' => true]);
    }
    if ($rota === '/api/sendText' && $metodo === 'POST') {
        $nome = (string) ($json['session'] ?? '');
        $e = $ler('wpp-' . $nome . '.json');
        $chat = (string) ($json['chatId'] ?? '');
        $valido = preg_match('/\A55\d{10,11}@c\.us\z/', $chat) === 1 || preg_match('/\A[0-9]{6,24}@lid\z/D', $chat) === 1;
        if ($e === null || ($e['state'] ?? '') !== 'open' || !$valido || !is_string($json['text'] ?? null)) {
            $responder(400, ['message' => 'Bad Request']);
        }
        $destino = str_ends_with($chat, '@c.us') ? substr($chat, 0, -5) : $chat;
        file_put_contents($pasta . '/wpp-mensagens.log', $nome . '|' . $destino . '|' . $json['text'] . "\n", FILE_APPEND);
        $responder(201, ['id' => 'true_' . $chat . '_CI' . bin2hex(random_bytes(4))]);
    }
    $responder(404, ['message' => 'Not Found']);
}
if (preg_match('~\A/_teste/wpp-sessao/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $guardar('wpp-' . $m[1] . '.json', ['state' => 'open', 'config' => []]); // sessao esquecida no servidor (teste da limpeza)
    $responder(200, ['ok' => true]);
}
if (preg_match('~\A/_teste/wpp-conectar/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $guardar('wpp-' . $m[1] . '.json', ['state' => 'open'] + ($ler('wpp-' . $m[1] . '.json') ?? [])); // simula a leitura do QR Code no celular
    $responder(200, ['ok' => true]);
}
// Chave HMAC do webhook gravada na sessao (o teste assina os eventos como o WAHA faria).
if (preg_match('~\A/_teste/wpp-token/([A-Za-z0-9_-]+)\z~', $caminho, $m)) {
    $e = $ler('wpp-' . $m[1] . '.json') ?? [];
    $responder(200, ['token' => (string) ($e['config']['webhooks'][0]['hmac']['key'] ?? '')]);
}
if ($caminho === '/_teste/wpp-sinais') {
    $responder(200, ['linhas' => is_file($pasta . '/wpp-sinais.log') ? file($pasta . '/wpp-sinais.log', FILE_IGNORE_NEW_LINES) : []]);
}
if ($caminho === '/_teste/wpp-mensagens') {
    $responder(200, ['linhas' => is_file($pasta . '/wpp-mensagens.log') ? file($pasta . '/wpp-mensagens.log', FILE_IGNORE_NEW_LINES) : []]);
}

/* ---------- SMSGate (SMS pelo celular Android) ---------- */
// Mensagens em sms-mensagens.log: +numero|texto (lido pelos testes HTTP).
if ($caminho === '/smsgate/api/3rdparty/v1/messages' && $metodo === 'POST') {
    if ($cab('Authorization') !== 'Basic ' . base64_encode('usuario-ci:senha-ci')) {
        $responder(401, ['message' => 'Unauthorized']);
    }
    $numeros = $json['phoneNumbers'] ?? null;
    $texto = $json['textMessage']['text'] ?? null;
    if (!is_array($numeros) || count($numeros) !== 1 || preg_match('/\A\+55\d{10,11}\z/', (string) $numeros[0]) !== 1 || !is_string($texto) || $texto === '') {
        $responder(400, ['message' => 'Bad Request']);
    }
    file_put_contents($pasta . '/sms-mensagens.log', $numeros[0] . '|' . str_replace("\n", ' ', $texto) . "\n", FILE_APPEND);
    $responder(202, ['id' => 'ci' . bin2hex(random_bytes(6)), 'state' => 'Pending', 'recipients' => [['phoneNumber' => $numeros[0], 'state' => 'Pending']]]);
}
if ($caminho === '/_teste/sms-mensagens') {
    $responder(200, ['linhas' => is_file($pasta . '/sms-mensagens.log') ? file($pasta . '/sms-mensagens.log', FILE_IGNORE_NEW_LINES) : []]);
}

/* ---------- iFood ---------- */
if ($caminho === '/ifood/authentication/v1.0/oauth/userCode' && $metodo === 'POST') {
    if (($form['clientId'] ?? '') !== 'ifood-ci') {
        $responder(401, ['error' => 'invalid client']);
    }
    $responder(200, ['userCode' => 'ABCD-EFGH', 'authorizationCodeVerifier' => 'verificador-ci', 'verificationUrl' => 'https://portal.ifood.com.br/apps/code',
        'verificationUrlComplete' => 'https://portal.ifood.com.br/apps/code?c=ABCD-EFGH', 'expiresIn' => 600]);
}
if ($caminho === '/ifood/authentication/v1.0/oauth/token' && $metodo === 'POST') {
    if (($form['clientId'] ?? '') !== 'ifood-ci' || ($form['clientSecret'] ?? '') !== 'ifood-segredo-ci') {
        $responder(401, ['error' => 'invalid client']);
    }
    $ok = match ($form['grantType'] ?? '') {
        'authorization_code' => ($form['authorizationCode'] ?? '') === 'AUTH-CI-OK' && ($form['authorizationCodeVerifier'] ?? '') === 'verificador-ci',
        'refresh_token' => str_starts_with((string) ($form['refreshToken'] ?? ''), 'ref-'),
        default => false,
    };
    if (!$ok) {
        $responder(400, ['error' => 'invalid_grant']);
    }
    $responder(200, ['accessToken' => 'acc-' . bin2hex(random_bytes(4)), 'refreshToken' => 'ref-' . bin2hex(random_bytes(4)), 'type' => 'bearer', 'expiresIn' => 10800]);
}
// Cenario de homologacao: o Merchant lista pausas vigentes, mas continua com state OK.
if (in_array($caminho, ['/_teste/ifood-status-forcar-aberta', '/ifood/_teste/ifood-status-forcar-aberta'], true) && $metodo === 'POST') {
    $guardar('ifood-status-forcar-aberta.json', ($json['ativa'] ?? false) === true);
    $responder(200, ['ok' => true]);
}
if ($caminho === '/ifood/_teste/ultimo-payload-pausa' && $metodo === 'GET') {
    // Somente fake local de CI, nunca exposto pela aplicacao em producao.
    $responder(200, $ler('ifood-ultimo-payload-pausa.json') ?? []);
}
if (str_starts_with($caminho, '/ifood/merchant/v1.0/merchants')) {
    if (!str_starts_with($cab('Authorization'), 'Bearer acc-')) {
        $responder(401, ['error' => 'unauthorized']);
    }
    if ($caminho === '/ifood/merchant/v1.0/merchants') {
        $responder(200, [['id' => '11111111-2222-3333-4444-555555555555', 'name' => 'Loja CI Centro'], ['id' => '66666666-7777-8888-9999-000000000000', 'name' => 'Loja CI Praia']]);
    }
    if (preg_match('~/merchants/[0-9a-f-]+/status\z~', $caminho)) {
        // Pausa valendo agora fecha a loja (como no iFood).
        // Pausas sem offset representam o horario local do merchant fake (Fortaleza);
        // registros com Z preservam instante UTC (como documentacao oficial).
        $instante = static function (string $iso): int {
            try {
                return (new \DateTimeImmutable($iso, new \DateTimeZone('America/Fortaleza')))->getTimestamp();
            } catch (\Throwable) {
                return 0;
            }
        };
        $pausada = ($ler('ifood-status-forcar-aberta.json') !== true)
            && array_filter($ler('ifood-pausas.json') ?? [], static fn (array $p): bool =>
                $instante((string) $p['start']) <= time() && $instante((string) $p['end']) > time()) !== [];
        $responder(200, [$pausada
            ? ['operation' => 'delivery', 'available' => false, 'state' => 'CLOSED', 'message' => ['title' => 'Loja pausada']]
            : ['operation' => 'delivery', 'available' => true, 'state' => 'OK', 'message' => ['title' => 'Loja aberta no iFood']]]);
    }
    // Merchant: detalhes, pausas (interrupcoes) e horarios, guardados em arquivo para o teste conferir.
    if (preg_match('~\A/ifood/merchant/v1\.0/merchants/([0-9a-f-]+)\z~', $caminho, $m) && $metodo === 'GET') {
        $responder(200, ['id' => $m[1], 'name' => 'Loja CI Centro', 'corporateName' => 'Loja CI Ltda', 'averageTicket' => 42.5, 'type' => 'RESTAURANT',
            'address' => ['street' => 'Rua CI', 'number' => '10', 'district' => 'Centro', 'city' => 'Fortaleza', 'state' => 'CE', 'postalCode' => '60000000'],
            'operations' => [['name' => 'DELIVERY', 'salesChannels' => [['name' => 'IFOOD', 'enabled' => true]]]]]);
    }
    if (preg_match('~\A/ifood/merchant/v1\.0/merchants/[0-9a-f-]+/interruptions\z~', $caminho)) {
        $pausas = $ler('ifood-pausas.json') ?? [];
        if ($metodo === 'POST') {
            $guardar('ifood-ultimo-payload-pausa.json', $json);
            if (trim((string) ($json['description'] ?? '')) === '' || strtotime((string) ($json['end'] ?? '')) <= strtotime((string) ($json['start'] ?? ''))) {
                $responder(400, ['message' => 'Interrupcao invalida']);
            }
            // O ID da interrupcao vem do iFood; o cliente nao pode inventa-lo.
            if (array_key_exists('id', $json)) {
                $responder(400, ['message' => 'Nao envie id na criacao da interrupcao']);
            }
            $id = bin2hex(random_bytes(16));
            // Como observado no Postman: sem offset, devolve a mesma hora local.
            $pausas[$id] = ['id' => $id, 'description' => $json['description'],
                'start' => (string) $json['start'], 'end' => (string) $json['end']];
            $guardar('ifood-pausas.json', $pausas);
            $responder(201, $pausas[$id]);
        }
        $responder(200, array_values($pausas));
    }
    if (preg_match('~\A/ifood/merchant/v1\.0/merchants/[0-9a-f-]+/interruptions/([A-Za-z0-9-]+)\z~', $caminho, $m) && $metodo === 'DELETE') {
        $pausas = $ler('ifood-pausas.json') ?? [];
        unset($pausas[$m[1]]);
        $guardar('ifood-pausas.json', $pausas);
        http_response_code(204);
        exit;
    }
    if (preg_match('~\A/ifood/merchant/v1\.0/merchants/([0-9a-f-]+)/opening-hours\z~', $caminho, $m)) {
        if ($metodo === 'PUT') {
            if (($json['storeId'] ?? '') !== $m[1] || !is_array($json['shifts'] ?? null)) {
                $responder(400, ['message' => 'storeId ou shifts invalidos']);
            }
            foreach ($json['shifts'] as $t) { // como o iFood real: turno ate 24:00 ou alem e recusado
                [$h, $min] = array_map('intval', explode(':', (string) $t['start']));
                if ($h * 60 + $min + (int) $t['duration'] >= 1440) {
                    $responder(400, ['code' => 'InvalidOpeningHours', 'message' => 'Client call returned a bad request status']);
                }
            }
            $guardar('ifood-horarios.json', ['shifts' => $json['shifts']]);
            http_response_code(201);
            exit;
        }
        $responder(200, ['id' => 'oh-ci', 'shifts' => ($ler('ifood-horarios.json') ?? ['shifts' => []])['shifts']]);
    }
}
/* ---------- iFood: pedidos, avisos (polling) e cardapio ---------- */
$ifoodLog = static function (string $linha) use ($pasta): void {
    file_put_contents($pasta . '/ifood-registro.log', $linha . "\n", FILE_APPEND);
};
$ifoodFila = static fn (): array => $ler('ifood-eventos.json') ?? [];
$ifoodPedidos = static fn (): array => $ler('ifood-pedidos.json') ?? [];
// Ajudantes SO do teste: criar pedido (gera o aviso PLACED) e criar avisos (entregador, cancelado, concluido).
if ($caminho === '/ifood/_teste/pedido' && $metodo === 'POST') {
    $pedidos = $ifoodPedidos();
    $pedidos[$json['id']] = $json;
    $guardar('ifood-pedidos.json', $pedidos);
    $fila = $ifoodFila();
    $fila[] = ['id' => 'ev-' . bin2hex(random_bytes(6)), 'code' => 'PLC', 'fullCode' => 'PLACED', 'orderId' => $json['id'], 'merchantId' => $json['merchant']['id'] ?? '', 'createdAt' => gmdate('c')];
    $guardar('ifood-eventos.json', $fila);
    $responder(201, ['ok' => true]);
}
if ($caminho === '/ifood/_teste/evento' && $metodo === 'POST') {
    $fila = $ifoodFila();
    $fila[] = ['id' => (string) ($json['id'] ?? 'ev-' . bin2hex(random_bytes(6)))] + $json + ['createdAt' => gmdate('c')];
    $guardar('ifood-eventos.json', $fila);
    $responder(201, ['ok' => true]);
}
// Permite simular remocoes e falha de consulta do Catalog sem tocar em producao.
if ($caminho === '/ifood/_teste/catalogo' && $metodo === 'POST') {
    $modo = (string) ($json['modo'] ?? 'normal');
    if (!in_array($modo, ['normal', 'vazio', 'um', 'excluido', 'erro'], true)) {
        $responder(400, ['error' => 'modo invalido']);
    }
    $guardar('ifood-catalogo-modo.json', $modo);
    $responder(200, ['ok' => true]);
}
// Falha transitoria somente no PATCH de disponibilidade (teste de retentativa).
if ($caminho === '/ifood/_teste/falhar-status' && $metodo === 'POST') {
    $guardar('ifood-falhar-status.json', !empty($json['falhar']));
    $responder(200, ['ok' => true]);
}
if ($caminho === '/ifood/_teste/registro' && $metodo === 'GET') {
    $responder(200, ['linhas' => is_file($pasta . '/ifood-registro.log') ? file($pasta . '/ifood-registro.log', FILE_IGNORE_NEW_LINES) : [], 'fila' => count($ifoodFila())]);
}
if (preg_match('~\A/ifood/(events|order|catalog)/~', $caminho)) {
    if (!str_starts_with($cab('Authorization'), 'Bearer acc-')) {
        $responder(401, ['error' => 'unauthorized']);
    }
    if ($caminho === '/ifood/events/v1.0/events:polling' && $metodo === 'GET') {
        $loja = $cab('x-polling-merchants');
        if ($loja === '') {
            $responder(400, ['error' => 'x-polling-merchants obrigatorio']);
        }
        $ifoodLog('polling ' . $loja);
        $eventos = array_values(array_filter($ifoodFila(), static fn (array $ev): bool => ($ev['merchantId'] ?? $loja) === $loja || ($ev['merchantId'] ?? '') === ''));
        if ($eventos === []) {
            http_response_code(204);
            exit;
        }
        $responder(200, $eventos);
    }
    if ($caminho === '/ifood/events/v1.0/events/acknowledgment' && $metodo === 'POST') {
        $ids = array_map(static fn (array $a): string => (string) ($a['id'] ?? ''), array_filter($json, 'is_array'));
        $guardar('ifood-eventos.json', array_values(array_filter($ifoodFila(), static fn (array $ev): bool => !in_array($ev['id'], $ids, true))));
        $ifoodLog('ack ' . implode(',', $ids));
        http_response_code(202);
        exit;
    }
    if (preg_match('~\A/ifood/order/v1\.0/orders/([A-Za-z0-9-]+)\z~', $caminho, $m) && $metodo === 'GET') {
        $ifoodLog('pedido ' . $m[1]);
        $pedido = $ifoodPedidos()[$m[1]] ?? null;
        $pedido === null ? $responder(404, ['error' => 'not found']) : $responder(200, $pedido);
    }
    if (preg_match('~\A/ifood/order/v1\.0/orders/([A-Za-z0-9-]+)/cancellationReasons\z~', $caminho, $m) && $metodo === 'GET') {
        if (!isset($ifoodPedidos()[$m[1]])) {
            $responder(404, ['error' => 'not found']);
        }
        $ifoodLog('motivos ' . $m[1]);
        $responder(200, [['cancelCodeId' => '503', 'description' => 'ITEM INDISPONIVEL'], ['cancelCodeId' => '821', 'description' => 'PEDIDO FORA DA AREA DE ENTREGA']]);
    }
    if (preg_match('~\A/ifood/order/v1\.0/orders/([A-Za-z0-9-]+)/(confirm|startPreparation|readyToPickup|dispatch|requestCancellation)\z~', $caminho, $m) && $metodo === 'POST') {
        if (!isset($ifoodPedidos()[$m[1]])) {
            $responder(404, ['error' => 'not found']);
        }
        $ifoodLog('acao ' . $m[1] . ' ' . $m[2] . ($m[2] === 'requestCancellation' ? ' ' . ($json['cancellationCode'] ?? '') : ''));
        http_response_code(202);
        exit;
    }
    // Plataforma de negociacao (pedido do cliente: cancelar/reembolso).
    if (preg_match('~\A/ifood/order/v1\.0/disputes/([A-Za-z0-9-]+)/(accept|reject)\z~', $caminho, $m) && $metodo === 'POST') {
        if ($m[2] === 'reject' && trim((string) ($json['reason'] ?? '')) === '') {
            $responder(400, ['error' => 'reason obrigatorio']);
        }
        $ifoodLog('disputa ' . $m[1] . ' ' . $m[2] . ($m[2] === 'reject' ? ' ' . $json['reason'] : ''));
        http_response_code(202);
        exit;
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/catalogs\z~', $caminho) && $metodo === 'GET') {
        $responder(200, [['catalogId' => 'cat-ci', 'status' => 'AVAILABLE', 'context' => ['DEFAULT', 'WHITELABEL'], 'modifiedAt' => gmdate('c')]]);
    }
    // Excluir exclusivamente produtos publicados por esta integracao (API Catalog v2).
    if (preg_match('~\\A/ifood/catalog/v2\\.0/merchants/([0-9a-f-]+)/products/([0-9a-f-]+)\\z~', $caminho, $m) && $metodo === 'DELETE') {
        $ifoodLog('excluir-produto ' . $m[2]);
        http_response_code(204);
        exit;
    }
    // Cardapio publicado pelo sistema: categoria, foto, item completo e PATCH de preco/status (guardados no registro).
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/catalogs/cat-ci/categories\z~', $caminho) && $metodo === 'POST') {
        if (trim((string) ($json['name'] ?? '')) === '') {
            $responder(400, ['message' => 'name obrigatorio']);
        }
        $ifoodLog('categoria ' . $json['name']);
        $responder(201, ['id' => 'catpub-' . substr(md5((string) $json['name']), 0, 12), 'name' => $json['name']]);
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/image/upload\z~', $caminho) && $metodo === 'POST') {
        if (!str_starts_with((string) ($json['image'] ?? ''), 'data:image/jpeg;base64,')) {
            $responder(400, ['message' => 'imagem invalida']);
        }
        $ifoodLog('foto');
        $responder(200, ['path' => 'ci/' . substr(md5((string) $json['image']), 0, 16) . '.jpg']);
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/items\z~', $caminho) && $metodo === 'PUT') {
        $produto = $json['products'][0] ?? [];
        if (($json['item']['type'] ?? '') === 'PIZZA') {
            // Mesmas exigencias do guia oficial: quatro grupos com opcao, categoria criada pelo iFood e codigos sem repetir.
            $tipos = array_column($json['optionGroups'] ?? [], 'optionGroupType');
            sort($tipos);
            $codigos = array_column($json['products'] ?? [], 'externalCode');
            $opcoesPizza = array_column($json['options'] ?? [], null, 'id');
            $vazio = array_filter($json['optionGroups'] ?? [], static fn (array $g): bool => array_diff($g['optionIds'] ?? [], array_keys($opcoesPizza)) !== [] || ($g['optionIds'] ?? []) === []);
            $pizzas = $ler('ifood-categoria-pizza.json') ?: []; // id do item => categoria criada para ele
            $dela = $pizzas[$json['item']['id'] ?? ''] ?? null;
            $v4 = static fn (string $u): bool => preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $u) === 1;
            $gruposPorTipo = array_column($json['optionGroups'] ?? [], 'optionIds', 'optionGroupType');
            foreach ($gruposPorTipo['TOPPING'] ?? [] as $sabor) {
                $ligados = array_map(static fn (array $m): string => ($m['parentOptionId'] ?? '') . '|' . ($m['catalogContext'] ?? ''), $opcoesPizza[$sabor]['contextModifiers'] ?? []);
                foreach ($gruposPorTipo['SIZE'] ?? [] as $tam) {
                    if (array_diff([$tam . '|DEFAULT', $tam . '|WHITELABEL'], $ligados) !== []) {
                        $responder(400, ['message' => 'Pizza topping option ' . $sabor . ' must be linked with all sizes in all contexts']);
                    }
                }
            }
            if (array_filter(array_keys($opcoesPizza), static fn ($u): bool => !$v4((string) $u)) !== []) {
                $responder(400, ['message' => 'optionIds must be a UUID']); // o iFood so aceita UUID v4
            }
            if ($tipos !== ['CRUST', 'EDGE', 'SIZE', 'TOPPING'] || $vazio !== [] || count($codigos) !== count(array_unique($codigos)) || !isset($json['item']['price']['value'])) {
                $responder(422, ['message' => 'pizza invalida']);
            }
            if (isset($json['item']['categoryId']) && $json['item']['categoryId'] !== $dela) {
                $responder(409, ['message' => 'Cannot have two categories with same id: [' . $json['item']['categoryId'] . ']']);
            }
            $guardar('ifood-categoria-pizza.json', [$json['item']['id'] => $dela ?? 'catpizza-ci-' . (count($pizzas) + 1)] + $pizzas);
            foreach ($json['options'] as $o) {
                $ifoodLog('pizza-opcao ' . ($o['externalCode'] ?? '') . ' ' . $o['price']['value'] . ' ' . $o['status'] . (isset($o['fractions']) ? ' partes ' . implode('/', $o['fractions']) : ''));
            }
            $ifoodLog('pizza ' . $produto['name'] . ' categoria ' . ($json['item']['categoryId'] ?? 'nova'));
            $responder(200, ['id' => $json['item']['id']]);
        }
        if (!isset($json['item']['id'], $json['item']['categoryId'], $json['item']['price']['value']) || ($produto['name'] ?? '') === '') {
            $responder(400, ['message' => 'item incompleto']);
        }
        $ifoodLog('item ' . $produto['name'] . ' preco ' . $json['item']['price']['value'] . ' grupos ' . count($json['optionGroups'] ?? []) . ' opcoes ' . count($json['options'] ?? [])
            . (isset($produto['imagePath']) ? ' foto' : ''));
        $responder(200, ['batchId' => 'b-' . bin2hex(random_bytes(4))]);
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/(items/price|options/price|options/status)\z~', $caminho, $m) && $metodo === 'PATCH') {
        [$m[2], $m[3]] = explode('/', $m[2]);
        $alvo = $m[2] === 'items' ? ($json['itemId'] ?? '') : ($json['optionId'] ?? '');
        $ifoodLog(($m[2] === 'items' ? 'item' : 'opcao') . '-' . $m[3] . ' ' . $alvo . ' ' . ($m[3] === 'price' ? ($json['price']['value'] ?? '') : ($json['status'] ?? '')));
        $responder(202, ['batchId' => 'b-' . bin2hex(random_bytes(4))]);
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/catalogs/cat-ci/categories\z~', $caminho) && $metodo === 'GET') {
        $modo = $ler('ifood-catalogo-modo.json') ?? 'normal';
        if ($modo === 'erro') {
            $responder(503, ['message' => 'catalogo temporariamente indisponivel']);
        }
        if ($modo === 'vazio') {
            $responder(200, []);
        }
        $itens = [
            ['id' => 'item-ci-1', 'productId' => 'prod-ci-1', 'name' => 'Lanche iFood CI', 'externalCode' => 'PDV-CI-1', 'status' => 'AVAILABLE', 'price' => ['value' => 25.9, 'originalValue' => 25.9]],
            ['id' => 'item-ci-2', 'productId' => 'prod-ci-2', 'name' => 'Item sem par CI', 'status' => $modo === 'excluido' ? 'DELETED' : 'AVAILABLE', 'price' => ['value' => 9.5]],
        ];
        if ($modo === 'um') {
            $itens = array_slice($itens, 0, 1);
        }
        $responder(200, [
            ['id' => 'cat-lanches', 'name' => 'Lanches CI', 'status' => 'AVAILABLE', 'template' => 'DEFAULT', 'items' => $itens],
            ...array_map(static fn (string $item, string $cat): array => ['id' => $cat, 'name' => 'Pizza', 'status' => 'AVAILABLE', 'template' => 'PIZZA',
                'items' => [['id' => $item, 'name' => 'Pizza publicada CI', 'status' => 'AVAILABLE', 'price' => ['value' => 0]]]], array_keys($ler('ifood-categoria-pizza.json') ?: []), $ler('ifood-categoria-pizza.json') ?: []),
        ]);
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/items/status\z~', $caminho) && $metodo === 'PATCH') {
        if ($ler('ifood-falhar-status.json')) {
            $ifoodLog('falha-status ' . ($json['itemId'] ?? '') . ' ' . ($json['status'] ?? ''));
            $responder(503, ['message' => 'falha temporaria de disponibilidade']);
        }
        $ifoodLog('status ' . ($json['itemId'] ?? '') . ' ' . ($json['status'] ?? ''));
        http_response_code(202);
        exit;
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/inventory/batchDelete\z~', $caminho) && $metodo === 'POST') {
        if (!is_array($json['productIds'] ?? null) || $json['productIds'] === []) {
            $responder(400, ['error' => 'productIds obrigatorio']);
        }
        $ifoodLog('remover estoque ' . implode(',', $json['productIds']));
        http_response_code(202);
        exit;
    }
    if (preg_match('~\A/ifood/catalog/v2\.0/merchants/([0-9a-f-]+)/inventory\z~', $caminho) && $metodo === 'POST') {
        $ifoodLog('estoque ' . ($json['productId'] ?? '') . ' ' . ($json['amount'] ?? ''));
        http_response_code(202);
        exit;
    }
}
$responder(404, ['error' => 'rota falsa nao encontrada', 'caminho' => $caminho]);
