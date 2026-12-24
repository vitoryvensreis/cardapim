<?php

declare(strict_types=1);

// Bot do WhatsApp com MySQL, IA, Asaas e WhatsApp falsos: monta todo tipo de produto e fecha com Pix (QR Code e copia e cola).
// Uso: CI=true php tests/integration/bot-produtos-pix.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Catalog\MeioAMeio;
use Cardapim\Modules\Integracoes\AsaasApi;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaOficialApi;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Repositories\Estoque\ComplementoRepository;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\PerfilRepository;
use Cardapim\Repositories\Plataforma\ExclusaoRestauranteRepository;
use Cardapim\Services\Pedidos\CancelarPedido;
use Cardapim\Services\Pedidos\LinhasSacola;
use Cardapim\Services\Pedidos\PixPedido;
use Cardapim\Services\WhatsApp\BotAtendente;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RespostaHttp;

$db = Database::connect();
if (getenv('CI') !== 'true' || $db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    fwrite(STDERR, "Somente no banco de CI.\n");
    exit(1);
}
putenv('APP_URL=https://cardapim.test');
$falhas = 0;
$ok = static function (bool $c, string $nome) use (&$falhas): void {
    if (!$c) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

/** Asaas em memoria, com a imagem do QR Code. */
final class AsaasPix extends ClienteHttp
{
    /** @var array<string,array<string,mixed>> */
    public array $cobrancas = [];
    public string $cpf = '';
    public bool $semImagem = false;

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $r = static fn (array $d, int $s = 200): RespostaHttp => new RespostaHttp($s, (string) json_encode($d));
        $caminho = (string) preg_replace('~^.*/v3~', '', $url);
        if (str_starts_with($caminho, '/customers')) {
            $this->cpf = (string) ($corpo['cpfCnpj'] ?? $this->cpf);
            return $r(['id' => 'cus_bot', 'data' => []]);
        }
        if ($metodo === 'POST') {
            $id = 'pay_bot_' . (count($this->cobrancas) + 1);
            return $r($this->cobrancas[$id] = ['id' => $id, 'status' => 'PENDING'] + $corpo);
        }
        preg_match('~/payments/(\w+)(/pixQrCode)?~', $caminho, $m);
        if (!isset($this->cobrancas[$m[1] ?? ''])) {
            return $r(['errors' => []], 404);
        }
        if (isset($m[2])) {
            $qr = imagecreate(50, 50);
            imagecolorallocate($qr, 255, 255, 255);
            imagefilledrectangle($qr, 10, 10, 30, 30, (int) imagecolorallocate($qr, 0, 0, 0));
            ob_start();
            imagepng($qr);
            $png = base64_encode((string) ob_get_clean());
            return $r(['encodedImage' => $this->semImagem ? '' : $png, 'payload' => '00020126PIX' . $m[1] . '6304ABCD']);
        }
        return $r($this->cobrancas[$m[1]]);
    }
}

/** IA de roteiro: cada rodada devolve o proximo passo e guarda o que recebeu. */
final class IaPassos extends IaConversa
{
    /** @var list<list<array<string,mixed>>> */
    public array $recebido = [];

    /** @param list<mixed> $passos */
    public function __construct(private array $passos)
    {
        parent::__construct([]);
    }

    public function provedores(): array
    {
        return ['gemini'];
    }

    public function rodada(string $provedor, array $mensagens, array $ferramentas = []): array
    {
        $this->recebido[] = $mensagens;
        $p = array_shift($this->passos) ?? throw new IntegracaoErro('fim do roteiro');
        return ['texto' => is_string($p) ? $p : '', 'pedidos' => is_array($p) ? [['id' => 'c', 'nome' => $p[0], 'dados' => $p[1] ?? []]] : [], 'mensagem' => ['role' => 'assistant', 'content' => ''], 'modelo' => 'teste', 'entrada' => 1, 'saida' => 1];
    }
}

final class WahaGravador extends WahaApi
{
    /** @var list<array{0:string,1:string,2?:string}> */
    public array $enviadas = [];
    public bool $imagemFalha = false;

    public function visto(string $sessao, string $chat, array $ids): void
    {
    }

    public function digitando(string $sessao, string $chat, bool $ligar): void
    {
    }

    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        $this->enviadas[] = ['texto', $mensagem];
    }

    public function enviarImagem(string $sessao, string $token, string $telefone, string $imagem, string $legenda): void
    {
        if ($this->imagemFalha) {
            throw new IntegracaoErro('sem imagem');
        }
        $this->enviadas[] = ['imagem', $legenda, $imagem];
    }
}

/* ---------- Loja de teste com todo tipo de produto ---------- */
$apagar = static function () use ($db): void {
    $id = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'ci-bot-produtos'")->fetchColumn();
    if ($id > 0) {
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (ExclusaoRestauranteRepository::TABELAS as $t) {
            $db->exec("DELETE FROM `$t` WHERE id_restaurante = $id");
        }
        $db->exec("DELETE FROM restaurantes WHERE id = $id");
        $db->exec("DELETE FROM clientes WHERE whatsapp = '85973310077'");
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
    foreach (glob(dirname(__DIR__, 2) . '/storage/cache/rate-limit/*') ?: [] as $arquivo) {
        is_file($arquivo) && @unlink($arquivo);
    }
};
$apagar();
$plano = (int) $db->query('SELECT id FROM planos ORDER BY id LIMIT 1')->fetchColumn();
$db->prepare("INSERT INTO restaurantes (nome, slug, plano_id, status_rest, sempre_aberto, cidade, estado) VALUES ('CI Bot Produtos', 'ci-bot-produtos', ?, 'ativo', 1, 'Fortaleza', 'CE')")->execute([$plano]);
$loja = (int) $db->lastInsertId();
$db->exec("INSERT INTO restaurante_entrega_pagamento (id_restaurante) VALUES ($loja)");
$db->exec("UPDATE restaurante_entrega_pagamento SET aceita_entrega = 1, aceita_retirada = 1, pag_dinheiro = 1, pag_pix_online = 1 WHERE id_restaurante = $loja");
$repo = new IntegracaoRepository($db);
$repo->salvar($loja, 'asaas', ['status' => 'conectado', 'ambiente' => 'sandbox', 'credenciais' => ['chave' => 'ci'], 'dados' => []]);
$repo->salvar($loja, 'whatsapp', ['status' => 'conectado', 'credenciais' => ['token' => 'tok'], 'dados' => ['sessao' => 'deliveryzim_r' . $loja . '_a1b2c3d4', 'provedor' => 'waha']]);
$cat = static function (string $nome) use ($db, $loja): int {
    $db->prepare('INSERT INTO categorias (id_restaurante, nome) VALUES (?, ?)')->execute([$loja, $nome]);
    return (int) $db->lastInsertId();
};
$pizzas = $cat('Pizzas');
$outros = $cat('Outros');
$produto = static function (string $nome, string $preco, int $categoria, string $unidade = 'un') use ($db, $loja): int {
    $db->prepare('INSERT INTO produtos (id_restaurante, id_categoria, nome, preco, unidade_venda, controla_estoque, disponivel) VALUES (?, ?, ?, ?, ?, 0, 1)')->execute([$loja, $categoria, $nome, $preco, $unidade]);
    return (int) $db->lastInsertId();
};
$compl = new ComplementoRepository($db);
$grupo = static function (string $nome, int $min, int $max, array $opcoes, bool $repetir = false) use ($compl, $db, $loja): array {
    $g = $compl->criarGrupo($loja, $nome, $min, $max, 1);
    $db->exec('UPDATE complemento_grupos SET repetir = ' . (int) $repetir . " WHERE id = $g");
    $ids = [];
    foreach ($opcoes as $n => $preco) {
        $ids[$n] = $compl->criarOpcao($loja, $g, ['nome' => $n, 'descricao' => null, 'preco' => $preco, 'codigo' => null, 'imagem_path' => null, 'disponivel' => 1, 'ordem' => 0]);
    }
    return [$g, $ids];
};
$coca = $produto('Coca-Cola lata', '6.00', $outros);
$burger = $produto('X-Burger', '20.00', $outros);
$calabresa = $produto('Pizza Calabresa', '40.00', $pizzas);
$mussarela = $produto('Pizza Mussarela', '30.00', $pizzas);
$frango = $produto('Pizza Frango com Catupiry', '50.00', $pizzas);
for ($i = 1; $i <= 12; $i++) { // muitas pizzas parecidas: o Meio a Meio nao pode sumir da busca
    $produto('Pizza Calabresa Especial ' . $i, '45.00', $pizzas);
}
[$gBorda, $borda] = $grupo('Borda', 1, 1, ['Sem borda' => '0.00', 'Borda de catupiry' => '8.00']);
[$gExtra, $extra] = $grupo('Adicionais', 0, 4, ['Bacon' => '4.00', 'Ovo' => '2.00'], true);
[$gTam, $tam] = $grupo('Tamanho', 1, 1, ['Média' => '0.00', 'Grande' => '10.00']);
$compl->salvarGruposDoProduto($loja, $burger, [$gExtra]);
$compl->salvarGruposDoProduto($loja, $calabresa, [$gTam, $gBorda]);
$meio = [];
foreach (['fracionado' => 'Pizza Meio a Meio', 'maior' => 'Pizza Gigante 2 Sabores', 'personalizado' => 'Pizza Promo 2 Sabores'] as $regra => $nome) {
    $id = $meio[$regra] = $produto($nome, '35.00', $pizzas);
    $db->prepare('INSERT INTO produto_meio_a_meio (id_produto, id_restaurante, minimo, maximo, regra) VALUES (?, ?, 1, 2, ?)')->execute([$id, $loja, $regra]);
    foreach ([$calabresa, $mussarela, $frango] as $s) {
        $db->prepare('INSERT INTO produto_meio_sabores (id_produto, id_sabor, id_restaurante) VALUES (?, ?, ?)')->execute([$id, $s, $loja]);
    }
}
$compl->salvarGruposDoProduto($loja, $meio['fracionado'], [$gBorda]);
$combo = $produto('Combo Casal', '55.00', $outros);
[$gBebida, $bebida] = $grupo('Bebida do combo', 0, 2, ['Coca do combo' => '0.00', 'Suco do combo' => '3.00']);
$compl->salvarGruposDoProduto($loja, $combo, [$gBebida]);
$db->exec("INSERT INTO combos (id_produto, id_restaurante, maximo) VALUES ($combo, $loja, NULL)");
$db->exec("INSERT INTO combo_itens (id_combo, id_produto, id_restaurante, quantidade) VALUES ($combo, $burger, $loja, 2)");
$db->exec("INSERT INTO combo_grupos (id_combo, id_grupo, id_restaurante, minimo, maximo) VALUES ($combo, $gBebida, $loja, 2, 2)");
$picanha = $produto('Picanha', '100.00', $outros, 'kg');
$db->exec("INSERT INTO produto_porcoes (id_restaurante, id_produto, quantidade, ordem) VALUES ($loja, $picanha, 0.500, 0), ($loja, $picanha, 1.000, 1)");

$perfil = (new PerfilRepository($db))->buscar($loja);
$cfg = BotWhatsApp::config($db, $loja);
$fone = '5585973310077';
$bot = new BotAtendente($db, $perfil, $cfg, $fone, new IaPassos([]));
$busca = static fn (string $t): array => $bot->executar('buscar_produtos', ['termo' => $t]);
$achar = static fn (array $r, int $id): ?array => array_values(array_filter($r['encontrados'] ?? [], static fn (array $p): bool => $p['id'] === $id))[0] ?? null;
$sacola = static fn (array $itens): array => $bot->executar('alterar_sacola', ['itens' => $itens]);
$linha = static fn (int $id, array $escolhas = [], int $qtd = 1, array $mais = []): array => $mais + ['produto_id' => $id, 'quantidade' => $qtd,
    'escolhas' => array_map(static fn (int $o, int $q): array => ['id' => $o, 'quantidade' => $q], array_keys($escolhas), $escolhas)];
$sabor = static fn (int $id): int => MeioAMeio::OFFSET + $id;

/* ---------- Produtos ---------- */
$ok($sacola([$linha($coca, [], 3)])['total_dos_itens'] === 'R$ 18,00', 'produto simples');
$r = $sacola([$linha($burger, [$extra['Bacon'] => 2, $extra['Ovo'] => 1], 1, ['observacao' => 'sem cebola'])]);
$ok($r['total_dos_itens'] === 'R$ 30,00' && $r['sacola'][0]['observacao'] === 'sem cebola', 'adicional com quantidade e observacao');
$ok(($achar($busca('x-burger'), $burger)['escolhas'][0]['pode_repetir'] ?? false) === true, 'bot sabe que pode repetir o adicional');
$ok(str_contains($sacola([$linha($burger, [$extra['Bacon'] => 5])])['erro'] ?? '', 'máximo 4'), 'adicional acima do maximo recusado');
$ok(str_contains($sacola([$linha($calabresa, [$tam['Grande'] => 1])])['erro'] ?? '', 'Borda'), 'escolha obrigatoria que falta e cobrada');
$ok($sacola([$linha($calabresa, [$tam['Grande'] => 1, $borda['Borda de catupiry'] => 1])])['total_dos_itens'] === 'R$ 58,00', 'tamanho e borda');

$r = $busca('meia calabresa meia mussarela');
$ok(in_array($r['encontrados'][0]['id'], $meio, true) && $achar($r, $meio['fracionado']) !== null, 'pedido de meia pizza acha o Meio a Meio primeiro');
$ok(str_contains($achar($r, $meio['fracionado'])['meio_a_meio'], 'média') && str_contains($achar($r, $meio['maior'])['meio_a_meio'], 'mais caro'), 'bot sabe a regra de preco');
$ok($sacola([$linha($meio['fracionado'], [$sabor($calabresa) => 1, $sabor($mussarela) => 1, $borda['Borda de catupiry'] => 1])])['total_dos_itens'] === 'R$ 43,00', 'meio a meio pela media, com borda');
$ok(str_contains($sacola([$linha($meio['fracionado'], [$sabor($calabresa) => 1, $sabor($mussarela) => 1])])['erro'] ?? '', 'Borda'), 'meio a meio tambem cobra a borda');
$ok(isset($sacola([$linha($meio['fracionado'], [$sabor($calabresa) => 1, $sabor($mussarela) => 1, $sabor($frango) => 1, $borda['Sem borda'] => 1])])['erro']), 'sabores demais recusados');
$ok($sacola([$linha($meio['maior'], [$sabor($mussarela) => 1, $sabor($frango) => 1])])['total_dos_itens'] === 'R$ 50,00', 'meio a meio pelo sabor mais caro');
$ok($sacola([$linha($meio['personalizado'], [$sabor($calabresa) => 1, $sabor($frango) => 1])])['total_dos_itens'] === 'R$ 35,00', 'meio a meio com preco proprio');
$ok($sacola([$linha($meio['maior'], [$sabor($frango) => 1])])['total_dos_itens'] === 'R$ 50,00', 'um sabor so no meio a meio');

$c = $achar($busca('combo casal'), $combo);
$ok($c !== null && str_contains((string) json_encode($c['combo_inclui'], JSON_UNESCAPED_UNICODE), 'X-Burger') && $c['escolhas'][0]['minimo'] === 2, 'combo mostra o que inclui e o que escolher');
$ok(isset($sacola([$linha($combo, [$bebida['Coca do combo'] => 1])])['erro']), 'combo incompleto recusado');
$ok($sacola([$linha($combo, [$bebida['Coca do combo'] => 1, $bebida['Suco do combo'] => 1])])['total_dos_itens'] === 'R$ 58,00', 'combo com adicional');
$ok($sacola([$linha($combo, [$bebida['Coca do combo'] => 2])])['total_dos_itens'] === 'R$ 55,00', 'combo com a mesma bebida duas vezes');

$p = $achar($busca('picanha'), $picanha);
$ok(count($p['porcoes'] ?? []) === 2 && $sacola([$linha($picanha, [], 2, ['porcao' => $p['porcoes'][0]['porcao']])])['total_dos_itens'] === 'R$ 100,00', 'produto por peso');
$ok(isset($sacola([$linha($picanha, [], 1, ['porcao' => 700])])['erro']), 'peso que a loja nao vende recusado');

$tudo = [$linha($coca, [], 2), $linha($calabresa, [$tam['Média'] => 1, $borda['Sem borda'] => 1]), $linha($calabresa, [$tam['Grande'] => 1, $borda['Borda de catupiry'] => 1]),
    $linha($meio['fracionado'], [$sabor($calabresa) => 1, $sabor($mussarela) => 1, $borda['Sem borda'] => 1]), $linha($combo, [$bebida['Suco do combo'] => 2]), $linha($picanha, [], 1, ['porcao' => 500]), $linha($burger, [$extra['Ovo'] => 1], 1, ['observacao' => 'bem passado'])];
$total = 12 + 40 + 58 + 35 + 61 + 50 + 22;
$r = $sacola($tudo);
$ok($r['total_dos_itens'] === 'R$ ' . number_format($total, 2, ',', '.') && count($r['sacola']) === 7, 'sacola com todos os tipos juntos');
$reenviar = array_map(static fn (array $l): array => $l + ['escolhas' => []], $r['sacola']);
$ok(($sacola($reenviar)['total_dos_itens'] ?? '') === $r['total_dos_itens'], 'a sacola que o bot recebe volta igual');

/* Opcoes demais: a que o cliente pediu aparece mesmo assim */
$muitas = [];
for ($i = 1; $i <= 50; $i++) {
    $muitas['Opção ' . $i] = '0.00';
}
[$gMuitas] = $grupo('Molhos', 0, 1, $muitas + ['Zatar da casa' => '0.00']);
$compl->salvarGruposDoProduto($loja, $coca, [$gMuitas]);
$g = $achar((new BotAtendente($db, $perfil, $cfg, $fone, new IaPassos([])))->executar('buscar_produtos', ['termo' => 'coca com zatar']), $coca)['escolhas'][0];
$ok(count($g['opcoes']) === 40 && $g['opcoes'][0]['nome'] === 'Zatar da casa' && isset($g['mais_opcoes']), 'opcao pedida vem primeiro');
$compl->salvarGruposDoProduto($loja, $coca, []);
$db->exec("DELETE FROM produto_meio_sabores WHERE id_restaurante = $loja AND id_produto = {$meio['personalizado']}");

/* ---------- Pix na conversa ---------- */
$http = new AsaasPix();
$pix = new PixPedido($db, new AsaasApi($http));
$w = new WahaGravador();
BotWhatsApp::salvar($db, $loja, ['liberado' => 1, 'ativo' => 1, 'espera_max' => 0]);
$n = 0;
$falar = static function (string $texto, array $passos = []) use ($db, $loja, $fone, $w, $pix, &$n): IaPassos {
    $n++;
    $w->enviadas = [];
    BotWhatsApp::receber($db, $loja, ['id' => "false_$fone@c.us_P$n", 'from' => "$fone@c.us", 'fromMe' => false, 'timestamp' => time(), 'body' => $texto, 'hasMedia' => false]);
    $db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE id_restaurante = $loja AND processar_em IS NOT NULL");
    $ia = new IaPassos($passos);
    foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
        BotWhatsApp::processarFila($db, $s, $ia, $w, $pix);
    }
    return $ia;
};
$pedidos = static fn (): array => $db->query("SELECT * FROM pedidos WHERE id_restaurante = $loja ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$texto = static fn (int $i = 0): string => (string) ($w->enviadas[$i][1] ?? '');
$fechar = ['fechar_pedido', ['tipo' => 'retirada', 'forma_pagamento' => 'pix', 'nome' => 'Rita CI']];

$falar('quero isso tudo, pago no pix', [['alterar_sacola', ['itens' => $tudo]], $fechar]);
$ok(str_contains($texto(), 'Resumo do pedido') && str_contains($texto(), '1/2 Pizza Calabresa') && str_contains($texto(), 'Rita CI'), 'resumo com meio a meio e Pix');
$falar('pode confirmar');
$ok($texto() === BotAtendente::PEDIR_CPF && $pedidos() === [], 'cliente novo: pede o CPF antes de criar');
$ia = $falar('pra que o cpf?', ['O banco exige para gerar o Pix.']);
$ok($texto() === 'O banco exige para gerar o Pix.' && str_contains($ia->recebido[0][0]['content'], 'falta só o CPF'), 'duvida no meio vai para a IA, que sabe o que falta');
$falar('123.456.789-00');
$ok(str_contains($texto(), 'não confere') && $pedidos() === [], 'CPF errado e recusado');
$falar('529.982.247-25');
$p = $pedidos()[0] ?? [];
$ok(($p['status'] ?? '') === 'aguardando_pagamento' && $p['origem'] === 'whatsapp' && (float) $p['total'] === (float) $total && $http->cpf === '52998224725', 'pedido criado esperando o Pix');
$ok(array_column($w->enviadas, 0) === ['texto', 'imagem', 'texto'] && str_contains($texto(), 'Pix Copia e Cola') && str_contains($texto(), 'anotado, Rita'), 'explicacao, QR Code e codigo, nesta ordem');
$ok($texto(2) === '00020126PIXpay_bot_16304ABCD', 'codigo sozinho na mensagem, facil de copiar');
$tam2 = getimagesizefromstring($w->enviadas[1][2] ?? '') ?: [0, 0, 0];
$ok($tam2[0] >= 640 && $tam2[2] === IMAGETYPE_JPEG, 'QR Code grande e com borda');
$ok((int) $db->query("SELECT COUNT(*) FROM bot_mensagens WHERE id_restaurante = $loja AND texto LIKE '%982%'")->fetchColumn() === 0 && $db->query("SELECT fechamento FROM bot_conversas WHERE id_restaurante = $loja")->fetchColumn() === null, 'CPF nao fica guardado na conversa');
$itens = $db->query("SELECT nome, complementos_texto FROM pedido_itens WHERE id_restaurante = $loja ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$ok(str_contains((string) json_encode($itens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Sabores: 1/2 Pizza Calabresa, 1/2 Pizza Mussarela') && str_contains((string) json_encode($itens, JSON_UNESCAPED_UNICODE), 'Combo: Combo Casal'), 'cozinha recebe sabores e combo certos');
$falar('perdi o codigo', [['reenviar_pix', []]]);
$ok(count($w->enviadas) === 3 && str_contains($texto(), 'de novo') && $texto(2) === '00020126PIXpay_bot_16304ABCD' && count($pedidos()) === 1, 'manda o Pix de novo sem criar outro pedido');
$pix->confirmar($loja, (string) $p['pix_cobranca_id'], (string) $p['total'], 'webhook');
$aviso = (string) $db->query("SELECT mensagem FROM pedido_avisos WHERE id_restaurante = $loja AND evento = 'recebido'")->fetchColumn();
$ok($pedidos()[0]['status'] === 'recebido' && str_contains($aviso, 'Pagamento confirmado'), 'Pix pago: pedido entra na loja e o cliente e avisado');
$falar('manda o pix', [['reenviar_pix', []], 'Seu Pix já foi pago.']);
$ok(count($w->enviadas) === 1, 'pago: nao manda codigo de novo');

/* Segundo pedido: o CPF do cadastro ja serve; sem imagem o codigo resolve */
$http->semImagem = true;
$falar('mais uma coca no pix', [['alterar_sacola', ['itens' => [$linha($coca)]]], $fechar]);
$falar('sim');
$ok(count($pedidos()) === 2 && array_column($w->enviadas, 0) === ['texto', 'texto'], 'segundo pedido nao pede CPF; sem imagem, manda o codigo');
$http->semImagem = false;
$w->imagemFalha = true;
$falar('manda de novo', [['reenviar_pix', []]]);
$ok(array_column($w->enviadas, 0) === ['texto', 'texto'], 'imagem que falha nao impede o codigo');
$db->exec("UPDATE pedidos SET pix_expira_em = '2020-01-01' WHERE id = " . (int) $pedidos()[1]['id']);
$falar('cade o pix', [['reenviar_pix', []], 'O Pix venceu.']);
$ok($texto() === 'O Pix venceu.', 'Pix vencido nao e reenviado');

(new CancelarPedido($db))->cancelar($loja, (int) $pedidos()[1]['id'], 'Pix não foi pago em 60 minutos.', null, null, true);
$ok(str_contains((string) $db->query("SELECT mensagem FROM pedido_avisos WHERE id_restaurante = $loja AND evento = 'cancelado'")->fetchColumn(), 'Pix não foi pago'), 'Pix nao pago: o cliente e avisado do cancelamento');

/* WhatsApp oficial: sobe a imagem e manda pelo codigo dela */
$meta = new class extends ClienteHttp {
    /** @var list<array{0:string,1:array<string,string>,2:mixed}> */
    public array $chamadas = [];

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->chamadas[] = [$url, $cabecalhos, $corpo];
        return new RespostaHttp(200, str_ends_with($url, '/media') ? '{"id":"987"}' : '{"messages":[{"id":"wamid.x"}]}');
    }
};
(new MetaOficialApi('123456789012345', 't', $meta))->enviarImagem('s', 't', $fone, "\xFF\xD8imagem", 'QR');
$ok(str_contains($meta->chamadas[0][1]['Content-Type'], 'multipart/form-data') && str_contains((string) $meta->chamadas[0][2], "\xFF\xD8imagem") && $meta->chamadas[1][2]['image'] === ['id' => '987', 'caption' => 'QR'], 'imagem pelo WhatsApp oficial');

putenv('WAHA_URL=http://waha.test');
putenv('WAHA_API_KEY=chave-de-teste');
(new WahaApi($meta))->enviarImagem('deliveryzim_r' . $loja . '_a1b2c3d4', 't', '123456789012345@lid', "\xFF\xD8imagem", 'QR');
$envio = end($meta->chamadas);
$ok(str_ends_with($envio[0], '/api/sendImage') && $envio[2]['file'] === ['mimetype' => 'image/jpeg', 'filename' => 'pix.jpg', 'data' => base64_encode("\xFF\xD8imagem")] && $envio[2]['caption'] === 'QR' && $envio[2]['chatId'] === '123456789012345@lid', 'imagem pelo WhatsApp por QR Code');

/* O link da sacola tambem leva tudo */
$ref = LinhasSacola::formato([['id' => $meio['fracionado'], 'quantidade' => 1, 'complementos' => [['id' => $sabor($calabresa), 'quantidade' => 1]]]], 5);
$ok(str_contains($bot->linkSacola($ref ?? []), '-c' . $sabor($calabresa) . '.1'), 'link com meio a meio');

$apagar();
if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s).\n");
    exit(1);
}
echo "Bot: produtos e Pix OK\n";
