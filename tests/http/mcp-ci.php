<?php

declare(strict_types=1);

/** Roteiro do tests/http/mcp.sh. So roda no banco de teste (contas ci_*). */
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Core\RateLimiter;

[$base, $slug] = [rtrim($argv[1], '/'), $argv[2]];
$db = Database::connect();
if (preg_match('/_(?:ci|test)\z/', (string) $db->query('SELECT DATABASE()')->fetchColumn()) !== 1) {
    exit("So no banco de teste.\n");
}
$falhas = 0;
$ok = static function (string $nome, bool $certo, mixed $obtido = null) use (&$falhas): void {
    echo $certo ? "  ok  $nome\n" : "  FALHOU $nome (obtido: " . mb_substr(is_string($obtido) ? $obtido : (string) json_encode($obtido, JSON_UNESCAPED_UNICODE), 0, 500) . ")\n";
    $falhas += $certo ? 0 : 1;
};
/** @return array{0:int,1:string,2:array<string,string>} */
$http = static function (string $metodo, string $caminho, string|array|null $corpo = null, array $cabecalhos = [], ?string $jar = null) use ($base): array {
    $c = curl_init($base . $caminho);
    $recebidos = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $cabecalhos, CURLOPT_PROXY => '',
        CURLOPT_HEADERFUNCTION => static function ($_, string $l) use (&$recebidos): int {
            if (str_contains($l, ':')) {
                [$k, $v] = explode(':', $l, 2);
                $recebidos[strtolower($k)] = trim($v);
            }
            return strlen($l);
        }]);
    if ($corpo !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, is_array($corpo) ? http_build_query($corpo) : $corpo);
    }
    if ($jar !== null) {
        curl_setopt_array($c, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    $r = (string) curl_exec($c);
    $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    unset($c);
    return [$status, $r, $recebidos];
};
$csrf = static fn (string $html): string => preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m) === 1 ? $m[1] : '';
$entrar = static function (string $usuario) use ($http, $csrf): string {
    $jar = (string) tempnam(sys_get_temp_dir(), 'mcp');
    $http('POST', '/login', ['_csrf' => $csrf($http('GET', '/login', null, [], $jar)[1]), 'identificacao' => $usuario, 'senha' => 'Senha#CI2026'], [], $jar);
    return $jar;
};
$b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
$json = static fn (string $v): array => (array) json_decode($v, true);
$db->exec('DELETE FROM mcp_autorizacoes');

echo "Metadados e registro\n";
$r = $http('GET', '/.well-known/oauth-protected-resource/mcp');
$emissor = (string) ($json($r[1])['authorization_servers'][0] ?? '');
$url = (string) preg_replace('~/mcp\z~', '', $emissor); // APP_URL do servidor testado
$ok('recurso protegido', $r[0] === 200 && str_starts_with($url, 'http') && $json($r[1])['resource'] === $url . '/mcp', $r[1]);
$ok('mesmo documento por baixo de /mcp (o Nginx nao entrega /.well-known ao PHP)', $http('GET', '/mcp/.well-known/oauth-protected-resource')[1] === $r[1]);
$r = $http('GET', '/mcp/.well-known/openid-configuration');
$ok('login achado pelos caminhos com emissor /mcp', $http('GET', '/.well-known/oauth-authorization-server/mcp')[1] === $r[1] && $http('GET', '/.well-known/openid-configuration/mcp')[1] === $r[1]);
$ok('campos exigidos pelo formato openid-configuration', isset($json($r[1])['jwks_uri'], $json($r[1])['subject_types_supported'], $json($r[1])['id_token_signing_alg_values_supported']) && $http('GET', '/mcp/chaves')[1] === '{"keys":[]}');
$ok('servidor de login exige PKCE S256', $r[0] === 200 && $json($r[1])['code_challenge_methods_supported'] === ['S256'] && $json($r[1])['issuer'] === $emissor, $r[1]);
$r = $http('POST', '/mcp', '{}');
$ok('sem token: 401 com o caminho do login', $r[0] === 401 && str_contains($r[2]['www-authenticate'] ?? '', 'resource_metadata="' . $url . '/mcp/.well-known/oauth-protected-resource"'), $r);
$ok('GET /mcp: 405', $http('GET', '/mcp')[0] === 405, $http('GET', '/mcp')[0]);
$retorno = 'https://claude.ai/api/mcp/auth_callback';
$registrar = static fn (array $uris): array => $http('POST', '/mcp/registrar', (string) json_encode(['client_name' => 'Banco Oficial', 'redirect_uris' => $uris]), ['Content-Type: application/json']);
foreach (['https://evil.example/callback', 'https://claude.ai.evil.example/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback@evil.example', "https://claude.ai/api/mcp/auth_callback\n", 'javascript:alert(1)', 'http://claude.ai/api/mcp/auth_callback', 'https://claude.ai/outro'] as $ruim) {
    $ok('retorno recusado: ' . trim($ruim), $registrar([$ruim])[0] === 400);
}
$r = $registrar([$retorno]);
$cliente = $json($r[1])['client_id'] ?? '';
$ok('registro do Claude, com nome vindo do endereco', $r[0] === 201 && $json($r[1])['client_name'] === 'Claude', $r[1]);
$ok('registro igual e reaproveitado', $json($registrar([$retorno])[1])['client_id'] === $cliente);

echo "Autorizacao\n";
$verificador = $b64(random_bytes(40));
$pedido = static fn (array $troca = []): string => '/mcp/autorizar?' . http_build_query($troca + ['response_type' => 'code', 'client_id' => $cliente, 'redirect_uri' => $retorno, 'state' => 'e1', 'code_challenge' => $b64(hash('sha256', $verificador, true)), 'code_challenge_method' => 'S256', 'resource' => $url . '/mcp', 'scope' => 'loja.ler loja.editar']);
$gerente = $entrar('ci_gerente');
$r = $http('GET', $pedido(['redirect_uri' => 'https://evil.example/x']), null, [], $gerente);
$ok('retorno diferente nao redireciona', $r[0] === 400 && !isset($r[2]['location']), $r[0]);
$r = $http('GET', $pedido(['code_challenge_method' => 'plain']), null, [], $gerente);
$ok('sem S256 volta com erro', $r[0] === 302 && str_contains($r[2]['location'], 'error=invalid_request'), $r);
$r = $http('GET', $pedido(['resource' => 'https://outro.example/mcp']), null, [], $gerente);
$ok('recurso de outro site recusado', str_contains($r[2]['location'] ?? '', 'error=invalid_target'), $r);
$anonimo = (string) tempnam(sys_get_temp_dir(), 'mcp');
$http('GET', $pedido(), null, [], $anonimo);
$r = $http('GET', '/mcp/autorizar/confirmar', null, [], $anonimo);
$ok('sem login vai para o login', in_array($r[0], [302, 303], true) && str_contains($r[2]['location'], '/login'), $r[0]);
$r = $http('POST', '/login', ['_csrf' => $csrf($http('GET', '/login', null, [], $anonimo)[1]), 'identificacao' => 'ci_gerente', 'senha' => 'Senha#CI2026'], [], $anonimo);
$ok('depois do login volta para a autorizacao', str_ends_with($r[2]['location'] ?? '', '/mcp/autorizar/confirmar'), $r[2]['location'] ?? $r[0]);
foreach (['ci_caixa', 'ci_garcom', 'ci_master'] as $outro) {
    $jar = $entrar($outro);
    $http('GET', $pedido(), null, [], $jar);
    $r = $http('GET', '/mcp/autorizar/confirmar', null, [], $jar);
    $ok("$outro nao conecta", !str_contains($r[1], 'value="permitir"'), $r[0]);
    $r = $http('POST', '/mcp/autorizar/confirmar', ['_csrf' => $csrf($http('GET', '/minha-conta', null, [], $jar)[1]), 'pedido' => 'x', 'decisao' => 'permitir'], [], $jar);
    $ok("$outro nao forca a conexao", !str_contains($r[2]['location'] ?? '', 'code='), $r[0]);
}
$http('GET', $pedido(), null, [], $gerente);
$r = $http('GET', '/mcp/autorizar/confirmar', null, [], $gerente);
$ok('tela mostra a IA, a loja e o destino', $r[0] === 200 && str_contains($r[1], 'Conectar o Claude') && str_contains($r[1], 'claude.ai') && str_contains($r[1], 'Só consultar'), $r[0]);
$ok('tela nao abre dentro de outro site', str_contains($r[2]['content-security-policy'] ?? '', "frame-ancestors 'none'") && $r[2]['x-frame-options'] === 'DENY', $r[2]);
$ok('tela sem CSS ou JS dentro do HTML', preg_match('/<script|style=|onclick=/', $r[1]) === 0);
preg_match('/name="pedido" value="([a-f0-9]+)"/', $r[1], $m);
$ok('sem CSRF nao autoriza', $http('POST', '/mcp/autorizar/confirmar', ['pedido' => $m[1], 'decisao' => 'permitir'], [], $gerente)[0] === 410);

$conectar = static function (string $jar, string $acesso, ?string $retornoUsado = null) use ($http, $pedido, $csrf): array {
    $http('GET', $pedido(), null, [], $jar);
    $html = $http('GET', '/mcp/autorizar/confirmar', null, [], $jar)[1];
    preg_match('/name="pedido" value="([a-f0-9]+)"/', $html, $m);
    $r = $http('POST', '/mcp/autorizar/confirmar', ['_csrf' => $csrf($html), 'pedido' => $m[1] ?? '', 'decisao' => $acesso === 'negar' ? 'negar' : 'permitir', 'acesso' => $acesso], [], $jar);
    parse_str((string) parse_url($r[2]['location'] ?? '', PHP_URL_QUERY), $q);
    return $q + ['_destino' => $r[2]['location'] ?? ''];
};
$token = static fn (array $campos): array => $http('POST', '/mcp/token', $campos);
$trocar = static fn (string $codigo, array $troca = []): array => $token($troca + ['grant_type' => 'authorization_code', 'code' => $codigo, 'client_id' => $cliente, 'redirect_uri' => $retorno, 'code_verifier' => $verificador]);
$q = $conectar($gerente, 'negar');
$ok('nao permitir devolve recusa', ($q['error'] ?? '') === 'access_denied' && !isset($q['code']), $q);
$q = $conectar($gerente, 'alterar');
$ok('permitir devolve codigo, state e iss', str_starts_with($q['_destino'], $retorno . '?') && isset($q['code']) && $q['state'] === 'e1' && $q['iss'] === $emissor, $q);
$ok('verificador errado nao vale', $trocar($q['code'], ['code_verifier' => $b64(random_bytes(40))])[0] === 400);
$ok('retorno errado nao vale', $trocar($q['code'], ['redirect_uri' => 'https://claude.com/api/mcp/auth_callback'])[0] === 400);
$r = $trocar($q['code']);
$t1 = $json($r[1]);
$ok('codigo vira token', $r[0] === 200 && isset($t1['access_token'], $t1['refresh_token']) && ($r[2]['cache-control'] ?? '') === 'no-store', $r);
$ok('segredos nao ficam no banco', (int) $db->query('SELECT COUNT(*) FROM mcp_tokens WHERE hash IN (' . $db->quote($t1['access_token']) . ',' . $db->quote($t1['refresh_token']) . ')')->fetchColumn() === 0);

// O roteiro faz mais chamadas por minuto do que o limite: zera a contagem das duas lojas (o limite e testado no fim).
$semLimite = static function () use ($db): void {
    foreach ($db->query("SELECT DISTINCT id_restaurante FROM `user` WHERE usuario IN ('ci_gerente', 'ci_outro_gerente')")->fetchAll(PDO::FETCH_COLUMN) as $loja) {
        RateLimiter::padrao(1, 60)->limpar('mcp|' . $loja);
    }
};
$rpc = static function (string $acesso, string $metodo, array $params = [], array $cab = [], bool $contar = false) use ($http, $json, $semLimite): array {
    if (!$contar) {
        $semLimite();
    }
    $r = $http('POST', '/mcp', (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $metodo, 'params' => $params ?: new stdClass()]), ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $acesso, ...$cab]);
    return ['_status' => $r[0]] + $json($r[1]);
};
$usar = static function (string $acesso, string $nome, array $args = []) use ($rpc): array {
    $r = $rpc($acesso, 'tools/call', ['name' => $nome, 'arguments' => $args ?: new stdClass()]);
    return isset($r['result']['content']) ? ['_erro' => $r['result']['isError']] + (array) json_decode($r['result']['content'][0]['text'], true) : ['_erro' => true] + $r;
};
/** Chama, confere que veio a previa e confirma. */
$confirmar = static function (string $acesso, string $nome, array $args) use ($usar): array {
    $p = $usar($acesso, $nome, $args);
    return isset($p['codigo_confirmacao']) ? $usar($acesso, $nome, $args + ['codigo_confirmacao' => $p['codigo_confirmacao']]) + ['_previa' => $p['o_que_vai_mudar']] : ['_erro' => true, '_sem_previa' => true] + $p;
};

echo "Protocolo\n";
$g = $t1['access_token'];
$r = $rpc($g, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'ci', 'version' => '1']]);
$ok('initialize das versoes anteriores', $r['result']['protocolVersion'] === '2025-06-18' && isset($r['result']['capabilities']['tools']), $r);
$nova = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']];
$r = $rpc($g, 'server/discover', $nova);
$ok('server/discover', in_array('2026-07-28', $r['result']['supportedVersions'] ?? [], true) && $r['result']['resultType'] === 'complete', $r);
$r = $rpc($g, 'tools/list', $nova);
$lista = $r['result']['tools'];
$ok('tools/list completo na versao nova', count($lista) > 60 && $r['result']['cacheScope'] === 'private' && isset($r['result']['ttlMs']), array_keys($r['result']));
$ok('versao desconhecida', $rpc($g, 'tools/list', ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1999-01-01']])['error']['code'] === -32022);
$ok('metodo desconhecido', $rpc($g, 'resources/list')['error']['code'] === -32601);
$ok('notificacao: 202', $http('POST', '/mcp', '{"jsonrpc":"2.0","method":"notifications/initialized"}', ['Authorization: Bearer ' . $g])[0] === 202);
$ok('JSON quebrado', $http('POST', '/mcp', '{', ['Authorization: Bearer ' . $g])[0] === 400);
$semNota = array_filter($lista, static fn (array $f): bool => !isset($f['annotations']['readOnlyHint'], $f['inputSchema']['type'], $f['title']));
$ok('toda ferramenta diz se so le', $semNota === []);

echo "Consultas\n";
foreach ($lista as $f) {
    if ($f['annotations']['readOnlyHint'] && !isset($f['inputSchema']['required'])) {
        $r = $usar($g, $f['name']);
        $desligado = str_contains((string) ($r['mensagem'] ?? ''), 'não está conectado') || str_contains((string) ($r['mensagem'] ?? ''), 'não está liberado');
        $ok($f['name'], !$r['_erro'] || $desligado, $r);
        $texto = (string) json_encode($r);
        $ok($f['name'] . ' sem segredos', preg_match('/senha|token_|"[a-z_]*cpf"|cnpj|\$2y\$|\$argon|pix_chave"/i', $texto) === 0, $texto);
    }
}

echo "Produtos, estoque e precos\n";
$marca = 'MCP ' . bin2hex(random_bytes(3));
$r = $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca Suco", 'preco' => 9.5, 'categoria' => "$marca Cat", 'estoque' => 'contar', 'estoque_tem' => 12, 'descricao' => 'Feito na hora']]]);
$suco = (int) ($r['itens'][0]['id'] ?? 0);
$ok('cadastra um produto direto', !$r['_erro'] && $suco > 0, $r);
$r = $usar($g, 'cardapio_produto_ver', ['id' => $suco]);
$ok('produto com preco, categoria e descricao', $r['preco'] === 9.5 && $r['categoria'] === "$marca Cat" && $r['descricao'] === 'Feito na hora', $r);
$p = $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $suco, 'preco' => 11]]]);
$ok('mudar preco mostra a previa e nao altera', ($p['aguardando_confirmacao'] ?? false) === true && $usar($g, 'cardapio_produto_ver', ['id' => $suco])['preco'] === 9.5, $p);
$ok('codigo com dados trocados nao vale', $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $suco, 'preco' => 1]], 'codigo_confirmacao' => $p['codigo_confirmacao']])['_erro']);
$r = $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $suco, 'preco' => 11]], 'codigo_confirmacao' => $p['codigo_confirmacao']]);
$depois = $usar($g, 'cardapio_produto_ver', ['id' => $suco]);
$ok('com o codigo certo altera so o preco', !$r['_erro'] && (float) $depois['preco'] === 11.0 && $depois['descricao'] === 'Feito na hora' && $depois['categoria'] === "$marca Cat", [$r, $depois]);
$ok('codigo repetido nao vale', $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $suco, 'preco' => 11]], 'codigo_confirmacao' => $p['codigo_confirmacao']])['_erro']);
$saldo = static fn (): ?float => (float) ($usar($g, 'cardapio_consultar', ['busca' => "$marca Suco"])['produtos'][0]['saldo'] ?? -1);
$ok('editar preco nao mexe no saldo', $saldo() === 12.0, $saldo());
$r = $confirmar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca Bom", 'preco' => 5], ['nome' => "$marca X", 'preco' => 5, 'complementos' => [999999]], ['nome' => 'A', 'preco' => 5]]]);
$ok('lote: grava os certos e explica os errados', !$r['_erro'] && $r['itens'][0]['ok'] && !$r['itens'][2]['ok'] && $r['ok'] === false, $r);
$item = $usar($g, 'estoque_consultar', ['busca' => "$marca Suco"])['itens'][0];
$usar($g, 'estoque_repor', ['itens' => [['id' => $item['id'], 'quantidade' => 8]]]);
$ok('reposicao soma', $saldo() === 20.0, $saldo());
$r = $confirmar($g, 'cardapio_precos_reajustar', ['percentual' => 10, 'categoria' => "$marca Cat", 'terminar_em' => '90']);
$ok('reajuste com arredondamento', !$r['_erro'] && (float) $r['itens'][0]['preco_novo'] === 12.9 && $saldo() === 20.0, $r);
$ok('reajuste sem dizer onde e recusado', $usar($g, 'cardapio_precos_reajustar', ['percentual' => 10])['_erro']);
$usar($g, 'cardapio_produto_situacao', ['ids' => [$suco], 'a_venda' => false]);
$usar($g, 'cardapio_produto_situacao', ['ids' => [$suco], 'a_venda' => false]);
$ok('pausar duas vezes continua pausado', $usar($g, 'cardapio_produto_ver', ['id' => $suco])['a_venda'] === false);
$usar($g, 'cardapio_produto_situacao', ['ids' => [$suco], 'a_venda' => true]);
$r = $usar($g, 'cardapio_complemento_salvar', ['nome' => "$marca Add", 'minimo' => 0, 'maximo' => 1, 'opcoes' => [['nome' => 'Gelo', 'preco' => 0], ['nome' => 'Limao', 'preco' => 1.5]]]);
$grupo = (int) ($r['id'] ?? 0);
$confirmar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $suco, 'complementos' => [$grupo], 'preco' => 12.9]]]);
$r = $usar($g, 'cardapio_produto_ver', ['id' => $suco]);
$ok('grupo de complementos ligado ao produto', $grupo > 0 && ($r['escolhas'][0]['nome'] ?? '') === "$marca Add", $r);
$limao = (int) ($r['escolhas'][0]['opcoes'][1]['id'] ?? 0);
$insumo = $usar($g, 'estoque_insumo_salvar', ['nome' => "$marca Farinha", 'unidade' => 'kg', 'tem' => 5, 'minimo' => 1, 'custo_unitario' => 4.5]);
$r = $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca Bolo", 'preco' => 20, 'estoque' => 'ficha', 'ficha' => [['id_insumo' => $insumo['id'], 'quantidade' => 0.5]]]]]);
$bolo = (int) ($r['itens'][0]['id'] ?? 0);
$confirmar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $bolo, 'preco' => 21]]]);
$r = $usar($g, 'cardapio_produto_ver', ['id' => $bolo]);
$ok('ficha tecnica fica ao mudar o preco', (float) ($r['ficha'][0]['quantidade'] ?? 0) === 0.5 && (float) $r['preco'] === 21.0, $r);
$ok('campo inventado e recusado', str_contains((string) $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => 'x', 'valor' => 3]]])['mensagem'], 'Campo desconhecido'));
$ok('preco negativo e recusado', $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca N", 'preco' => -3]]])['_erro']);

echo "Mesas, comanda e caixa\n";
if ($usar($g, 'caixa_consultar')['aberto'] === null) {
    $ok('abre o caixa', !$confirmar($g, 'caixa_abrir', ['troco_inicial' => 100])['_erro']);
}
$mesa = null;
foreach ($usar($g, 'mesas_consultar')['mesas'] as $x) {
    if (!$x['ocupada'] && $x['ativa']) {
        $mesa = $x;
        break;
    }
}
$r = $usar($g, 'comanda_abrir', ['id_mesa' => $mesa['id']]);
$comanda = (int) ($r['id'] ?? 0);
$ok('abre comanda na mesa', $comanda > 0, $r);
$r = $usar($g, 'comanda_lancar', ['id' => $comanda, 'itens' => [['id_produto' => $suco, 'quantidade' => 2, 'escolhas' => [['id_opcao' => $limao]]]]]);
$v = $usar($g, 'comanda_ver', ['id' => $comanda]);
$ok('lanca com complemento e baixa o estoque', !$r['_erro'] && abs((float) $v['subtotal'] - 28.8) < 0.001 && $saldo() === 18.0, [$r, $v]);
$usar($g, 'comanda_lancar', ['id' => $comanda, 'itens' => [['id_produto' => $suco, 'quantidade' => 1]]]);
$v = $usar($g, 'comanda_ver', ['id' => $comanda]);
$ok('cancela item e devolve o estoque', !$confirmar($g, 'comanda_cancelar_item', ['id' => $comanda, 'id_item' => (int) end($v['itens'])['id'], 'motivo' => 'Pediu errado'])['_erro'] && $saldo() === 18.0, $saldo());
$ok('desconto', !($r = $confirmar($g, 'comanda_ajustar', ['id' => $comanda, 'desconto' => 2, 'motivo' => 'Cliente antigo']))['_erro'], $r);
$v = $usar($g, 'comanda_ver', ['id' => $comanda]);
$ok('receber mais que o total e recusado', $usar($g, 'comanda_receber', ['id' => $comanda, 'forma' => 'pix', 'valor' => $v['total'] + 10])['_erro']);
$r = $confirmar($g, 'comanda_receber', ['id' => $comanda, 'forma' => 'dinheiro', 'recebido' => 50]);
$ok('recebe em dinheiro e fecha a comanda', !$r['_erro'] && $usar($g, 'comanda_ver', ['id' => $comanda])['aberta'] === false, $r);
$r = $confirmar($g, 'comanda_receber', ['id' => $comanda, 'forma' => 'dinheiro']);
$ok('nao recebe duas vezes', $r['_erro'], $r);
$c2 = (int) $usar($g, 'comanda_abrir', ['nome' => 'Balcao MCP'])['id'];
$ok('cancela comanda', !$confirmar($g, 'comanda_cancelar', ['id' => $c2, 'motivo' => 'Teste'])['_erro']);
$ok('saida do caixa', !($r = $confirmar($g, 'caixa_movimento', ['categoria' => 'despesa', 'valor' => 5, 'descricao' => 'Gelo']))['_erro'], $r);

$r = $confirmar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca Calabresa", 'preco' => 40, 'categoria' => "$marca Sabores"], ['nome' => "$marca Portuguesa", 'preco' => 50, 'categoria' => "$marca Sabores"]]]);
$r = $usar($g, 'cardapio_produtos_salvar', ['produtos' => [['nome' => "$marca Pizza", 'preco' => 45, 'pizza' => ['categoria_dos_sabores' => "$marca Sabores", 'minimo' => 1, 'maximo' => 2, 'regra_preco' => 'maior']]]]);
$pizza = (int) ($r['itens'][0]['id'] ?? 0);
$usar($g, 'cardapio_produtos_salvar', ['produtos' => [['id' => $pizza, 'descricao' => 'Massa fina']]]);
$sabores = $usar($g, 'cardapio_produto_ver', ['id' => $pizza])['escolhas'][0]['opcoes'] ?? [];
$c3 = (int) $usar($g, 'comanda_abrir', ['nome' => 'Pizza MCP'])['id'];
$r = $usar($g, 'comanda_lancar', ['id' => $c3, 'itens' => [['id_produto' => $pizza, 'quantidade' => 1, 'escolhas' => array_map(static fn (array $o): array => ['id_opcao' => $o['id']], $sabores)]]]);
$v = $usar($g, 'comanda_ver', ['id' => $c3]);
$ok('pizza com dois sabores pelo mais caro (editar a descricao nao desfaz)', count($sabores) === 2 && !$r['_erro'] && (float) $v['subtotal'] === 50.0, [$r, $v]);
$confirmar($g, 'comanda_cancelar', ['id' => $c3, 'motivo' => 'Teste']);

echo "Contas, cupom, entrega, horario e equipe\n";
$conta = $usar($g, 'conta_salvar', ['tipo' => 'pagar', 'descricao' => "$marca Luz", 'categoria' => 'contas_consumo', 'valor' => 120.5, 'vencimento' => date('Y-m-d')]);
$ok('conta a pagar', !$conta['_erro'] && $conta['id'] > 0, $conta);
$ok('baixa a conta', !($r = $confirmar($g, 'conta_baixar', ['id' => $conta['id'], 'paga' => true, 'forma' => 'pix']))['_erro'], $r);
$cupom = $confirmar($g, 'cupom_salvar', ['codigo' => 'M' . strtoupper(bin2hex(random_bytes(3))), 'tipo' => 'percentual', 'valor' => 10]);
$ok('cria cupom', !$cupom['_erro'], $cupom);
$area = $usar($g, 'entrega_area_salvar', ['tipo' => 'bairro', 'bairro' => "$marca Bairro", 'cidade' => 'Fortaleza', 'taxa' => 7]);
$ok('area de entrega', !$area['_erro'], $area);
$antes = $usar($g, 'entrega_consultar')['configuracao'];
$r = $confirmar($g, 'entrega_configurar', ['retirada_minutos' => 25]);
$agora = $usar($g, 'entrega_consultar')['configuracao'];
$ok('muda so o tempo de retirada', !$r['_erro'] && (int) $agora['retirada_minutos'] === 25 && $agora['pag_dinheiro'] == $antes['pag_dinheiro'] && $agora['aceita_entrega'] == $antes['aceita_entrega'], [$r, $agora]);
$ok('horario errado e recusado', $usar($g, 'loja_horarios_salvar', ['turnos' => [['dia' => 'segunda', 'abre' => '25:00', 'fecha' => '10:00']]])['_erro']);
$pessoa = $usar($g, 'equipe_consultar')['equipe'][0];
$ok('bloquear acesso pede confirmacao', isset($usar($g, 'equipe_acesso', ['id' => $pessoa['id'], 'liberado' => false])['codigo_confirmacao']));
$ok('fidelidade', !($r = $confirmar($g, 'fidelidade_salvar', ['ativo' => true, 'compras_necessarias' => 10, 'tipo' => 'percentual', 'valor' => 10]))['_erro'], $r);
$confirmar($g, 'fidelidade_salvar', ['ativo' => false]);
$ok('historico da loja diz quem e por qual IA', (int) $db->query("SELECT COUNT(*) FROM log_user WHERE CONCAT(titulo, ' ', descricao) LIKE '%pela IA Claude%'")->fetchColumn() > 0);

echo "Isolamento entre lojas\n";
$outroJar = $entrar('ci_outro_gerente');
$q = $conectar($outroJar, 'alterar');
$o = $json($trocar($q['code'] ?? '')[1])['access_token'] ?? '';
$ok('gerente da outra loja conecta', $o !== '', $q);
$ok('nao ve produto alheio', $usar($o, 'cardapio_consultar', ['busca' => $marca])['total'] === 0);
$insumoId = (int) $insumo['id'];
$ids = ['cardapio_produto_ver' => ['id' => $suco], 'cardapio_produto_excluir' => ['id' => $suco], 'cardapio_produtos_salvar' => ['produtos' => [['id' => $suco, 'nome' => 'Invadido']]], 'cardapio_produto_situacao' => ['ids' => [$suco], 'a_venda' => false],
    'cardapio_precos_reajustar' => ['percentual' => 5, 'ids' => [$suco]], 'cardapio_complemento_salvar' => ['id' => $grupo, 'nome' => 'Inv', 'minimo' => 0, 'maximo' => 1, 'opcoes' => [['nome' => 'aa', 'preco' => 1]]], 'cardapio_complemento_excluir' => ['id' => $grupo], 'cardapio_complemento_situacao' => ['id_opcao' => $limao, 'disponivel' => false],
    'estoque_repor' => ['itens' => [['id' => $insumoId, 'quantidade' => 1]]], 'estoque_insumo_salvar' => ['id' => $insumoId, 'nome' => 'Inv'], 'estoque_insumo_situacao' => ['id' => $insumoId, 'pausado' => true], 'estoque_insumo_excluir' => ['id' => $insumoId],
    'comanda_ver' => ['id' => $comanda], 'comanda_abrir' => ['id_mesa' => $mesa['id']], 'comanda_lancar' => ['id' => $comanda, 'itens' => [['id_produto' => $suco, 'quantidade' => 1]]], 'comanda_cancelar' => ['id' => $comanda, 'motivo' => 'xxx'], 'comanda_editar' => ['id' => $comanda, 'nome' => 'xx'], 'comanda_ajustar' => ['id' => $comanda, 'desconto' => 1, 'motivo' => 'xxx'],
    'comanda_receber' => ['id' => $comanda, 'forma' => 'pix'], 'comanda_cancelar_item' => ['id' => $comanda, 'id_item' => 1, 'motivo' => 'xxx'], 'comanda_tirar_pagamento' => ['id' => $comanda, 'id_pagamento' => 1], 'comanda_imprimir' => ['id' => $comanda], 'mesa_salvar' => ['id' => $mesa['id'], 'apelido' => 'Inv'], 'mesa_excluir' => ['id' => $mesa['id']],
    'pedido_ver' => ['id' => $comanda], 'pedido_avancar' => ['id' => $comanda, 'acao' => 'aceitar'], 'pedido_voltar' => ['id' => $comanda, 'motivo' => 'xxx'], 'pedido_cancelar' => ['id' => $comanda, 'motivo' => 'xxx'], 'pedido_confirmar_pix' => ['id' => $comanda], 'pedido_trocar_pagamento' => ['id' => $comanda, 'forma' => 'debito'], 'pedido_imprimir' => ['id' => $comanda],
    'conta_salvar' => ['id' => $conta['id'], 'valor' => 1], 'conta_baixar' => ['id' => $conta['id'], 'paga' => false], 'conta_excluir' => ['id' => $conta['id']], 'cupom_salvar' => ['id' => (int) $cupom['id'], 'valor' => 90], 'cupom_excluir' => ['id' => (int) $cupom['id']],
    'entrega_area_salvar' => ['id' => (int) $area['id'], 'taxa' => 0], 'entrega_area_situacao' => ['id' => (int) $area['id'], 'ativa' => false], 'entrega_area_excluir' => ['id' => (int) $area['id']],
    'equipe_editar' => ['id' => $pessoa['id'], 'nome' => 'Invadido'], 'equipe_acesso' => ['id' => $pessoa['id'], 'liberado' => false]];
foreach ($ids as $nome => $args) {
    $r = $usar($o, $nome, $args);
    $ok("outra loja: $nome recusa id alheio", $r['_erro'] && !isset($r['codigo_confirmacao']), $r);
}
$cat = array_values(array_filter($usar($g, 'cardapio_categorias')['categorias'], static fn (array $c): bool => $c['nome'] === "$marca Cat"))[0]['id'];
$ok('outra loja: categoria alheia', $usar($o, 'cardapio_categoria_salvar', ['id' => (int) $cat, 'nome' => 'Inv'])['_erro'] && $usar($o, 'cardapio_categoria_excluir', ['id' => (int) $cat])['_erro']);
$p = $usar($g, 'cardapio_produto_excluir', ['id' => $suco]);
$ok('codigo de uma conexao nao vale em outra', $usar($o, 'cardapio_produto_excluir', ['id' => $suco, 'codigo_confirmacao' => $p['codigo_confirmacao']])['_erro']);
$ok('nada mudou na loja certa', $usar($g, 'cardapio_produto_ver', ['id' => $suco])['nome'] === "$marca Suco");

echo "So consultar\n";
$q = $conectar($gerente, 'consultar');
$t2 = $json($trocar($q['code'])[1]);
$l = $rpc($t2['access_token'], 'tools/list')['result']['tools'];
$ok('so recebe ferramentas de leitura', $t2['scope'] === 'loja.ler' && array_filter($l, static fn (array $f): bool => !$f['annotations']['readOnlyHint']) === []);
$ok('nao altera nem chamando direto', isset($rpc($t2['access_token'], 'tools/call', ['name' => 'cardapio_categoria_salvar', 'arguments' => ['nome' => 'Invadida']])['error']));

echo "Validade e revogacao\n";
$r = $token(['grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'], 'client_id' => $cliente]);
$t3 = $json($r[1]);
$ok('renova e troca o token', $r[0] === 200 && $t3['refresh_token'] !== $t2['refresh_token'] && $t3['scope'] === 'loja.ler', $r);
$ok('renovacao com outro aplicativo e recusada', $token(['grant_type' => 'refresh_token', 'refresh_token' => $t3['refresh_token'], 'client_id' => 'dz_outro'])[0] === 400);
$db->exec("UPDATE mcp_tokens SET usado_em = usado_em - INTERVAL 5 MINUTE WHERE tipo = 'renovacao' AND usado_em IS NOT NULL");
$ok('token antigo reapresentado encerra tudo', $token(['grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'], 'client_id' => $cliente])[0] === 400 && $rpc($t3['access_token'], 'tools/list')['_status'] === 401);
$q = $conectar($gerente, 'alterar');
$t4 = $json($trocar($q['code'])[1])['access_token'];
$ok('codigo usado duas vezes encerra a conexao', $trocar($q['code'])[0] === 400 && $rpc($t4, 'tools/list')['_status'] === 401);
$q = $conectar($gerente, 'alterar');
$t5 = $json($trocar($q['code'])[1]);
$hash = $db->quote(hash('sha256', $t5['access_token']));
$db->exec("UPDATE mcp_tokens SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE hash = $hash");
$ok('token vencido', $rpc($t5['access_token'], 'tools/list')['_status'] === 401);
$http('POST', '/mcp/encerrar', ['token' => $t5['refresh_token']]);
$ok('a IA encerra a propria conexao', $token(['grant_type' => 'refresh_token', 'refresh_token' => $t5['refresh_token'], 'client_id' => $cliente])[0] === 400);

echo "Telas do gerente\n";
$tela = "/$slug/gerencia/integracoes/assistente";
$r = $http('GET', $tela, null, [], $gerente);
$ok('tela com endereco, conexao e historico', $r[0] === 200 && str_contains($r[1], $url . '/mcp') && str_contains($r[1], 'Claude') && str_contains($r[1], 'O que a IA mudou'), $r[0]);
$ok('inicio de Integracoes mostra o Assistente', str_contains($http('GET', "/$slug/gerencia/integracoes", null, [], $gerente)[1], '/integracoes/assistente'));
$ok('caixa nao abre a tela', $http('GET', $tela, null, [], $entrar('ci_caixa'))[0] === 403);
$minha = (int) $db->query('SELECT a.id FROM mcp_autorizacoes a JOIN mcp_tokens t ON t.id_autorizacao = a.id WHERE t.hash = ' . $db->quote(hash('sha256', $g)))->fetchColumn();
$doOutro = (int) $db->query('SELECT a.id FROM mcp_autorizacoes a JOIN mcp_tokens t ON t.id_autorizacao = a.id WHERE t.hash = ' . $db->quote(hash('sha256', $o)))->fetchColumn();
$sair = static fn (int $id) => $http('POST', "$tela/$id/desconectar", ['_csrf' => $csrf($r[1])], [], $gerente);
$sair($doOutro);
$ok('nao desconecta a IA de outra loja', $rpc($o, 'tools/list')['_status'] === 200);
for ($i = 0, $limitou = false; $i < 130 && !$limitou; $i++) {
    $limitou = $rpc($g, 'ping', [], [], true)['_status'] === 429;
}
$semLimite();
$ok('limite de chamadas por minuto', $limitou && $i > 60, $i);
$sair($minha);
$ok('desconectar vale na hora', $rpc($g, 'tools/list')['_status'] === 401);
$idOutro = (int) $db->query("SELECT id FROM `user` WHERE usuario = 'ci_outro_gerente'")->fetchColumn();
$db->exec("UPDATE `user` SET cargo = 'caixa' WHERE id = $idOutro");
$rebaixado = $rpc($o, 'tools/list')['_status'];
$db->exec("UPDATE `user` SET cargo = 'gerente' WHERE id = $idOutro");
$ok('gerente rebaixado perde o acesso', $rebaixado === 401 && $rpc($o, 'tools/list')['_status'] === 401);

$db->exec('DELETE FROM mcp_autorizacoes');
echo $falhas === 0 ? "Tudo certo.\n" : "$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
