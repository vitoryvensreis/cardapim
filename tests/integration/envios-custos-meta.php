<?php

declare(strict_types=1);

// Relatorio de envios e custo da Meta com MySQL: registro por canal, retorno da Meta, custo, filtros, limpeza e troca da estimativa pelo valor informado.
// Uso: CI=true MAIL_DRIVER=log php tests/integration/envios-custos-meta.php
putenv('WAHA_URL=http://127.0.0.1:18099/waha');
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaCustosApi;
use Cardapim\Repositories\Plataforma\EnvioMensagemRepository as Envio;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Services\Plataforma\CustosMeta;
use Cardapim\Services\Plataforma\EnviosMensagens;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RegistroEnvios;
use Cardapim\Shared\Http\RespostaHttp;
use Cardapim\Shared\Seguranca\Cripto;

$db = Database::connect();
if (getenv('CI') !== 'true' || $db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    fwrite(STDERR, "Somente no banco de CI.\n");
    exit(1);
}
$falhas = 0;
$ok = static function (bool $c, string $nome) use (&$falhas): void {
    if (!$c) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};
$perto = static fn (float $a, float $b): bool => abs($a - $b) < 0.000001;
$json = static fn (array $d, int $s = 200): RespostaHttp => new RespostaHttp($s, (string) json_encode($d));
$loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
$salvos = $db->query("SELECT chave, valor FROM configuracoes WHERE chave IN ('meta_otp_global', 'meta_otp_webhook', 'meta_custos')")->fetchAll(PDO::FETCH_KEY_PAIR);
$limpar = static function () use ($db, $loja): void {
    foreach (['mensagens_envios', 'meta_custos', 'api_uso', 'api_precos'] as $t) {
        $db->exec('DELETE FROM ' . $t);
    }
    $db->exec("DELETE FROM configuracoes WHERE chave = 'meta_custos'");
    $db->exec("DELETE FROM meta_restaurantes WHERE id_restaurante = $loja");
    CustosApi::esquecer();
};
$limpar();
$phoneLoja = '55501111';
$db->prepare('INSERT INTO meta_restaurantes (id_restaurante, waba_id, phone_id, numero, credenciais, registrado, inscrito) VALUES (?, ?, ?, ?, ?, 1, 1)')->execute([$loja, '77702222', $phoneLoja, '+55 85 98888-0001', Cripto::cifrar('token-da-loja-ci-000000')]);

// Registro: um por canal, sem texto nem codigo.
$url = static fn (string $phone): string => 'https://graph.facebook.com/v27.0/' . $phone . '/messages';
RegistroEnvios::motivo('codigo');
RegistroEnvios::registrar($url('44403333'), ['to' => '5585999990001', 'type' => 'template', 'template' => ['name' => 'codigo_acesso', 'components' => [['text' => '123456']]]], $json(['messages' => [['id' => 'wamid.A']]]));
RegistroEnvios::motivo('aviso_pronto', 77);
RegistroEnvios::registrar($url($phoneLoja), ['to' => '5585999990002', 'type' => 'text', 'text' => ['body' => 'segredo']], $json(['messages' => [['id' => 'wamid.B']]]));
RegistroEnvios::registrar($url($phoneLoja), ['status' => 'read', 'message_id' => 'x'], $json([]));
RegistroEnvios::motivo('bot', null, '5585999990003');
RegistroEnvios::registrar('http://127.0.0.1:18099/waha/api/sendText', ['session' => 'deliveryzim_r' . $loja . '_abcdef12', 'chatId' => '66821349000000@lid', 'text' => 'segredo'], $json([], 201));
RegistroEnvios::registrar('http://127.0.0.1:18099/waha/api/startTyping', ['session' => 'x', 'chatId' => '5585999990003@c.us'], $json([]));
RegistroEnvios::registrar($url($phoneLoja), ['to' => '5585999990004', 'type' => 'text'], $json(['error' => ['code' => 131042]], 400));
RegistroEnvios::motivo('codigo');
RegistroEnvios::registrar('https://sms.exemplo.com/3rdparty/v1/messages', ['textMessage' => ['text' => '123456'], 'phoneNumbers' => ['+5585999990005']], null);
$linhas = $db->query('SELECT * FROM mensagens_envios ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$ok(count($linhas) === 5, 'cinco envios; leitura e "digitando" nao contam (' . count($linhas) . ')');
$ok(!str_contains((string) json_encode($linhas), 'segredo') && !str_contains((string) json_encode($linhas), '123456'), 'texto e codigo nunca guardados');
$ok((int) $linhas[0]['loja'] === 0 && $linhas[0]['motivo'] === 'codigo' && $linhas[0]['pedido'] === null && $linhas[0]['destino'] === '5585999990001', 'codigo da plataforma');
$ok((int) $linhas[1]['loja'] === $loja && $linhas[1]['motivo'] === 'aviso_pronto' && (int) $linhas[1]['pedido'] === 77, 'aviso da loja pelo numero oficial, com o pedido');
$ok($linhas[2]['canal'] === 'qr' && (int) $linhas[2]['loja'] === $loja && $linhas[2]['destino'] === '5585999990003', 'QR Code: loja pela sessao e telefone real do contato escondido');
$ok((int) $linhas[3]['situacao'] === Envio::FALHOU && $linhas[3]['erro'] === '131042', 'recusa com o motivo');
$ok($linhas[4]['canal'] === 'sms' && (int) $linhas[4]['situacao'] === Envio::INCERTA, 'sem resposta fica sem confirmacao');

// Retorno da Meta: completa a linha, nunca volta e cria a que nao conhecia.
$repo = new Envio($db);
$entry = static fn (string $phone, array $s): array => ['changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => $phone], 'statuses' => $s]]]];
$status = static fn (string $id, string $st, ?array $preco = null): array => ['id' => $id, 'status' => $st, 'recipient_id' => '5585999990002', 'timestamp' => (string) time()] + ($preco === null ? [] : ['pricing' => $preco]);
$repo->daMeta($entry($phoneLoja, [$status('wamid.B', 'read', ['type' => 'regular', 'category' => 'service']), $status('wamid.B', 'delivered'), $status('wamid.C', 'sent', ['type' => 'free_customer_service', 'category' => 'service'])]), $phoneLoja, $loja);
$repo->daMeta($entry('outro', [$status('wamid.D', 'sent')]), $phoneLoja, $loja);
$b = $db->query("SELECT * FROM mensagens_envios WHERE motivo = 'aviso_pronto'")->fetch(PDO::FETCH_ASSOC);
$ok((int) $b['situacao'] === Envio::LIDA && $b['cobranca'] === 'regular' && $b['categoria'] === 'service', 'lida, cobrada e sem voltar para entregue');
$ok((int) $db->query('SELECT COUNT(*) FROM mensagens_envios')->fetchColumn() === 6, 'mensagem desconhecida entra uma vez; outro numero e ignorado');
RegistroEnvios::motivo('bot');
RegistroEnvios::registrar($url($phoneLoja), ['to' => '5585999990002', 'type' => 'text'], $json(['messages' => [['id' => 'wamid.C']]]));
$ok((int) $db->query("SELECT COUNT(*) FROM mensagens_envios WHERE motivo = 'bot' AND canal = 'oficial' AND cobranca = 'free_customer_service'")->fetchColumn() === 1, 'aviso da Meta antes do registro: a linha e a mesma');

// Relatorio: custo separado entre plataforma e lojas.
$s = new EnviosMensagens($db);
$f = EnviosMensagens::filtros(['de' => date('Y-m-d'), 'ate' => date('Y-m-d')]);
$r = $s->resumo($f);
$ok($r['total'] === 6 && $r['falhas'] === 1 && $perto($r['plataforma'], 0.035) && $perto($r['lojas'], 0.035) && $r['canais']['oficial']['gratis'] === 1, 'totais e quem paga');
$ok($s->resumo(EnviosMensagens::filtros(['motivo' => 'avisos']))['total'] === 1 && $s->resumo(EnviosMensagens::filtros(['telefone' => '0003']))['total'] === 1 && $s->resumo(EnviosMensagens::filtros(['loja' => '0']))['total'] === 2, 'filtros');
$x = EnviosMensagens::filtros(['de' => '2026-99-99', 'ate' => "1' OR 1=1", 'canal' => 'x', 'loja' => '-1', 'motivo' => ['a'], 'telefone' => '%_']);
$ok($x['ate'] === date('Y-m-d') && $x['de'] === date('Y-m-01') && $x['canal'] === '' && $x['loja'] === null && $x['motivo'] === '' && $x['telefone'] === '', 'filtro invalido vira o padrao');
$ok(EnviosMensagens::telefone('5585999991234') === '(85) 9****-1234' && EnviosMensagens::telefone('5585999991234', true) === '(85) 99999-1234' && EnviosMensagens::telefone(null) === 'Número não guardado', 'telefone escondido e aberto');
$ok(EnviosMensagens::valor(0.035) === 'R$ 0,035' && EnviosMensagens::valor(0.3) === 'R$ 0,30', 'centavos');

// Limpeza: 90 dias sem telefone, 13 meses sem a linha.
$db->exec("UPDATE mensagens_envios SET criado_em = NOW() - INTERVAL 91 DAY WHERE canal = 'sms'");
$db->exec("UPDATE mensagens_envios SET criado_em = NOW() - INTERVAL 14 MONTH WHERE canal = 'qr'");
$repo->limpar();
$ok($db->query("SELECT COUNT(*) FROM mensagens_envios WHERE canal = 'sms' AND destino IS NULL")->fetchColumn() == 1 && $db->query("SELECT COUNT(*) FROM mensagens_envios WHERE canal = 'qr'")->fetchColumn() == 0 && $db->query('SELECT COUNT(*) FROM mensagens_envios WHERE destino IS NOT NULL')->fetchColumn() > 0, 'limpeza');

// Custo da Meta: substitui a estimativa nos dias fechados; o da loja fica separado.
(new MetaOtpRepository($db))->salvar(['ativo' => true, 'phone_id' => '44403333', 'token' => 'token-da-plataforma-ci', 'modelo' => 'codigo_acesso']);
(new MetaWebhookRepository($db))->salvar(['waba_id' => '66604444', 'app_secret' => str_repeat('a', 32), 'verify_token' => str_repeat('b', 64)]);
$falso = new class extends ClienteHttp {
    /** @var list<string> */
    public array $urls = [];
    public array $respostas = [];
    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->urls[] = $url;
        preg_match('~/v[0-9.]+/([0-9]+)\?~', $url, $m);
        [$codigo, $d] = $this->respostas[$m[1]] ?? [500, []];
        return new RespostaHttp($codigo, (string) json_encode($d));
    }
};
$ponto = static fn (string $dia, string $cat, string $tipo, int $v, float $c, string $num): array => ['start' => strtotime($dia . ' 05:00:00'), 'end' => strtotime($dia . ' 05:00:00') + 86400, 'phone_number' => $num, 'pricing_category' => $cat, 'pricing_type' => $tipo, 'volume' => $v, 'cost' => $c];
$resposta = static fn (string $moeda, array $p): array => [200, ['currency' => $moeda, 'pricing_analytics' => ['data' => [['data_points' => $p]]]]];
// Dia fechado e dia novo no mesmo mes: usa um mes passado inteiro quando hoje e dia 1 a 4.
$fechado = date('Y-m-d', time() - 4 * 86400);
$mes = substr($fechado, 0, 7);
$novo = date('Y-m-d');
$ins = $db->prepare("INSERT INTO api_uso (dia, api, recurso, loja, chamadas) VALUES (?, 'meta', 'codigo', 0, ?)");
$ins->execute([$fechado, 10]);
$ins->execute([$novo, 2]);
$falso->respostas = ['66604444' => $resposta('USD', [$ponto($fechado, 'AUTHENTICATION', 'REGULAR', 9, 0.0612, '558533334444'), $ponto($novo, 'AUTHENTICATION', 'REGULAR', 1, 0.0068, '558533334444')]),
    '77702222' => $resposta('BRL', [$ponto($fechado, 'SERVICE', 'REGULAR', 3, 0.105, '5585988880001'), $ponto($fechado, 'SERVICE', 'FREE_CUSTOMER_SERVICE', 7, 0, '5585988880001'), $ponto($fechado, 'MARKETING', 'REGULAR', 100, 30, '5585977770000')])];
$cm = new CustosMeta($db, new MetaCustosApi($falso));
$ok($cm->sincronizar() === 2 && $cm->sincronizar() === 0, 'duas contas; so volta depois do intervalo');
$ok(str_contains($falso->urls[0], 'granularity(DAILY)') && !str_contains(implode('', $falso->urls), 'token'), 'chave nunca vai no endereco');
$r = (new CustosApi($db))->resumo($mes);
$noMes = substr($novo, 0, 7) === $mes ? 2 * 0.035 : 0.0;
$ok($perto($r['apis']['meta']['custo'], 0.0612 * 5.6568 + $noMes), 'dia fechado: valor da Meta em reais; dia novo: estimativa (' . $r['apis']['meta']['custo'] . ')');
$ok($r['apis']['meta']['chamadas'] === 10 + ($noMes > 0 ? 2 : 0) && $r['meta']['ate'] === date('Y-m-d', time() - 2 * 86400), 'chamadas continuam contadas');
$ok($r['meta']['lojas'] === [$loja => ['custo' => 0.105, 'volume' => 10, 'gratis' => 7]] && !isset($r['lojas'][$loja]), 'conta da loja separada e sem o numero que nao e dela');
$ok($perto(array_sum($r['dias']), $r['variavel']) && $perto(array_sum(array_column($r['lojas'], 'custo')), $r['variavel']), 'dias e lojas somam o total');
$contas = array_merge(...array_map(static fn (array $i): array => CustosApi::conta($i, (new CustosApi($db))->precos($mes)), array_values($r['itens'])));
$ok($perto(array_sum(array_column($contas, 'custo')), $r['variavel']), 'a conta aberta soma o total');

// Falha: mostra o motivo e mantem o que ja tinha.
$falso->respostas['66604444'] = [400, ['error' => ['code' => 200]]];
$cm->sincronizar(5, true);
$ok(str_contains((string) $cm->situacao()[0]['erro'], 'whatsapp_business_management') && $perto((new CustosApi($db))->resumo($mes)['apis']['meta']['custo'], $r['apis']['meta']['custo']), 'sem permissao: explica e nao perde os valores');
try {
    MetaCustosApi::ler(['currency' => 'BRL', 'pricing_analytics' => ['data' => [['data_points' => [['start' => 1, 'volume' => 3]]]]]]);
    $ok(false, 'sem custo deveria falhar');
} catch (IntegracaoErro) {
}
// Toda API tem uma finalidade e um porque.
$comFinalidade = array_merge(...array_column(CustosApi::FINALIDADES, 2));
sort($comFinalidade);
$todas = array_keys(CustosApi::APIS);
sort($todas);
$ok($comFinalidade === $todas && array_diff($todas, array_keys(CustosApi::PORQUES)) === [], 'toda API tem finalidade e explicacao');

$limpar();
$db->exec("DELETE FROM configuracoes WHERE chave IN ('meta_otp_global', 'meta_otp_webhook')");
foreach ($salvos as $k => $v) {
    $db->prepare("INSERT INTO configuracoes (chave, valor, tipo) VALUES (?, ?, 'texto') ON DUPLICATE KEY UPDATE valor = VALUES(valor)")->execute([$k, $v]);
}
echo $falhas === 0 ? "OK: envios e custos da Meta.\n" : '';
exit($falhas === 0 ? 0 : 1);
