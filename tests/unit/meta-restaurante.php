<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/bootstrap/app.php';
use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RespostaHttp;
final class HttpMetaLojaFake extends ClienteHttp {
    public array $chamadas=[];
    public function __construct(private array $respostas) { parent::__construct(1); }
    public function enviar(string $metodo,string $url,array $cabecalhos=[],array|string|null $corpo=null): RespostaHttp {
        $this->chamadas[]=compact('metodo','url','cabecalhos','corpo');
        return array_shift($this->respostas) ?? new RespostaHttp(400,'{}');
    }
}
function assertMetaLoja(bool $ok): void { if (!$ok) { throw new RuntimeException('Teste Meta loja falhou.'); } }
$h=new HttpMetaLojaFake([
    new RespostaHttp(200,'{"access_token":"aaaaaaaaaaaaaaaaaaaaaaa"}'),
    new RespostaHttp(200,'{"data":[{"id":"123456","display_phone_number":"+55 85 99999-0000"}]}'),
    new RespostaHttp(200,'{"data":[{"name":"pedido","status":"APPROVED","category":"UTILITY","language":"pt_BR","components":[{"type":"BODY","text":"Seu pedido está pronto."}]},{"name":"marketing","status":"APPROVED","category":"MARKETING","language":"pt_BR","components":[{"type":"BODY","text":"Oferta"}]}]}'),
    new RespostaHttp(200,'{"messages":[{"id":"wamid.ci"}]}'),
]);
$api=new MetaRestauranteApi($h);
$t=$api->trocar('123456',str_repeat('a',32),'codigo-ci-123');
assertMetaLoja($t===str_repeat('a',23));
assertMetaLoja($api->verificarConta('123457','123456',$t)==='+55 85 99999-0000');
assertMetaLoja(array_keys($api->modelos('123457',$t))===['pedido']);
assertMetaLoja($api->enviar('123456',$t,'85999990000','pedido',str_repeat('b',32))==='wamid.ci');
assertMetaLoja($h->chamadas[3]['corpo']['to']==='5585999990000' && $h->chamadas[3]['cabecalhos']['Authorization']==='Bearer '.$t);
try { $api->verificarConta('123457','https://x',$t); throw new RuntimeException('ID inválido permitido.'); } catch (IntegracaoErro) {}
echo "OK: Meta loja, troca, modelos e payload.\n";
