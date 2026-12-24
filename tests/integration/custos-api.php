<?php

declare(strict_types=1);

// Custos das APIs com MySQL: medicao, conta em reais, franquia, precos por mes, limites que param a API e avisos.
// Uso: CI=true MAIL_DRIVER=log php tests/integration/custos-api.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;
use Cardapim\Shared\Http\MedidorApi;
use Cardapim\Shared\Http\RespostaHttp;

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
$db->exec('DELETE FROM api_uso');
$db->exec('DELETE FROM api_precos');
$db->exec("DELETE FROM configuracoes WHERE chave IN ('api_custos', 'api_custos_avisos', 'influenciadores_tarifas', 'bot_ia_global')");
$loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
$adm = (int) $db->query("SELECT id FROM `user` WHERE cargo = 'adm_master' AND ativo = 1 ORDER BY id LIMIT 1")->fetchColumn();
$autor = new UsuarioLogado($adm, 'adm_master', 'Adm', 'CI', true, null, null, null, null);
$c = new CustosApi($db);
$mes = date('Y-m');

// Medicao: cada chamada vira numeros, sem conteudo.
MedidorApi::daLoja($loja);
$gemini = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
MedidorApi::registrar($gemini, ['model' => 'gemini-3.1-flash-lite', 'messages' => [['content' => 'segredo']]], $json(['usage' => ['prompt_tokens' => 1000000, 'completion_tokens' => 80000, 'total_tokens' => 1100000]]));
MedidorApi::registrar($gemini, ['model' => 'gemini-3.1-flash-lite'], $json([], 429));
MedidorApi::registrar($gemini, ['model' => 'gemini-3.1-flash-lite'], null);
$multipart = "--x\r\nContent-Disposition: form-data; name=\"model\"\r\n\r\nwhisper-large-v3\r\n--x--";
MedidorApi::registrar('https://api.groq.com/openai/v1/audio/transcriptions', $multipart, $json(['text' => 'oi', 'duration' => 3.2]));
MedidorApi::registrar('https://api.groq.com/openai/v1/audio/transcriptions', $multipart, $json(['text' => 'oi', 'duration' => 1790]));
MedidorApi::daLoja(0);
$meta = 'https://graph.facebook.com/v25.0/123/messages';
MedidorApi::registrar($meta, ['type' => 'template', 'template' => ['name' => 'codigo_acesso']], $json(['messages' => []]));
MedidorApi::registrar($meta, ['type' => 'template', 'template' => ['name' => 'deliveryzim_v1_aceito']], $json(['messages' => []]));
MedidorApi::registrar($meta, ['type' => 'text'], $json(['messages' => []]));
MedidorApi::registrar('https://servico-novo.exemplo.com/caminho?token=segredo', null, $json([]));
MedidorApi::gravar($db);
MedidorApi::gravar($db);
$ok((int) $db->query('SELECT SUM(chamadas) FROM api_uso')->fetchColumn() === 9, 'cada chamada contada uma vez so');
$ok(!str_contains((string) json_encode($db->query('SELECT * FROM api_uso')->fetchAll(PDO::FETCH_ASSOC)), 'segredo'), 'nenhum conteudo ou chave guardado');
$r = $c->resumo($mes);
$g = $r['itens']['gemini:gemini-3.1-flash-lite'];
$ok($g['chamadas'] === 3 && $g['erros'] === 2 && $g['entrada'] === 1000000 && $g['saida'] === 100000, 'tokens (com raciocinio) e erros');
$ok($perto($g['custo'], (0.25 + 0.15) * 5.6568), 'custo do Gemini em reais');
$ok($r['itens']['audio:whisper-large-v3']['segundos'] === 1800 && $perto($r['apis']['audio']['custo'], 0.0555 * 5.6568), 'audio: minimo de 10 s e preco por hora');
$ok($r['itens']['meta:codigo']['chamadas'] === 1 && $perto($r['apis']['meta']['custo'], 0.035), 'Meta: so o codigo e da plataforma');
$ok($r['apis']['outras']['chamadas'] === 1 && isset($r['itens']['outras:servico-novo.exemplo.com']), 'API nova aparece sozinha, sem o endereco completo');
$ok($perto($r['lojas'][$loja]['ia'], $r['apis']['gemini']['custo'] + $r['apis']['audio']['custo']) && $perto(array_sum(array_column($r['lojas'], 'custo')), $r['variavel']) && $perto(array_sum($r['dias']), $r['variavel']), 'lojas e dias somam o total');

// Uma chamada real pelo ClienteHttp e contada, inclusive quando falha.
try {
    (new ClienteHttp(1))->enviar('GET', 'http://127.0.0.1:9/ws');
} catch (ErroHttp) {
}
MedidorApi::gravar($db);
$ok((int) $db->query("SELECT erros FROM api_uso WHERE recurso = '127.0.0.1'")->fetchColumn() === 1, 'ClienteHttp conta a falha de conexao');

// Franquia do Google: 12.000 rotas, 10.000 gratis; divisao proporcional entre lojas.
$ins = $db->prepare("INSERT INTO api_uso (dia, api, recurso, loja, chamadas) VALUES (?, 'google_rotas', 'geral', ?, ?)");
$ins->execute([$mes . '-01', $loja, 9000]);
$ins->execute([$mes . '-01', 0, 3000]);
$r = $c->resumo($mes);
$ok($perto($r['apis']['google_rotas']['custo'], 2 * 5 * 5.6568) && $perto($r['lojas'][$loja]['apis']['google_rotas'], 1.5 * 5 * 5.6568), 'franquia gratis descontada e dividida');

// Precos: valem deste mes em diante e nao mudam o passado.
$passado = date('Y-m', (int) strtotime($mes . '-01 -1 month'));
$db->prepare("INSERT INTO api_uso (dia, api, recurso, chamadas, entrada) VALUES (?, 'groq', 'openai/gpt-oss-120b', 1, 1000000)")->execute([$passado . '-10']);
$antes = $c->resumo($passado)['variavel'];
$res = $c->salvarPrecos(['p' => ['cambio' => ['valor' => '6,00'], 'acrescimo' => ['valor' => '10'], 'google_rotas:geral' => ['valor' => '5', 'franquia' => '12.000'], 'fixo:waha' => ['valor' => '49,90'], 'invasor:x' => ['valor' => '9']]], $autor);
$r = $c->resumo($mes);
$ok($res->ok && $perto($r['apis']['gemini']['custo'], 0.4 * 6 * 1.1) && $perto($r['apis']['google_rotas']['custo'], 0.0) && $perto($r['fixo'], 49.9), 'cambio, impostos, franquia e custo fixo');
$ok($perto($antes, $c->resumo($passado)['variavel']) && $perto($antes, 0.33 * 5.6568), 'mes passado mantem os precos dele');
$ok((int) $db->query("SELECT COUNT(*) FROM api_precos WHERE item LIKE 'invasor%'")->fetchColumn() === 0, 'item desconhecido e ignorado');
$ok(!$c->salvarPrecos(['p' => ['cambio' => ['valor' => '0']]], $autor)->ok && !$c->salvarPrecos(['p' => ['meta:codigo' => ['valor' => '-1']]], $autor)->ok, 'dolar zero e valor negativo recusados');
$db->prepare("INSERT INTO api_uso (dia, api, recurso, chamadas, entrada) VALUES (?, 'gemini', 'gemini-novo', 1, 500)")->execute([$mes . '-01']);
$ok($c->resumo($mes)['sem_preco'] === ['gemini:gemini-novo'], 'modelo sem preco e avisado');

// Asaas: tarifa por pagamento recebido na conta da plataforma.
$db->prepare("INSERT INTO assinatura_faturas (id_restaurante, ambiente, asaas_id, valor, vencimento, status, forma, pago_em) VALUES (?, 'producao', 'pay_custo', 100, ?, 'paga', 'PIX', ?)")->execute([$loja, $mes . '-01', $mes . '-01 10:00:00']);
$c->salvarPrecos(['p' => ['asaas:pix' => ['valor' => '1,99', 'saida' => '1']]], $autor);
$ok($perto($c->resumo($mes)['apis']['asaas']['custo'], 2.99), 'Asaas: fixo mais percentual por pagamento');
$db->exec("DELETE FROM assinatura_faturas WHERE asaas_id = 'pay_custo'");

// Limites: so para a API marcada; o resto apenas avisa.
IaConversa::salvar($db, ['gemini' => ['chave' => 'k1', 'modelo' => ''], 'groq' => ['chave' => 'k2', 'modelo' => '']]);
$ligadas = ['gemini' => '1', 'groq' => '1', 'audio' => '1', 'google_rotas' => '1'];
$ok(CustosApi::liberada($db, 'gemini', $loja), 'sem limite: liberada');
$c->salvarLimites(['limite' => ['gemini' => '1,00', 'waha' => '1'], 'ligada' => $ligadas], $autor);
$ok(CustosApi::liberada($db, 'gemini', $loja), 'limite so com aviso nao para');
$c->salvarLimites(['limite' => ['gemini' => '1,00'], 'parar' => ['gemini' => '1', 'ifood' => '1'], 'ligada' => $ligadas], $autor);
$ok(!CustosApi::liberada($db, 'gemini') && CustosApi::liberada($db, 'groq'), 'limite atingido para so o Gemini');
$ok($c->config()['parar'] === ['gemini'], 'iFood nunca pode ser parado');
$ok(IaConversa::daPlataforma($db, $loja)->provedores() === ['groq'] && IaConversa::daPlataforma($db)->provedores() === ['gemini', 'groq'], 'bot troca para o Groq; teste do adm segue completo');
$c->salvarLimites(['ligada' => ['gemini' => '1']], $autor);
$ok(CustosApi::liberada($db, 'gemini', $loja) && !CustosApi::liberada($db, 'audio') && !CustosApi::liberada($db, 'google_rotas'), 'desligar vale na hora');
$ok(!$c->salvarLimites(['limite' => ['total' => 'abc'], 'ligada' => $ligadas], $autor)->ok, 'limite invalido recusado');

// Limite por loja: geral, proprio e sem limite.
$c->salvarLimites(['limite_loja' => '1,00', 'ligada' => $ligadas], $autor);
$ok(!CustosApi::liberada($db, 'gemini', $loja) && CustosApi::liberada($db, 'gemini', $loja + 999) && CustosApi::liberada($db, 'google_rotas', $loja), 'limite geral para so a loja que gastou, e so a IA');
$ok($c->salvarLimiteDaLoja($loja, '0', $autor)->ok && CustosApi::liberada($db, 'gemini', $loja), 'zero: esta loja sem limite');
$c->salvarLimiteDaLoja($loja, '500', $autor);
$ok(CustosApi::liberada($db, 'gemini', $loja), 'limite proprio maior');
$c->salvarLimiteDaLoja($loja, '', $autor);
$ok(!CustosApi::liberada($db, 'gemini', $loja) && !$c->salvarLimiteDaLoja(999999999, '1', $autor)->ok, 'em branco volta ao geral; loja inexistente recusada');

// Avisos: uma vez por limite; aumentar o limite permite avisar de novo.
$c->salvarLimites(['limite' => ['gemini' => '3,00'], 'ligada' => $ligadas], $autor);
$ok($c->avisar() === 1 && $c->avisar() === 0, 'aviso de 80% sai uma vez');
$c->salvarLimites(['limite' => ['gemini' => '2,00'], 'ligada' => $ligadas], $autor);
$ok($c->avisar() === 1, 'aviso de limite atingido');

// Sem a tabela (codigo novo antes da migration) tudo segue liberado: conferido por Esquema.
$db->exec('DELETE FROM api_uso');
$db->exec('DELETE FROM api_precos');
$db->exec("DELETE FROM configuracoes WHERE chave IN ('api_custos', 'api_custos_avisos', 'bot_ia_global')");
CustosApi::esquecer();
$ok(CustosApi::liberada($db, 'gemini', $loja) && $c->resumo($mes)['total'] === 0.0, 'mes vazio');
echo $falhas === 0 ? "OK: custos das APIs (medicao, precos, franquia, limites e avisos).\n" : '';
exit($falhas === 0 ? 0 : 1);
