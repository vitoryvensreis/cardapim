<?php

declare(strict_types=1);

// Bot do WhatsApp ouvindo audio, com MySQL e servicos falsos: baixa, transcreve, apaga e responde; se nao entender, pede para escrever.
// Uso: CI=true php tests/integration/bot-audio.php
require dirname(__DIR__, 2) . '/bootstrap/app.php';

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IaConversa;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaEvento;
use Cardapim\Modules\Integracoes\MetaOficialApi;
use Cardapim\Modules\Integracoes\WahaApi;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\WhatsApp\BotWhatsApp;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;
use Cardapim\Shared\Http\RespostaHttp;

$db = Database::connect();
if (getenv('CI') !== 'true' || $db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    fwrite(STDERR, "Somente no banco de CI.\n");
    exit(1);
}
putenv('APP_URL=https://cardapim.test');
putenv('WAHA_URL=http://waha.test');
putenv('WAHA_API_KEY=chave-de-teste');
$falhas = 0;
$ok = static function (bool $c, string $nome) use (&$falhas): void {
    if (!$c) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

/** Responde pelo trecho do endereco e guarda as chamadas. */
final class HttpRotas extends ClienteHttp
{
    /** @var list<array{0:string,1:string,2:array<string,string>,3:mixed}> */
    public array $chamadas = [];

    /** @param array<string,RespostaHttp|ErroHttp> $rotas */
    public function __construct(public array $rotas)
    {
        parent::__construct();
    }

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        $this->chamadas[] = [$metodo, $url, $cabecalhos, $corpo];
        foreach ($this->rotas as $trecho => $r) {
            if (str_contains($metodo . ' ' . $url, $trecho)) {
                return $r instanceof ErroHttp ? throw $r : $r;
            }
        }
        return new RespostaHttp(404, '{}');
    }
}
$json = static fn (array $d, int $s = 200): RespostaHttp => new RespostaHttp($s, (string) json_encode($d));
$fala = static fn (string $texto, float $silencio = 0.01, float $certeza = -0.2, float $segundos = 6): array => ['text' => $texto, 'duration' => $segundos,
    'segments' => [['text' => ' ' . $texto, 'no_speech_prob' => $silencio, 'avg_logprob' => $certeza, 'compression_ratio' => 1.2]]];
$groq = static fn (HttpRotas $h): IaConversa => new IaConversa(['groq' => ['chave' => 'gsk', 'modelo' => 'm']], $h);

/* ---------- Transcricao (Groq) ---------- */
$h = new HttpRotas(['audio/transcriptions' => $json($fala('Quero uma pizza de calabresa'))]);
$r = $groq($h)->transcrever("OggS\x00\xFFbytes", 'Cardápio: Pizza Calabresa.');
$c = $h->chamadas[0];
$ok($r['texto'] === 'Quero uma pizza de calabresa' && $r['segundos'] === 6.0, 'transcreve');
$ok($c[2]['Authorization'] === 'Bearer gsk' && str_contains($c[2]['Content-Type'], 'multipart/form-data; boundary=') && str_contains($c[3], "OggS\x00\xFFbytes") && str_contains($c[3], 'whisper-large-v3') && str_contains($c[3], 'Pizza Calabresa'), 'envia o audio, o idioma e o vocabulario');
$ok($groq(new HttpRotas(['audio/transcriptions' => $json($fala('Legendas pela comunidade', 0.9))]))->transcrever('x')['texto'] === '', 'silencio nao vira frase inventada');
$ok($groq(new HttpRotas(['audio/transcriptions' => $json($fala('blá blá', 0.1, -1.8))]))->transcrever('x')['texto'] === '', 'trecho sem certeza e descartado');
$h = new HttpRotas(['audio/transcriptions' => $json([], 429)]);
$erro = null;
try {
    $groq($h)->transcrever('x');
} catch (IntegracaoErro $e) {
    $erro = $e->getMessage();
}
$ok(count($h->chamadas) === 2 && str_contains((string) $erro, '429') && str_contains($h->chamadas[1][3], 'whisper-large-v3-turbo'), 'no limite, tenta o segundo modelo');

/* ---------- WhatsApp por QR Code (WAHA) ---------- */
$sessaoCi = 'deliveryzim_r1_a1b2c3d4';
$h = new HttpRotas(['/api/files/false_1@lid_A.oga' => new RespostaHttp(200, 'AUDIO')]);
$ok((new WahaApi($h))->baixarAudio($sessaoCi, '1@lid', ['id' => 'x', 'url' => 'http://outro-servidor.test/api/files/false_1@lid_A.oga']) === 'AUDIO'
    && $h->chamadas[0][1] === 'http://waha.test/api/files/false_1@lid_A.oga', 'baixa sempre do nosso servidor, com a nossa chave');
$h = new HttpRotas(['downloadMedia=true' => $json(['media' => ['url' => 'http://waha.test/api/files/novo.oga']]), '/api/files/novo.oga' => new RespostaHttp(200, 'DENOVO')]);
$ok((new WahaApi($h))->baixarAudio($sessaoCi, '1@lid', ['id' => 'false_1@lid_A', 'url' => 'http://waha.test/api/files/velho.oga']) === 'DENOVO', 'arquivo que ja saiu e pedido de novo');
$h = new HttpRotas([]);
try {
    (new WahaApi($h))->baixarAudio($sessaoCi, '1@lid', ['id' => 'x', 'url' => 'http://waha.test/api/files/../sessions']);
    $ok(false, 'caminho estranho recusado');
} catch (IntegracaoErro) {
    $ok(array_filter($h->chamadas, static fn (array $c): bool => str_ends_with($c[1], 'sessions')) === [], 'caminho estranho recusado');
}

/* ---------- WhatsApp oficial (Meta) ---------- */
$rotas = ['GET https://graph.facebook.com' => $json(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=55501']), 'lookaside.fbsbx.com' => new RespostaHttp(200, 'METAOGG'), 'DELETE https://graph.facebook.com' => $json(['success' => true])];
$h = new HttpRotas($rotas);
$meta = new MetaOficialApi('123456789012345', 'tok', $h);
$ok($meta->baixarAudio('s', 'c', ['midia' => '5550123']) === 'METAOGG' && $h->chamadas[1][2]['Authorization'] === 'Bearer tok', 'baixa pela Meta em dois passos');
$meta->apagarAudio('s', ['midia' => '5550123']);
$ok(end($h->chamadas)[0] === 'DELETE' && str_contains(end($h->chamadas)[1], '/5550123?'), 'apaga o audio na Meta');
$h = new HttpRotas(['GET https://graph.facebook.com' => $json(['url' => 'https://fbsbx.com.atacante.test/x'])] + $rotas);
try {
    (new MetaOficialApi('123456789012345', 'tok', $h))->baixarAudio('s', 'c', ['midia' => '5550123']);
    $ok(false, 'token nao vai para outro endereco');
} catch (IntegracaoErro) {
    $ok(count($h->chamadas) === 1, 'token nao vai para outro endereco');
}
$m = new ReflectionMethod(MetaEvento::class, 'conteudo');
$ok($m->invoke(null, ['type' => 'audio', 'audio' => ['id' => '5550123', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]])['media'] === ['mimetype' => 'audio/ogg', 'midia' => '5550123'], 'evento da Meta leva o codigo do audio');

/* ---------- Conversa ---------- */
/** IA de roteiro que tambem transcreve. */
final class IaOuvinte extends IaConversa
{
    /** @var list<list<array<string,mixed>>> */
    public array $recebido = [];
    public int $ouvidos = 0;

    /** @param list<string> $passos */
    public function __construct(private readonly string|IntegracaoErro $fala, private array $passos = [], private readonly float $segundos = 5)
    {
        parent::__construct([]);
    }

    public function provedores(): array
    {
        return ['gemini'];
    }

    public function transcrever(string $audio, string $vocabulario = ''): array
    {
        $this->ouvidos++;
        return $this->fala instanceof IntegracaoErro ? throw $this->fala : ['texto' => $this->fala, 'segundos' => $this->segundos];
    }

    public function rodada(string $provedor, array $mensagens, array $ferramentas = []): array
    {
        $this->recebido[] = $mensagens;
        return ['texto' => array_shift($this->passos) ?? throw new IntegracaoErro('fim'), 'pedidos' => [], 'mensagem' => ['role' => 'assistant', 'content' => ''], 'modelo' => 't', 'entrada' => 1, 'saida' => 1];
    }
}
final class WahaAudio extends WahaApi
{
    /** @var list<string> */
    public array $enviadas = [];
    /** @var list<string> */
    public array $passos = [];

    public function visto(string $sessao, string $chat, array $ids): void
    {
    }

    public function digitando(string $sessao, string $chat, bool $ligar): void
    {
    }

    public function enviarTexto(string $sessao, string $token, string $telefone, string $mensagem): void
    {
        $this->enviadas[] = $mensagem;
    }

    public function baixarAudio(string $sessao, string $chat, array $audio): string
    {
        $this->passos[] = 'baixou';
        return 'OGG';
    }

    public function apagarAudio(string $sessao, array $audio): void
    {
        $this->passos[] = 'apagou';
    }
}
$loja = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
$sempre = (int) $db->query("SELECT sempre_aberto FROM restaurantes WHERE id = $loja")->fetchColumn();
$repo = new IntegracaoRepository($db);
$antes = $repo->buscar($loja, 'whatsapp');
$cred = $repo->credenciais($loja, 'whatsapp');
$db->exec("UPDATE restaurantes SET sempre_aberto = 1, status_rest = 'ativo' WHERE id = $loja");
$repo->salvar($loja, 'whatsapp', ['status' => 'conectado', 'credenciais' => ['token' => 'tok'], 'dados' => ['sessao' => 'deliveryzim_r' . $loja . '_a1b2c3d4', 'provedor' => 'waha']]);
$limpar = static fn () => $db->exec("DELETE FROM bot_conversas WHERE id_restaurante = $loja");
$limpar();
$db->exec("DELETE FROM restaurante_bot WHERE id_restaurante = $loja");
BotWhatsApp::salvar($db, $loja, ['liberado' => 1, 'ativo' => 1, 'espera_max' => 0]);
$ok(BotWhatsApp::config($db, $loja)['ouvir_audio'] === true, 'ouvir audio ja vem ligado');
$w = new WahaAudio();
$n = random_int(1000, 900000);
$chat = '5585988880001@c.us';
$mandar = static function (int $segundos = 5, ?string $texto = null) use ($db, $loja, $chat, &$n): void {
    $n++;
    BotWhatsApp::receber($db, $loja, ['id' => "false_{$chat}_A$n", 'from' => $chat, 'fromMe' => false, 'timestamp' => time(), 'body' => (string) $texto, 'hasMedia' => $texto === null]
        + ($texto === null ? ['media' => ['url' => "http://waha.test/api/files/a$n.oga", 'mimetype' => 'audio/ogg; codecs=opus'], '_data' => ['Message' => ['audioMessage' => ['seconds' => $segundos]]]] : []));
};
$fila = static function (IaOuvinte $ia, bool $naHora = true) use ($db, $loja, $w): IaOuvinte {
    if ($naHora) {
        $db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() - 1) . "' WHERE id_restaurante = $loja AND processar_em IS NOT NULL");
    }
    $w->passos = $w->enviadas = [];
    foreach (range(0, BotWhatsApp::SLOTS - 1) as $s) {
        BotWhatsApp::processarFila($db, $s, $ia, $w);
    }
    return $ia;
};
$ultima = static fn (): array => $db->query("SELECT texto, audio, modelo FROM bot_mensagens WHERE id_restaurante = $loja AND autor = 'cliente' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$mandar();
$ok($ultima()['texto'] === '[áudio]' && str_contains((string) $ultima()['audio'], '/api/files/'), 'guarda so onde buscar o audio');
$db->exec("UPDATE bot_conversas SET processar_em = '" . date('Y-m-d H:i:s', time() + 120) . "' WHERE id_restaurante = $loja");
$fila(new IaOuvinte('Quero duas pizzas de calabresa'), false);
$ok($ultima() === ['texto' => 'Quero duas pizzas de calabresa', 'audio' => null, 'modelo' => 'audio'] && $w->enviadas === [], 'transcreve logo que chega e espera a hora de responder');
$ok($w->passos === ['baixou', 'apagou'], 'apaga o audio depois de transcrever');
$ia = $fila(new IaOuvinte('', ['Entendi: 2 pizzas de calabresa. Qual o tamanho?']));
$ok($ia->ouvidos === 0 && str_contains($w->enviadas[0], 'Entendi: 2 pizzas') && str_contains((string) end($ia->recebido[0])['content'], '(áudio transcrito automaticamente, pode ter erro) Quero duas pizzas'), 'responde ao que foi falado, avisando a IA que veio de audio');

$mandar();
$ia = $fila(new IaOuvinte(''));
$ok($w->enviadas === ['Não consegui entender o seu áudio. Pode escrever para mim, por favor?'] && $ia->recebido === [] && $w->passos === ['baixou', 'apagou'], 'nao entendeu: pede para escrever e apaga do mesmo jeito');
$mandar();
$fila(new IaOuvinte(new IntegracaoErro('Groq fora do ar')));
$ok(str_contains($w->enviadas[0] ?? '', 'Pode escrever') && in_array('apagou', $w->passos, true), 'Groq fora do ar: pede para escrever');
$mandar(300);
$ia = $fila(new IaOuvinte('texto longo'));
$ok($ia->ouvidos === 0 && $w->passos === [] && str_contains($w->enviadas[0] ?? '', 'Pode escrever'), 'audio de 5 minutos nem e baixado');
$mandar();
$mandar(5, 'na verdade quero uma coca');
$ia = $fila(new IaOuvinte('', ['Uma coca, certo.']));
$ok($w->enviadas === ['Uma coca, certo.'], 'audio ruim junto com texto: responde ao texto');
$mandar();
$fila(new IaOuvinte('meu CPF é 529 982 247 25', ['Certo.']));
$ok($ultima()['texto'] === 'meu CPF é [CPF]', 'CPF falado nao fica guardado');

/* Esperando o CPF do Pix: falado nao vale, precisa digitar */
$fechamento = json_encode(['aguarda_cpf' => true, 'em' => time(), 'nome' => 'Ana', 'dados' => [], 'corpo' => ['forma_pagamento' => 'pix_online']]);
$db->prepare("UPDATE bot_conversas SET fechamento = ?, sacola = '[]' WHERE id_restaurante = $loja")->execute([$fechamento]);
$mandar();
$ia = $fila(new IaOuvinte('529 982 247 25'));
$ok(str_contains($w->enviadas[0] ?? '', 'digite o CPF') && $ia->recebido === [], 'CPF por audio: pede para digitar');

/* Desligado na loja */
BotWhatsApp::salvar($db, $loja, ['ouvir_audio' => 0]);
$mandar();
$ia = $fila(new IaOuvinte('oi'));
$ok($ia->ouvidos === 0 && $w->passos === [] && str_contains($w->enviadas[0] ?? '', 'Pode escrever'), 'desligado: nao baixa nem transcreve');
$limpar();
BotWhatsApp::salvar($db, $loja, ['ouvir_audio' => 1]);
$mandar();
$fila(new IaOuvinte(''));
$ok(str_contains($w->enviadas[0] ?? '', '/restaurante-modelo-cardapim'), 'primeiro contato por audio ruim: leva o cardapio');

$limpar();
$db->exec("DELETE FROM restaurante_bot WHERE id_restaurante = $loja");
$db->exec("UPDATE restaurantes SET sempre_aberto = $sempre WHERE id = $loja");
if ($antes['id'] === null) {
    $db->exec("DELETE FROM integracoes WHERE id_restaurante = $loja AND provedor = 'whatsapp'");
} else {
    $repo->salvar($loja, 'whatsapp', ['status' => $antes['status'], 'credenciais' => $cred, 'dados' => $antes['dados']]);
}
if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s).\n");
    exit(1);
}
echo "Bot: audio OK\n";
