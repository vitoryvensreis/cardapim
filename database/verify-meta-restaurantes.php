<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--verify') { exit(2); }
require dirname(__DIR__) . '/bootstrap/app.php';
$db = \Cardapim\Core\Database::connect();
foreach (['meta_restaurantes'=>['id_restaurante','waba_id','phone_id','numero','credenciais','registrado','inscrito','coexistencia','token_em','expira_em','verificado_em','alerta'], 'meta_restaurante_envios'=>['id','id_restaurante','phone_id','message_hash','situacao','criado_em'], 'meta_janelas'=>['id_restaurante','contato','ultima_em'],
    'bot_conversas'=>['canal'], 'whatsapp_saudacao_diaria'=>['canal'], 'restaurante_bot'=>['canais'], 'restaurante_avisos_whatsapp'=>['canal'], 'restaurantes'=>['whatsapp_oficial']] as $table=>$esperado) {
    $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $q->execute([$table]);
    if (array_diff($esperado,$q->fetchAll(PDO::FETCH_COLUMN))) { throw new RuntimeException('Schema Meta incompleto.'); }
}
echo "Schema Meta restaurantes confirmado.\n";
