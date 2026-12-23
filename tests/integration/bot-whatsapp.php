<?php

declare(strict_types=1);

// Bot do WhatsApp com MySQL e IA falsa (nada sai para a internet). Uso: php tests/integration/bot-whatsapp.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Repositories\Gerencia\PerfilRepository;
use Cardapim\Services\WhatsApp\BotAtendente;
use Cardapim\Services\WhatsApp\BotWhatsApp;

putenv('APP_URL=https://cardapim.test');
$falhas = 0;
$ok = static function (bool $c, string $nome) use (&$falhas): void {
    if (!$c) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

/** IA de roteiro: cada rodada devolve o proximo passo (texto, lista de ferramentas ou erro) e guarda o que recebeu. */
final class IaRoteiro extends IaConversa
{
    public array $recebido = [];
    public function __construct(public array $passos, private readonly array $nomes = ['gemini'])
    {
        parent::__construct([]);
    }
    public function provedores(): array
    {
        return $this->nomes;
    }
    public function rodada(string $provedor, array $mensagens, array $ferramentas = []): array
    {
        $this->recebido[] = [$provedor, $mensagens];
        $p = array_shift($this->passos) ?? throw new IntegracaoErro('fim do roteiro');
        if ($p instanceof Closure) {
            $p = $p();
        }
        if ($p instanceof Throwable) {
            throw $p;
        }
        $pedidos = is_array($p) ? array_map(static fn (array $x, int $i): array => ['id' => 'c' . $i, 'nome' => $x[0], 'dados' => $x[1] ?? []], $p, array_keys($p)) : [];
        return ['texto' => is_string($p) ? $p : '', 'pedidos' => $pedidos, 'mensagem' => ['role' => 'assistant', 'content' => ''], 'modelo' => 'teste', 'entrada' => 100, 'saida' => 10];
    }
    public function ultimaFerramenta(): array
    {
        $m = end($this->recebido)[1];
        return json_decode((string) end($m)['content'], true) ?: [];
    }
}
final class WahaFalso extends WahaApi
{
    public array $enviadas = [];
    public ?string $pn = null;
    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        $this->enviadas[] = [$sessao, $telefone, $mensagem];
    }
    public function digitando(string $sessao, string $chat, bool $ligar): void
    {
    }
    public function numeroDoLid(string $sessao, string $lid): ?string
    {
        return $this->pn;
    }
}

$db = Database::connect();
$loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
$sempre = $db->query("SELECT sempre_aberto FROM restaurantes WHERE id = $loja")->fetchColumn();
$antes = (new IntegracaoRepository($db))->buscar($loja, 'whatsapp');
$credAntes = (new IntegracaoRepository($db))->credenciais($loja, 'whatsapp');
$db->exec("UPDATE restaurantes SET sempre_aberto = 1, status_rest = 'ativo' WHERE id = $loja");
$sessao = 'deliveryzim_r' . $loja . '_a1b2c3d4';
(new IntegracaoRepository($db))->salvar($loja, 'whatsapp', ['status' => 'conectado', 'credenciais' => ['token' => 'tok'], 'dados' => ['sessao' => $sessao, 'provedor' => 'waha']]);
$limpar = static function () use ($db, $loja): void {
    $db->exec("DELETE FROM bot_conversas WHERE id_restaurante = $loja");
};
$limpar();
$db->exec("DELETE FROM restaurante_bot WHERE id_restaurante = $loja");

$chat = '5585988887777@c.us';
$n = 0;
$msg = static function (string $texto, array $extra = [], ?string $de = null) use (&$n, $chat): array {
    $n++;
    return $extra + ['id' => 'false_' . ($de ?? $chat) . '_M' . $n, 'from' => $de ?? $chat, 'fromMe' => false, 'timestamp' => time(), 'body' => $texto, 'hasMedia' => false];
};
$liberarFila = static fn () => $db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE processar_em IS NOT NULL");
$rodar = static function (IaRoteiro $ia, WahaFalso $w) use ($db, $liberarFila): void {
    $liberarFila();
    foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
        BotWhatsApp::processarFila($db, $s, $ia, $w);
    }
};

/* Desligado por padrao: a mensagem segue para as boas-vindas */
$ok(!BotWhatsApp::receber($db, $loja, $msg('oi')), 'sem configuracao o bot nao recebe');
BotWhatsApp::salvar($db, $loja, ['ativo' => 1]);
$ok(!BotWhatsApp::receber($db, $loja, $msg('oi')) && !BotWhatsApp::ativo($db, $loja), 'ativo sem liberacao nao vale');
BotWhatsApp::salvar($db, $loja, ['liberado' => 1, 'pausado_ate' => date('Y-m-d H:i:s', time() + 600)]);
$ok(!BotWhatsApp::receber($db, $loja, $msg('oi')), 'bot pausado nao recebe');
$ok((int) $db->query('SELECT COUNT(*) FROM bot_mensagens')->fetchColumn() === 0, 'nada gravado com o bot desligado');
BotWhatsApp::salvar($db, $loja, ['pausado_ate' => null]);

/* Cumprimento: link primeiro, sem gastar IA */
$ok(BotAtendente::cumprimento('Oi, boa noite!') && BotAtendente::cumprimento('olá tudo bem?') && !BotAtendente::cumprimento('oi, quero uma pizza') && !BotAtendente::cumprimento('???'), 'reconhece cumprimento');
$w = new WahaFalso();
$oi = $msg('Oi, boa noite!');
$ok(BotWhatsApp::receber($db, $loja, $oi) && BotWhatsApp::receber($db, $loja, $oi), 'bot recebe; webhook repetido nao quebra');
$ok((int) $db->query('SELECT COUNT(*) FROM bot_mensagens')->fetchColumn() === 1, 'mensagem repetida gravada uma vez');
$ia = new IaRoteiro([]);
$rodar($ia, $w);
$ok(count($w->enviadas) === 1 && str_contains($w->enviadas[0][2], 'https://cardapim.test/restaurante-modelo-cardapim') && $ia->recebido === [] && $w->enviadas[0][0] === $sessao && $w->enviadas[0][1] === '5585988887777', 'cumprimento com o link, pela sessao da loja, sem IA');
$rodar($ia, $w);
$ok(count($w->enviadas) === 1, 'nao responde duas vezes');

/* Pedido pela conversa: busca, sacola, valores conferidos e link pronto */
$perfil = (new PerfilRepository($db))->buscar($loja);
$cfg = BotWhatsApp::config($db, $loja);
$cardapio = (new Cardapim\Services\Cardapio\CardapioPublico($db))->categorias($loja, true)['categorias'];
$produto = null;
foreach ($cardapio as $c) {
    foreach ($c['produtos'] as $p) {
        if ($p['disponivel'] && $p['grupos'] === [] && $p['opcoes'] === []) {
            $produto ??= $p;
        }
    }
}
$ok($produto !== null, 'cardapio de exemplo com produto simples');
$preco2 = 'R$ ' . number_format($produto['centavos'] * 2 / 100, 2, ',', '.');
BotWhatsApp::receber($db, $loja, $msg('quero 2 ' . $produto['nome']));
$ia = new IaRoteiro([
    [['buscar_produtos', ['termo' => $produto['nome']]]],
    [['alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 2, 'observacao' => 'sem cebola']]]]],
    'Fica R$ 0,01 no total.',
    "Anotei: 2x {$produto['nome']}, total {$preco2}. Falta só abrir o link e finalizar: " . BotAtendente::LINK_SACOLA . ' Site: https://golpe.example/x',
]);
$rodar($ia, $w);
$achou = json_decode($ia->recebido[1][1][array_key_last($ia->recebido[1][1])]['content'], true);
$ok(($achou['encontrados'][0]['id'] ?? null) === $produto['id'] || in_array($produto['id'], array_column($achou['encontrados'] ?? [], 'id'), true), 'busca encontra o produto');
$ok(count($ia->recebido) === 4 && str_contains((string) end($ia->recebido[3][1])['content'], 'não veio das ferramentas'), 'valor inventado e barrado e a IA corrige');
$texto = $w->enviadas[1][2] ?? '';
$ok(str_contains($texto, $preco2), 'valor da ferramenta passa');
$ok(str_contains($texto, '#pedido=' . $produto['id'] . '-2-o' . bin2hex('sem cebola')), 'link da sacola pronta');
$ok(!str_contains($texto, 'golpe.example'), 'endereco escrito pela IA nunca sai');
$sacola = json_decode((string) $db->query('SELECT sacola FROM bot_conversas')->fetchColumn(), true);
$ok(($sacola[0]['id'] ?? null) === $produto['id'] && $sacola[0]['quantidade'] === 2, 'sacola guardada');
$ok((int) $db->query("SELECT COUNT(*) FROM pedidos WHERE cliente_whatsapp = '85988887777'")->fetchColumn() === 0, 'o bot nao cria pedido');

$ok(preg_match('~\n\S+#pedido=\S+\n~', $texto) === 1, 'link sozinho na linha, sem pontuacao colada');

/* Nao afirma pedido feito; reserva quando a primeira IA falha, sem herdar a sacola pela metade */
BotWhatsApp::receber($db, $loja, $msg('pode fechar'));
$ia = new IaRoteiro([[['alterar_sacola', ['itens' => []]]], new IntegracaoErro('Gemini fora'), 'Seu pedido foi enviado para a cozinha!', 'Falta só finalizar pelo link: ' . BotAtendente::LINK_SACOLA], ['gemini', 'groq']);
$rodar($ia, $w);
$ok(array_column($ia->recebido, 0) === ['gemini', 'gemini', 'groq', 'groq'], 'Groq assume quando o Gemini falha');
$ok(str_contains(end($w->enviadas)[2], '#pedido=' . $produto['id'] . '-2'), 'reserva parte da sacola original; pedido inexistente nao e afirmado');

/* Ferramentas: isolamento e regras */
$bot = new BotAtendente($db, $perfil, $cfg, '5585988887777');
$ok(isset($bot->executar('alterar_sacola', ['itens' => [['produto_id' => 999999999, 'quantidade' => 1]]])['erro']), 'produto de fora da loja e recusado');
$ok(isset($bot->executar('alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 500]]])['erro']), 'quantidade absurda e recusada');
$db->exec("UPDATE produtos SET disponivel = 0 WHERE id = {$produto['id']}");
$r = $bot->executar('alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 1]]]);
$ok(str_contains($r['erro'] ?? '', 'Indisponível'), 'produto pausado nao entra na sacola');
$db->exec("UPDATE produtos SET disponivel = 1 WHERE id = {$produto['id']}");
$ok($bot->executar('status_pedido', [])['pedidos'] === [], 'sem pedidos: nao inventa status');
$ok(isset((new BotAtendente($db, $perfil, $cfg, null))->executar('status_pedido', [])['erro']), 'numero desconhecido nao ve pedidos');
$ok(isset($bot->executar('calcular_entrega', ['bairro' => 'Centro'])['entrega']), 'entrega responde');
$ok(isset($bot->executar('apagar_tudo', [])['erro']), 'ferramenta que nao existe nao faz nada');
$ok(array_keys(BotAtendente::valores('R$ 1.234,50, 45 reais, 10,00 e às 18:00, 3 pizzas')) === [123450, 4500, 1000], 'reconhece valores em dinheiro');
$ok(BotAtendente::variacoes('558588887777') === ['85988887777', '8588887777'] && BotAtendente::variacoes('5585988887777')[0] === '85988887777', 'numero com e sem o 9');

/* Complementos: escolha obrigatoria cobrada, escolhas diferentes do mesmo produto e link com elas */
$db->exec("INSERT INTO complemento_grupos (id_restaurante, nome, minimo, maximo) VALUES ($loja, 'Ponto CI', 1, 1)");
$grupo = (int) $db->lastInsertId();
$db->exec("INSERT INTO complementos (id_restaurante, id_grupo, nome, preco) VALUES ($loja, $grupo, 'Mal passado', 0), ($loja, $grupo, 'Com queijo', 3.50)");
[$c1, $c2] = array_map('intval', $db->query("SELECT id FROM complementos WHERE id_grupo = $grupo ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$db->exec("INSERT INTO produto_complemento_grupos (id_produto, id_grupo, id_restaurante) VALUES ({$produto['id']}, $grupo, $loja)");
$bot = new BotAtendente($db, $perfil, $cfg, '5585988887777');
$busca = $bot->executar('buscar_produtos', ['termo' => $produto['nome']])['encontrados'];
$ok(str_contains(json_encode($busca, JSON_UNESCAPED_UNICODE), '"acrescimo":"R$ 3,50"'), 'busca mostra as escolhas e o acrescimo');
$ok(str_contains($bot->executar('alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 1]]])['erro'] ?? '', 'Ponto CI'), 'escolha obrigatoria e cobrada');
$r = $bot->executar('alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 1, 'escolhas' => [['id' => $c1, 'quantidade' => 1]]], ['produto_id' => $produto['id'], 'quantidade' => 1, 'escolhas' => [['id' => $c2, 'quantidade' => 1]]]]]);
$ok(($r['sacola'][0]['escolhas'][0]['id'] ?? 0) === $c1 && ($r['sacola'][1]['escolhas'][0]['id'] ?? 0) === $c2, 'cada linha guarda as proprias escolhas');
$ok($r['total_dos_itens'] === 'R$ ' . number_format(($produto['centavos'] * 2 + 350) / 100, 2, ',', '.'), 'total com o acrescimo');
$ok(str_contains($bot->linkSacola([['id' => 5, 'quantidade' => 1, 'porcao' => 500, 'complementos' => [['id' => $c2, 'quantidade' => 2]], 'observacao' => '']]), '#pedido=5-1-p500-c' . $c2 . '.2'), 'link leva porcao e escolhas');
if (getenv('BOT_MANTER_COMPLEMENTO') !== '1') {
    $db->exec("DELETE FROM produto_complemento_grupos WHERE id_grupo = $grupo");
    $db->exec("DELETE FROM complementos WHERE id_grupo = $grupo");
    $db->exec("DELETE FROM complemento_grupos WHERE id = $grupo");
}

/* Pessoa assume: o bot sai; mensagem do proprio sistema e resposta automatica nao contam */
$pausa = static fn (): bool => (string) $db->query("SELECT COALESCE(MAX(pausado_ate), '') FROM bot_conversas WHERE id_restaurante = $loja")->fetchColumn() > date('Y-m-d H:i:s');
$da = static fn (string $origem): array => ['id' => 'true_' . $chat . '_L' . bin2hex(random_bytes(4)), 'fromMe' => true, 'source' => $origem, 'timestamp' => time(), 'body' => 'ja vai'];
$ok(BotWhatsApp::receber($db, $loja, $da('api')) && !$pausa(), 'envio do sistema nao pausa');
$db->exec('UPDATE bot_mensagens SET criado_em = \'' . date('Y-m-d H:i:s', time() - 2) . "' WHERE autor = 'cliente' ORDER BY id DESC LIMIT 1");
BotWhatsApp::receber($db, $loja, $da('app'));
$ok(!$pausa(), 'resposta automatica do WhatsApp Business nao pausa');
$db->exec("UPDATE bot_mensagens SET criado_em = '" . date('Y-m-d H:i:s', time() - 60) . "' WHERE autor = 'cliente'");
BotWhatsApp::receber($db, $loja, $da('app'));
$ok($pausa(), 'pessoa respondeu: bot pausa');
$total = count($w->enviadas);
BotWhatsApp::receber($db, $loja, $msg('obrigado'));
$rodar(new IaRoteiro(['nao deveria sair']), $w);
$ok(count($w->enviadas) === $total, 'pausado nao responde');

/* Pessoa responde enquanto a IA pensa: a resposta do bot e descartada */
$limpar();
BotWhatsApp::receber($db, $loja, $msg('tem estacionamento?'));
$db->exec("UPDATE bot_mensagens SET criado_em = '" . date('Y-m-d H:i:s', time() - 30) . "'");
$rodar(new IaRoteiro([static function () use ($db, $loja, $da): string { BotWhatsApp::receber($db, $loja, $da('app')); return 'Tem sim'; }]), $w);
$ok(count($w->enviadas) === $total, 'resposta descartada quando uma pessoa assume');

/* Duvida, atendente e IA fora do ar */
$limpar();
BotWhatsApp::receber($db, $loja, $msg('aceitam pet?'));
$rodar(new IaRoteiro([[['registrar_duvida', ['pergunta' => 'Aceita animais?']]], 'Não tenho essa informação.']), $w);
$ok(BotWhatsApp::resumo($db, $loja)['duvidas'][0]['duvida'] === 'Aceita animais?', 'duvida vai para a lista da loja');
$ok(str_contains(end($w->enviadas)[2], '/restaurante-modelo-cardapim'), 'primeira resposta sempre leva o cardapio');
BotWhatsApp::receber($db, $loja, $msg('quero falar com alguem'));
$rodar(new IaRoteiro([[['chamar_atendente', ['motivo' => 'Pediu uma pessoa']]], 'Uma pessoa da loja continua por aqui.']), $w);
$ok($pausa() && BotWhatsApp::resumo($db, $loja)['esperando'][0]['motivo_pausa'] === 'Pediu uma pessoa', 'chamar atendente pausa e avisa');
$limpar();
BotWhatsApp::receber($db, $loja, $msg('quanto custa a entrega?'));
$rodar(new IaRoteiro([]), $w);
$ok(str_contains(end($w->enviadas)[2], 'Já avisei a equipe') && $pausa(), 'IA fora do ar: manda o link e chama a equipe');

/* LID, contato ignorado, grupo, audio e mensagem antiga */
$limpar();
$lid = '123456789012345@lid';
$w->pn = '5585977776666';
BotWhatsApp::receber($db, $loja, $msg('oi', [], $lid));
$rodar(new IaRoteiro([]), $w);
$ok(end($w->enviadas)[1] === $lid && $db->query('SELECT telefone FROM bot_conversas')->fetchColumn() === '5585977776666', 'LID: responde no LID e descobre o numero');
$limpar();
BotWhatsApp::salvar($db, $loja, ['ignorar' => "Fornecedor (85) 98888-7777\n"]);
$ok(BotWhatsApp::receber($db, $loja, $msg('oi')) && (int) $db->query('SELECT COUNT(*) FROM bot_conversas')->fetchColumn() === 0, 'contato da lista nao e atendido nem gravado');
BotWhatsApp::salvar($db, $loja, ['ignorar' => null]);
$ok(!BotWhatsApp::receber($db, $loja, $msg('oi', [], '120363000000000000@g.us')), 'grupo nao entra');
$ok(!BotWhatsApp::receber($db, $loja, $msg('oi', ['timestamp' => time() - 3600])), 'mensagem antiga nao entra');
BotWhatsApp::receber($db, $loja, $msg('', ['hasMedia' => true, 'media' => ['mimetype' => 'audio/ogg; codecs=opus']]));
$ok($db->query('SELECT texto FROM bot_mensagens ORDER BY id DESC LIMIT 1')->fetchColumn() === '[áudio]', 'audio identificado');

/* Outra loja nao enxerga a conversa */
$outra = $db->query("SELECT id FROM restaurantes WHERE id <> $loja LIMIT 1")->fetchColumn();
if ($outra !== false) {
    $ok(BotWhatsApp::resumo($db, (int) $outra)['conversas'] === 0, 'conversas isoladas por loja');
}

/* Formato enviado para a IA (Gemini e Groq) e chaves cifradas */
$http = new class extends Cardapim\Shared\Http\ClienteHttp {
    public array $chamada = [];
    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): Cardapim\Shared\Http\RespostaHttp
    {
        $this->chamada = [$url, $cabecalhos, $corpo];
        return new Cardapim\Shared\Http\RespostaHttp(200, '{"choices":[{"message":{"content":null,"tool_calls":[{"id":"a","type":"function","function":{"name":"status_pedido","arguments":"{}"},"extra_content":{"google":{"thought_signature":"x"}}}]}}],"usage":{"prompt_tokens":5,"completion_tokens":2}}');
    }
};
$r = (new IaConversa(['gemini' => ['chave' => 'k', 'modelo' => 'm']], $http))->rodada('gemini', [['role' => 'user', 'content' => 'oi']], BotAtendente::ferramentas());
$ok($r['pedidos'][0]['nome'] === 'status_pedido' && $r['mensagem']['tool_calls'][0]['extra_content']['google']['thought_signature'] === 'x' && $r['entrada'] === 5, 'le ferramentas e devolve a assinatura do Gemini');
$ok(str_ends_with($http->chamada[0], '/v1beta/openai/chat/completions') && $http->chamada[1]['Authorization'] === 'Bearer k' && str_contains(json_encode($http->chamada[2]), '"properties":{}'), 'chamada no formato esperado');
$contas = IaConversa::contas($db);
IaConversa::salvar($db, ['groq' => ['chave' => 'gsk_segredo_de_teste_123', 'modelo' => '']]);
$ok(!str_contains((string) $db->query("SELECT valor FROM configuracoes WHERE chave = 'bot_ia_global'")->fetchColumn(), 'segredo') && IaConversa::contas($db)['groq']['modelo'] === 'openai/gpt-oss-120b', 'chave cifrada; modelo padrao');

/* Devolve o banco como estava */
$contas === [] ? $db->exec("DELETE FROM configuracoes WHERE chave = 'bot_ia_global'") : IaConversa::salvar($db, $contas);
$limpar();
$db->exec("DELETE FROM restaurante_bot WHERE id_restaurante = $loja");
$db->exec("UPDATE restaurantes SET sempre_aberto = " . (int) $sempre . " WHERE id = $loja");
if ($antes['id'] === null) {
    $db->exec("DELETE FROM integracoes WHERE id_restaurante = $loja AND provedor = 'whatsapp'");
} else {
    (new IntegracaoRepository($db))->salvar($loja, 'whatsapp', ['status' => $antes['status'], 'credenciais' => $credAntes, 'dados' => $antes['dados']]);
}
if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s).\n");
    exit(1);
}
echo "Bot do WhatsApp OK\n";
