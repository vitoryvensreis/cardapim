<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Modules\Integracoes\MetaWebhook;

function conferirMeta(bool $ok, string $descricao): void {
    if (!$ok) {
        fwrite(STDERR, "FALHOU: $descricao\n");
        exit(1);
    }
}
$token = str_repeat('a', 64);
$q = ['hub_mode' => 'subscribe', 'hub_verify_token' => $token, 'hub_challenge' => '12345'];
conferirMeta(MetaWebhook::desafio($q, $token) === '12345', 'challenge');
conferirMeta(MetaWebhook::desafio($q, 'outro') === null, 'token errado');
conferirMeta(MetaWebhook::desafio(array_replace($q, ['hub_challenge' => ['123']]), $token) === null, 'query malformada');
conferirMeta(MetaWebhook::desafio($q, '') === null, 'sem configuracao');
$raw = '{"object":"whatsapp_business_account"}';
$secret = str_repeat('b', 32);
$sig = 'sha256=' . hash_hmac('sha256', $raw, $secret);
conferirMeta(MetaWebhook::assinaturaValida($raw, $sig, $secret), 'assinatura valida');
conferirMeta(!MetaWebhook::assinaturaValida($raw . ' ', $sig, $secret), 'payload adulterado');
conferirMeta(!MetaWebhook::assinaturaValida($raw, '', $secret), 'sem assinatura');
conferirMeta(!MetaWebhook::assinaturaValida($raw, $sig, ''), 'sem segredo');
$id = str_repeat('c', 32);
$status = ['id' => 'wamid.teste', 'status' => 'delivered', 'recipient_id' => '5585999999999', 'biz_opaque_callback_data' => MetaWebhook::PREFIXO . $id];
$dados = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '12345', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '67890'], 'statuses' => [$status, array_replace($status, ['status' => 'unknown'])], 'messages' => [['text' => ['body' => 'privado']]]]]]]]];
conferirMeta(MetaWebhook::extrair($dados, '12345', '67890') === [['id' => $id, 'message_id' => 'wamid.teste', 'situacao' => 4]], 'extrai apenas status autorizado, sem telefone ou mensagem');
conferirMeta(MetaWebhook::extrair($dados, 'outra', '67890') === [], 'WABA diferente');
conferirMeta(MetaWebhook::extrair($dados, '12345', 'outro') === [], 'remetente diferente');
conferirMeta(MetaWebhook::extrair(['entry' => 'x'], '12345', '67890') === [], 'payload invalido');
echo "OK: Meta webhook, assinatura e filtros.\n";
