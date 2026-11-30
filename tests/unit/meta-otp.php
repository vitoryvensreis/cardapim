<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaOtpApi;
use Cardapim\Services\Cliente\MetaOtpPlataforma;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;
use Cardapim\Shared\Http\RespostaHttp;

final class HttpMetaFalso extends ClienteHttp
{
    public array $pedidos = [];

    public function __construct(private readonly ?RespostaHttp $resposta)
    {
        parent::__construct(1);
    }

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->pedidos[] = compact('metodo', 'url', 'cabecalhos', 'corpo');
        return $this->resposta ?? throw new ErroHttp('Falha de transporte');
    }
}

$falhas = 0;
$ok = static function (bool $condicao, string $nome) use (&$falhas): void {
    if (!$condicao) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};
$token = str_repeat('x', 40);
$phoneId = '1234567890';
$h = new HttpMetaFalso(new RespostaHttp(200, '{"messages":[{"id":"wamid.teste"}]}'));
$api = new MetaOtpApi($phoneId, $token, 'autenticao', $h);
$canal = new MetaOtpPlataforma($api);
$ok($canal->canal() === 'whatsapp' && $canal->disponivel(), 'contrato CanalCodigo');
$canal->enviarCodigo('85999990000', '012345');
$p = $h->pedidos[0];
$ok(count($h->pedidos) === 1, 'um envio');
$ok($p['metodo'] === 'POST' && $p['url'] === 'https://graph.facebook.com/v25.0/1234567890/messages', 'endpoint fixo');
$ok($p['cabecalhos']['Authorization'] === 'Bearer ' . $token, 'autenticacao');
$ok($p['corpo']['to'] === '5585999990000' && $p['corpo']['type'] === 'template', 'destino e tipo');
$t = $p['corpo']['template'];
$ok($t['name'] === 'autenticao' && $t['language']['code'] === 'pt_BR', 'template e idioma');
$ok($t['components'] === [
    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '012345']]],
    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => '012345']]],
], 'OTP identico no corpo e botao, preservando zero inicial');

foreach ([new RespostaHttp(401, '{"error":{"message":"segredo"}}'), new RespostaHttp(200, '{}'), new RespostaHttp(429, '{}'), null] as $resposta) {
    $h = new HttpMetaFalso($resposta);
    try {
        (new MetaOtpApi($phoneId, $token, 'autenticao', $h))->enviarCodigo('85999990000', '012345');
        $ok(false, 'falha deve gerar IntegracaoErro');
    } catch (IntegracaoErro $erro) {
        $ok(!str_contains($erro->getMessage(), 'segredo') && !str_contains($erro->getMessage(), $token)
            && !str_contains($erro->getMessage(), '012345'), 'erro sanitizado');
        $ok(count($h->pedidos) === 1, 'sem retry externo');
    }
}

$h = new HttpMetaFalso(null);
foreach ([['85', '123456'], ['85999990000', 'abc123']] as [$tel, $codigo]) {
    try {
        (new MetaOtpApi($phoneId, $token, 'autenticao', $h))->enviarCodigo($tel, $codigo);
        $ok(false, 'entrada invalida deve falhar');
    } catch (IntegracaoErro) {
        $ok($h->pedidos === [], 'sem chamada para entrada invalida');
    }
}
$ok(!MetaOtpApi::configuracaoValida('https://exemplo', $token, 'autenticao'), 'ID nao pode alterar endpoint');
$ok(!MetaOtpApi::configuracaoValida($phoneId, "abc\r\n" . $token, 'autenticao'), 'token sem quebra de linha');
$ok(!MetaOtpApi::configuracaoValida($phoneId, $token, 'Modelo invalido'), 'nome de modelo validado');

if ($falhas > 0) {
    exit(1);
}
echo "OK: Meta OTP, sem rede.\n";
