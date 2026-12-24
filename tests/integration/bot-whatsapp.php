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
    public array $vistas = [];
    public function visto(string $sessao, string $chat, array $ids): void
    {
        $this->vistas = $ids;
    }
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
$ok((int) $db->query("SELECT COUNT(*) FROM pedidos WHERE cliente_whatsapp = '85988887777'")->fetchColumn() === 0, 'sem confirmacao nao ha pedido');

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

/* Fechar o pedido na conversa: resumo do sistema, "sim" claro, um pedido so e origem WhatsApp */
$pag = $db->query("SELECT * FROM restaurante_entrega_pagamento WHERE id_restaurante = $loja")->fetch(PDO::FETCH_ASSOC);
$areas = $db->query("SELECT id, ativo FROM restaurante_areas_entrega WHERE id_restaurante = $loja")->fetchAll(PDO::FETCH_KEY_PAIR);
$local = $db->query("SELECT cidade, estado FROM restaurantes WHERE id = $loja")->fetch(PDO::FETCH_NUM);
$db->exec("UPDATE restaurantes SET cidade = 'Fortaleza', estado = 'CE' WHERE id = $loja");
$db->exec("INSERT IGNORE INTO restaurante_entrega_pagamento (id_restaurante) VALUES ($loja)");
$db->exec("UPDATE restaurante_entrega_pagamento SET aceita_entrega = 1, aceita_retirada = 1, pag_dinheiro = 1, pag_debito = 1, pag_pix_online = 0 WHERE id_restaurante = $loja");
$db->exec("UPDATE restaurante_areas_entrega SET ativo = 0 WHERE id_restaurante = $loja");
$db->exec("INSERT INTO restaurante_areas_entrega (id_restaurante, tipo, chave, bairro, cidade, taxa, ativo) VALUES ($loja, 'bairro', 'ci-bot', 'Bairro CI', 'Fortaleza', 7.00, 1)");
$area = (int) $db->lastInsertId();
$zerar = static function () use ($db, $loja): void {
    Cardapim\Core\RateLimiter::padrao(15, 3600)->limpar('pedido-ip|bot-loja-' . $loja);
    foreach ($db->query("SELECT id FROM clientes WHERE whatsapp = '85973310042'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        Cardapim\Core\RateLimiter::padrao(15, 3600)->limpar('pedido-cliente|' . $c);
    }
};
$pedidos = static fn (): array => $db->query("SELECT * FROM pedidos WHERE id_restaurante = $loja AND cliente_whatsapp = '85973310042' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$zerar();
$limpar();
$total = 'R$ ' . number_format($produto['centavos'] * 2 / 100 + 7, 2, ',', '.');
$sacola2 = ['alterar_sacola', ['itens' => [['produto_id' => $produto['id'], 'quantidade' => 2]]]];
$fechar = ['tipo' => 'entrega', 'forma_pagamento' => 'dinheiro', 'troco_para' => 'R$ 500', 'nome' => 'Maria CI', 'rua' => 'Rua das Flores', 'numero' => '120', 'bairro' => 'bairro ci', 'referencia' => 'Portao azul'];
$falar = static function (string $texto, array $passos) use ($db, $loja, $msg, $rodar, $w): IaRoteiro {
    BotWhatsApp::receber($db, $loja, $msg($texto, [], '5585973310042@c.us'));
    $ia = new IaRoteiro($passos);
    $rodar($ia, $w);
    return $ia;
};
$ultimo = static fn (): string => end($w->enviadas)[2];
$ia = $falar('quero 2, entrega na Rua das Flores 120', [[$sacola2], [['fechar_pedido', ['nome' => ''] + $fechar]], 'Como você se chama?']);
$ok(str_contains((string) json_encode($ia->ultimaFerramenta(), JSON_UNESCAPED_UNICODE), 'Falta o nome'), 'cliente novo: o nome e cobrado');
$ia = $falar('Maria', [[['fechar_pedido', $fechar], ['confirmar_pedido', []]], 'nao deveria sair']);
$ok(str_contains($ultimo(), $total) && str_contains($ultimo(), 'Entrega: R$ 7,00') && str_contains($ultimo(), 'Rua das Flores, 120') && str_contains($ultimo(), 'troco para R$ 500,00') && str_ends_with($ultimo(), BotAtendente::PERGUNTA), 'resumo escrito pelo sistema com a taxa e o total');
$ok(count($ia->recebido) === 1 && $pedidos() === [], 'fechar e confirmar na mesma resposta nao cria pedido');
$ok($db->query("SELECT COUNT(*) FROM clientes WHERE whatsapp = '85973310042'")->fetchColumn() == 0, 'cadastro so nasce com o pedido');
$ia = $falar('sim, mas tira a cebola', [[['confirmar_pedido', []]], 'Certo, sem cebola. Mais alguma mudança?']);
$ok($pedidos() === [] && str_contains(json_encode($ia->ultimaFerramenta(), JSON_UNESCAPED_UNICODE), 'sim claro'), 'sim com mudanca nao confirma');
$falar('nao, pode mandar', [[['confirmar_pedido', []]]]);
$ok($pedidos() === [] && str_contains($ultimo(), 'conferir antes de confirmar') && str_contains($ultimo(), $total), 'resposta a outra pergunta mostra o resumo de novo');
$antesConfirmar = $db->query("SELECT sacola, fechamento FROM bot_conversas WHERE id_restaurante = $loja")->fetch(PDO::FETCH_ASSOC);
$ia = $falar('Pode sim', [[['fechar_pedido', $fechar]]]);
$ok($ia->recebido === [], 'sim ao resumo confirma sem depender da IA');
$p = $pedidos();
$ok(count($p) === 1 && $p[0]['origem'] === 'whatsapp' && $p[0]['status'] === 'recebido' && $p[0]['cliente_nome'] === 'Maria CI' && $p[0]['taxa_entrega'] === '7.00' && $p[0]['troco_para'] === '500.00' && $p[0]['entrega_referencia'] === 'Portao azul', 'pedido criado com os dados do resumo');
$ok(str_contains($ultimo(), 'enviado para a loja, Maria') && str_contains($ultimo(), '/restaurante-modelo-cardapim/pedido/' . ($p[0]['id'] ?? 0)), 'confirmacao com numero e link');
$ok((int) $db->query('SELECT COUNT(*) FROM pedido_avisos WHERE id_pedido = ' . (int) $p[0]['id'])->fetchColumn() === 0, 'sem aviso repetido de pedido recebido');
$ok($db->query("SELECT sacola IS NULL AND fechamento IS NULL FROM bot_conversas WHERE id_restaurante = $loja")->fetchColumn() == 1, 'sacola e resumo zerados');

/* Processo caiu depois de gravar: a nova tentativa acha o mesmo pedido */
$db->prepare("UPDATE bot_conversas SET sacola = ?, fechamento = ?, processar_em = NOW() WHERE id_restaurante = $loja")->execute(array_values($antesConfirmar));
$db->exec("DELETE FROM bot_mensagens WHERE id_restaurante = $loja AND autor = 'bot' ORDER BY id DESC LIMIT 1");
$rodar(new IaRoteiro([[['confirmar_pedido', []]]]), $w);
$ok(count($pedidos()) === 1 && str_contains($ultimo(), 'enviado para a loja'), 'repeticao nao duplica o pedido');

/* Cliente conhecido: sem pedir nome, com o endereco anterior; preco que muda pede nova confirmacao */
$ia = $falar('quero mais 2 iguais no mesmo endereco', [[$sacola2], [['fechar_pedido', ['tipo' => 'entrega', 'forma_pagamento' => 'debito', 'endereco_anterior' => true]]]]);
$ok(str_contains($ia->recebido[0][1][0]['content'], 'Rua das Flores, 120') && str_contains($ultimo(), 'Rua das Flores, 120') && str_contains($ultimo(), 'Nome: Maria CI'), 'cadastro e ultimo endereco reaproveitados');
$db->exec("UPDATE restaurante_areas_entrega SET taxa = 9.00 WHERE id = $area");
$falar('pode', [[['confirmar_pedido', []]]]);
$ok(count($pedidos()) === 1 && str_contains($ultimo(), 'O valor do pedido mudou') && str_contains($ultimo(), 'Entrega: R$ 9,00'), 'total diferente do aprovado nao cria pedido');
$falar('ok, e aceitam vale?', [[['confirmar_pedido', []]], 'Vale não. Posso confirmar o pedido?']);
$ok(count($pedidos()) === 1, 'pergunta junto do ok nao confirma');
$falar('ok', []);
$ok(count($pedidos()) === 2, 'confirmado o valor novo, cria');

/* Falhas e limite: link com a sacola pronta */
$ia = $falar('2 para entregar no Bairro Longe', [[$sacola2], [['fechar_pedido', ['bairro' => 'Bairro Longe CI'] + $fechar]], 'Ainda não entregamos aí.']);
$ok(str_contains(json_encode($ia->ultimaFerramenta(), JSON_UNESCAPED_UNICODE), 'erro') && count($pedidos()) === 2, 'fora da area volta para a conversa');
$falar('no cartao', [[$sacola2], [['fechar_pedido', ['forma_pagamento' => 'Cartão de débito'] + $fechar]]]);
$ok(str_contains($ultimo(), 'Pagamento: Cartão de débito'), 'entende o nome comum da forma de pagamento');
$falar('aceita o que?', ['Aceitamos débito [debito] ou dinheiro [dinheiro].']);
$ok(str_contains($ultimo(), 'Aceitamos débito ou dinheiro.'), 'codigo interno nao aparece para o cliente');
$asaas = (new IntegracaoRepository($db))->buscar($loja, 'asaas');
if ($asaas['id'] === null) {
    (new IntegracaoRepository($db))->salvar($loja, 'asaas', ['status' => 'conectado', 'credenciais' => ['chave' => 'ci'], 'dados' => []]);
    $db->exec("UPDATE restaurante_entrega_pagamento SET pag_pix_online = 1 WHERE id_restaurante = $loja");
    $falar('quero pagar com pix', [[$sacola2], [['fechar_pedido', ['forma_pagamento' => 'pix'] + $fechar]]]);
    $ok(str_contains($ultimo(), 'Resumo do pedido') && str_ends_with($ultimo(), BotAtendente::PERGUNTA), 'Pix pelo Asaas tambem fecha na conversa');
    $db->exec("DELETE FROM integracoes WHERE id_restaurante = $loja AND provedor = 'asaas'");
    $db->exec("UPDATE restaurante_entrega_pagamento SET pag_pix_online = 0 WHERE id_restaurante = $loja");
}
for ($i = 0; $i < 15; $i++) {
    Cardapim\Core\RateLimiter::padrao(15, 3600)->permitir('pedido-ip|bot-loja-' . $loja);
}
$falar('entao dinheiro', [[['fechar_pedido', $fechar]]]);
$ok(str_contains($ultimo(), 'muitos pedidos') && str_contains($ultimo(), '#pedido='), 'depois de 15 pedidos na hora, so o link');
$zerar();
$falar('e agora?', []);
$ok(str_contains($ultimo(), '#pedido=' . $produto['id'] . '-2'), 'IA fora do ar com sacola: link da sacola');
$sem = new BotAtendente($db, $perfil, $cfg, null, new IaRoteiro([[$sacola2], [['fechar_pedido', $fechar]]]));
$ok(str_contains($sem->responder([['autor' => 'cliente', 'texto' => 'oi']], [])['texto'], '#pedido='), 'numero desconhecido finaliza pelo link');
foreach (['Pode sim', 'sim!', 'ss', 'Isso mesmo, pode mandar', 'ok 👍', '👍', 'Confirmado', 'não precisa de troco, pode mandar', 'só isso, pode fechar', 'tá certo', 'Não quero mais nada pode finalizar', 'sim por favor', 'sim obrigado', 'bora', 'quero sim', 'claro que sim', 'Simm', 'pode ser', 'pode mandar o pedido', 'ok pode confirmar', 'fechado', 'tá bom', 'certinho', 'confirma pra mim'] as $t) {
    $ok(BotAtendente::aceitou($t), 'aceite: ' . $t);
}
foreach (['não', 'sim, mas tira a cebola', 'pode trocar por coca zero?', 'espera', 'ok, adiciona uma coca', 'quanto fica?', 'talvez', 'pode ser outra forma', 'não pode', 'cancela', 'pode deixar pra lá', 'acho que sim', '',
    'manda uma coca também', 'manda mais uma pizza', 'ok vou pensar', 'blz vou falar com minha mulher', 'isso tá caro', 'fecha que horas', 'certo e a borda recheada', 'sim quero uma coca também', 'tá certo só falta a coca',
    'isso aí é de queijo né', 'confirma o endereço pra mim', 'ok só um momento', 'beleza já te falo', 'pode ser no cartão', 'pode ser meia calabresa', 'manda no pix', 'ok mais uma coca', 'sim é uma coca', 'pode pôr catupiry',
    'fecha com cartão', 'ok meu número é 45', 'manda pra rua 3', 'quero', 'tudo bem e você', 'boa noite'] as $t) {
    $ok(!BotAtendente::aceitou($t), 'nao aceite: ' . $t);
}

/* Devolve entrega, pagamento, estoque e pedidos */
$db->prepare("UPDATE restaurantes SET cidade = ?, estado = ? WHERE id = $loja")->execute($local);
foreach ($pedidos() as $x) {
    (new Cardapim\Services\Pedidos\CancelarPedido($db))->cancelar($loja, (int) $x['id'], 'Teste.', null, null);
}
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pedidos() as $x) {
    foreach (['pedido_itens', 'pedido_eventos', 'pedido_avisos'] as $tabela) {
        $db->exec("DELETE FROM $tabela WHERE id_pedido = " . (int) $x['id']);
    }
    $db->exec('DELETE FROM pedidos WHERE id = ' . (int) $x['id']);
    $db->exec("DELETE FROM outbox_eventos WHERE id_restaurante = $loja AND tipo LIKE 'pedido.%' AND JSON_EXTRACT(dados, '$.id') = " . (int) $x['id']);
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$db->exec("DELETE FROM clientes WHERE whatsapp = '85973310042'");
$db->exec("DELETE FROM restaurante_areas_entrega WHERE id = $area");
foreach ($areas as $id => $ativo) {
    $db->exec('UPDATE restaurante_areas_entrega SET ativo = ' . (int) $ativo . ' WHERE id = ' . (int) $id);
}
if ($pag === false) {
    $db->exec("DELETE FROM restaurante_entrega_pagamento WHERE id_restaurante = $loja");
} else {
    $db->prepare("UPDATE restaurante_entrega_pagamento SET aceita_entrega = ?, aceita_retirada = ?, pag_dinheiro = ?, pag_debito = ?, pag_pix_online = ? WHERE id_restaurante = $loja")
        ->execute([$pag['aceita_entrega'], $pag['aceita_retirada'], $pag['pag_dinheiro'], $pag['pag_debito'], $pag['pag_pix_online']]);
}
$zerar();
$limpar();

/* Tempo para ver e responder: varia, respeita o maximo da loja e nao estica com mensagens seguidas */
$tempos = array_map(static fn (int $i): int => BotWhatsApp::espera('m' . $i, 180, false), range(1, 300));
$ok(max($tempos) <= 180 && min($tempos) >= 30 && count(array_unique($tempos)) > 60, 'espera varia ate 3 minutos');
$tempos = array_map(static fn (int $i): int => BotWhatsApp::espera('m' . $i, 180, true), range(1, 300));
$ok(max($tempos) <= 25 && min($tempos) >= 3 && count(array_unique($tempos)) > 10, 'no meio da conversa a espera e curta');
$ok(BotWhatsApp::espera('x', 0, false) === 3, 'na hora: so o tempo de juntar mensagens');
$limpar();
$quando = static fn (): string => (string) $db->query("SELECT processar_em FROM bot_conversas WHERE id_restaurante = $loja")->fetchColumn();
BotWhatsApp::receber($db, $loja, $msg('oi'));
$marcado = $quando();
BotWhatsApp::receber($db, $loja, $msg('tudo bem?'));
$ok($marcado >= date('Y-m-d H:i:s', time() + 25) && $quando() === $marcado, 'mensagens seguidas mantem o horario marcado');
$w->vistas = [];
foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
    BotWhatsApp::processarFila($db, $s, new IaRoteiro([]), $w);
}
$ok($w->vistas === [], 'antes da hora nao visualiza nem responde');
$rodar(new IaRoteiro([]), $w);
$ok(count($w->vistas) === 2, 'na hora, visualiza as duas');

/* So le a conversa do dia */
$db->exec("UPDATE bot_mensagens SET criado_em = '" . date('Y-m-d H:i:s', time() - 26 * 3600) . "', texto = 'conversa de ontem' WHERE id_restaurante = $loja");
BotWhatsApp::receber($db, $loja, $msg('tem batata?'));
$ia = new IaRoteiro(['Temos.']);
$rodar($ia, $w);
$ok(!str_contains(json_encode($ia->recebido[0][1]), 'conversa de ontem') && count($w->vistas) === 1, 'conversa de ontem nao e lida');

/* Loja fechada: um aviso so, sem IA e sem visualizar o resto; aberta de novo, conversa nova */
$h = Cardapim\Modules\Restaurante\HorarioFuncionamento::class;
$turnos = [['dia_semana' => 3, 'turno' => 1, 'abre' => '11:00', 'fecha' => '14:00'], ['dia_semana' => 3, 'turno' => 2, 'abre' => '18:00', 'fecha' => '02:00'], ['dia_semana' => 5, 'turno' => 1, 'abre' => '18:00', 'fecha' => '23:00']];
$abre = static fn (string $em, array $fechado = []): ?string => $h::proximaAbertura(false, $turnos, new DateTimeImmutable($em), $fechado)?->format('Y-m-d H:i');
$ok($abre('2026-12-23 10:00') === '2026-12-23 11:00' && $abre('2026-12-23 15:00') === '2026-12-23 18:00' && $abre('2026-12-24 03:00') === '2026-12-25 18:00' && $abre('2026-12-24 03:00', ['2026-12-25']) === '2026-12-30 11:00', 'proxima abertura');
$ok($h::proximaAbertura(false, [], new DateTimeImmutable('now')) === null, 'sem horario nao ha proxima abertura');
$b = new BotAtendente($db, $perfil, $cfg, null);
$em = new DateTimeImmutable('2026-12-23 15:00');
$ok(str_ends_with($b->foraDoHorario(new DateTimeImmutable('2026-12-23 18:00'), $em), 'Abrimos hoje às 18:00.') && str_ends_with($b->foraDoHorario(new DateTimeImmutable('2026-12-24 11:00'), $em), 'Abrimos amanhã às 11:00.') && str_ends_with($b->foraDoHorario(new DateTimeImmutable('2026-12-25 18:00'), $em), 'Abrimos sexta-feira às 18:00.'), 'texto diz quando abre');
$repoPerfil = new PerfilRepository($db);
$horariosAntes = $repoPerfil->horarios($loja);
$gravar = static function (array $lista) use ($db, $loja): void {
    $db->exec("DELETE FROM restaurante_horarios WHERE id_restaurante = $loja");
    $q = $db->prepare('INSERT INTO restaurante_horarios (id_restaurante, dia_semana, turno, abre, fecha) VALUES (?, ?, ?, ?, ?)');
    foreach ($lista as $t) {
        $q->execute([$loja, $t['dia_semana'], $t['turno'], $t['abre'], $t['fecha']]);
    }
};
$gravar([['dia_semana' => (int) date('w', time() + 3 * 86400), 'turno' => 1, 'abre' => '18:00', 'fecha' => '23:00']]);
$db->exec("UPDATE restaurantes SET sempre_aberto = 0 WHERE id = $loja");
$limpar();
$total = count($w->enviadas);
BotWhatsApp::receber($db, $loja, $msg('quero uma pizza'));
$ia = new IaRoteiro(['nao deveria sair']);
$rodar($ia, $w);
$ok(count($w->enviadas) === $total + 1 && str_starts_with($ultimo(), 'Olá! Estamos fora do horário de funcionamento. Abrimos ') && !str_contains($ultimo(), 'http') && $ia->recebido === [], 'fechada: um aviso, sem link e sem IA');
$w->vistas = [];
BotWhatsApp::receber($db, $loja, $msg('oi?'));
$rodar($ia, $w);
BotWhatsApp::receber($db, $loja, $msg('tem alguem ai'));
$rodar($ia, $w);
$ok(count($w->enviadas) === $total + 1 && $w->vistas === [] && $ia->recebido === [], 'fechada: depois do aviso fica em silencio');
$db->exec("UPDATE bot_mensagens SET criado_em = '" . date('Y-m-d H:i:s', time() - 9 * 86400) . "' WHERE id_restaurante = $loja");
BotWhatsApp::receber($db, $loja, $msg('oi'));
$rodar($ia, $w);
$ok(count($w->enviadas) === $total + 2, 'outro periodo fechado: avisa de novo, uma vez');
$db->exec("UPDATE restaurantes SET sempre_aberto = 1 WHERE id = $loja");
BotWhatsApp::receber($db, $loja, $msg('boa noite'));
$rodar($ia, $w);
$ok(count($w->enviadas) === $total + 3 && str_contains($ultimo(), 'atendimento virtual'), 'abriu: volta a atender do comeco');
$gravar($horariosAntes);
$limpar();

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
