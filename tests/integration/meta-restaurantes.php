<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/bootstrap/app.php';
use Cardapim\Core\Database;
use Cardapim\Repositories\Gerencia\MetaRestauranteRepository;
use Cardapim\Shared\Seguranca\Cripto;
$db = Database::connect();
$r = new MetaRestauranteRepository($db);
$a=987654321; $b=987654322; $waba='9876543210'; $phone='9876543211';
$db->beginTransaction();
try {
    $r->vincular($a,$waba,$phone,'+55 85 99999-0000','token-ci');
    if (Cripto::decifrar($r->buscar($a)['credenciais']) !== 'token-ci' || $r->buscar($a)['credenciais'] === 'token-ci') { throw new RuntimeException('Criptografia.'); }
    try {
        $r->vincular($b,$waba,$phone,'outro','outro-token');
        throw new RuntimeException('Colisão não bloqueada.');
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') { throw $e; }
    }
    if ($r->buscar($b) !== null) { throw new RuntimeException('Vazamento entre lojas.'); }
    $id=$r->criarEnvio($a,$phone);
    $r->status($b,$phone,$id,'wamid.ci',5);
    if ((int)$r->recentes($a)[0]['situacao'] !== 0 || $r->recentes($b) !== []) { throw new RuntimeException('Status de outra loja.'); }
    $r->status($a,$phone,$id,'wamid.ci',4);
    $r->status($a,$phone,null,'wamid.ci',2);
    if ((int)$r->recentes($a)[0]['situacao'] !== 4) { throw new RuntimeException('Regressão de status.'); }
    $r->desconectar($a);
    if ($r->buscar($a)['credenciais'] !== null) { throw new RuntimeException('Credencial mantida.'); }
    echo "OK: isolamento Meta restaurantes.\n";
} finally { $db->rollBack(); }
