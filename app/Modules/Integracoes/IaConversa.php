<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Core\Config;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use Throwable;

/**
 * IA do bot do WhatsApp: Gemini e, se ele falhar, Groq. Os dois aceitam o mesmo formato de conversa com ferramentas
 * (chat/completions), entao o resto do sistema nao sabe qual respondeu.
 * As chaves sao da plataforma (/painel/integracoes/bot), guardadas cifradas em configuracoes. Nunca vao para a tela ou log.
 */
class IaConversa
{
    private const CHAVE = 'bot_ia_global';
    /** provedor => [nome, endereco, modelo padrao] (na ordem de uso) */
    public const PROVEDORES = [
        'gemini' => ['Gemini', 'https://generativelanguage.googleapis.com/v1beta/openai', 'gemini-3.1-flash-lite'],
        'groq' => ['Groq', 'https://api.groq.com/openai/v1', 'openai/gpt-oss-120b'],
    ];

    /** @param array<string,array{chave:string,modelo:string}> $contas provedores com chave, na ordem de uso */
    public function __construct(private readonly array $contas, private readonly ClienteHttp $http = new ClienteHttp(25))
    {
    }

    public static function daPlataforma(PDO $db): self
    {
        return new self(self::contas($db));
    }

    /** @return array<string,array{chave:string,modelo:string}> */
    public static function contas(PDO $db): array
    {
        try {
            $q = $db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
            $q->execute([self::CHAVE]);
            $valor = $q->fetchColumn();
            $dados = is_string($valor) && $valor !== '' ? json_decode(Cripto::decifrar($valor), true) : null;
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Bot: configuracao da IA ilegivel (' . get_class($e) . ').');
            return [];
        }
        $contas = [];
        foreach (self::PROVEDORES as $id => [, , $padrao]) {
            $c = is_array($dados) ? ($dados[$id] ?? null) : null;
            if (is_array($c) && is_string($c['chave'] ?? null) && $c['chave'] !== '') {
                $contas[$id] = ['chave' => $c['chave'], 'modelo' => is_string($c['modelo'] ?? null) && $c['modelo'] !== '' ? $c['modelo'] : $padrao];
            }
        }
        return $contas;
    }

    /** @param array<string,array{chave:string,modelo:string}> $contas */
    public static function salvar(PDO $db, array $contas): void
    {
        $valor = Cripto::cifrar(json_encode($contas, JSON_THROW_ON_ERROR));
        $q = $db->prepare('SELECT 1 FROM configuracoes WHERE chave = ?');
        $q->execute([self::CHAVE]);
        if ($q->fetchColumn() !== false) {
            $db->prepare('UPDATE configuracoes SET valor = ? WHERE chave = ?')->execute([$valor, self::CHAVE]);
            return;
        }
        $db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', ?)")
            ->execute([self::CHAVE, $valor, 'IA do bot do WhatsApp (cifrada)']);
    }

    /** @return list<string> provedores com chave, na ordem de uso */
    public function provedores(): array
    {
        return array_keys($this->contas);
    }

    /**
     * Uma rodada: a IA responde com texto ou pede ferramentas (tool_calls).
     * @param list<array<string,mixed>> $mensagens @param list<array<string,mixed>> $ferramentas
     * @return array{texto:string, pedidos:list<array{id:string,nome:string,dados:array<string,mixed>}>, mensagem:array<string,mixed>, modelo:string, entrada:int, saida:int}
     * @throws IntegracaoErro
     */
    public function rodada(string $provedor, array $mensagens, array $ferramentas = []): array
    {
        $conta = $this->contas[$provedor] ?? throw new IntegracaoErro('IA não configurada.');
        [$nome, $endereco] = self::PROVEDORES[$provedor];
        $url = rtrim(Config::get('BOT_IA_URL_' . strtoupper($provedor), $endereco), '/') . '/chat/completions';
        $corpo = ['model' => $conta['modelo'], 'messages' => $mensagens, 'temperature' => 0.3, 'reasoning_effort' => 'low', 'max_tokens' => 3000];
        if ($ferramentas !== []) {
            $corpo += ['tools' => $ferramentas, 'tool_choice' => 'auto'];
        }
        try {
            $r = $this->http->enviar('POST', $url, ['Authorization' => 'Bearer ' . $conta['chave']], $corpo);
        } catch (ErroHttp $e) {
            throw new IntegracaoErro($nome . ': ' . $e->getMessage());
        }
        $m = $r->json()['choices'][0]['message'] ?? null;
        if (!$r->ok() || !is_array($m)) {
            throw new IntegracaoErro(match (true) {
                in_array($r->status, [401, 403], true) => $nome . ' recusou a chave (código ' . $r->status . ').',
                $r->status === 404 => $nome . ': modelo "' . $conta['modelo'] . '" não encontrado.',
                $r->status === 429 => $nome . ': limite de uso atingido.',
                default => $nome . ' não respondeu (código ' . $r->status . ').',
            });
        }
        $pedidos = [];
        foreach (is_array($m['tool_calls'] ?? null) ? $m['tool_calls'] : [] as $t) {
            $dados = json_decode((string) ($t['function']['arguments'] ?? ''), true);
            $pedidos[] = ['id' => (string) ($t['id'] ?? ''), 'nome' => (string) ($t['function']['name'] ?? ''), 'dados' => is_array($dados) ? $dados : []];
        }
        $texto = is_string($m['content'] ?? null) ? trim($m['content']) : '';
        // Os pedidos voltam como vieram: o Gemini exige a assinatura (extra_content) na rodada seguinte.
        $volta = ['role' => 'assistant', 'content' => $texto] + ($pedidos !== [] ? ['tool_calls' => $m['tool_calls']] : []);
        $uso = $r->json()['usage'] ?? [];
        return ['texto' => $texto, 'pedidos' => $pedidos, 'mensagem' => $volta, 'modelo' => $conta['modelo'],
            'entrada' => (int) ($uso['prompt_tokens'] ?? 0), 'saida' => (int) ($uso['completion_tokens'] ?? 0)];
    }
}
