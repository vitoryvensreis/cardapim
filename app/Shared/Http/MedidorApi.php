<?php

declare(strict_types=1);

namespace Cardapim\Shared\Http;

use Cardapim\Core\Config;
use Cardapim\Core\Database;
use Cardapim\Shared\Esquema;
use PDO;
use Throwable;

/**
 * Conta o uso de cada API externa (painel do adm > Custos das APIs). Chamado pelo ClienteHttp em toda chamada.
 * Guarda so numeros por dia: nunca endereco completo, cabecalho, chave ou conteudo. Um erro aqui nunca atrapalha a chamada.
 */
final class MedidorApi
{
    /** Processos longos (rotinas) gravam no maximo a cada N segundos; paginas gravam no fim. */
    private const INTERVALO = 15;

    /** @var array<string,array{0:string,1:string,2:string,3:int,4:int,5:int,6:int,7:int,8:int}> */
    private static array $pendente = [];
    private static int $loja = 0;
    private static int $gravadoEm = 0;
    private static bool $noFim = false;

    /** De qual loja sao as proximas chamadas (0 = plataforma). */
    public static function daLoja(int $id): void
    {
        self::$loja = max(0, $id);
    }

    /** @param array<mixed>|string|null $corpo $r null = nao respondeu */
    public static function registrar(string $url, array|string|null $corpo, ?RespostaHttp $r): void
    {
        try {
            [$api, $recurso] = self::identificar($url, $corpo);
            $ok = $r !== null && $r->status >= 200 && $r->status < 400;
            $entrada = $saida = $segundos = 0;
            if ($ok && in_array($api, ['gemini', 'groq'], true)) {
                $uso = $r->json()['usage'] ?? [];
                $entrada = max(0, (int) ($uso['prompt_tokens'] ?? 0));
                // O total inclui o raciocinio, que e cobrado como saida e nem sempre vem em completion_tokens.
                $saida = max(0, (int) ($uso['completion_tokens'] ?? 0), (int) ($uso['total_tokens'] ?? 0) - $entrada);
            } elseif ($ok && $api === 'audio') {
                $segundos = max(10, (int) ceil((float) ($r->json()['duration'] ?? 0))); // a Groq cobra no minimo 10 s
            }
            $dia = date('Y-m-d');
            $chave = $dia . '|' . $api . '|' . $recurso . '|' . self::$loja;
            $l = self::$pendente[$chave] ?? [$dia, $api, $recurso, self::$loja, 0, 0, 0, 0, 0];
            $l[4]++;
            $l[5] += $ok ? 0 : 1;
            $l[6] += $entrada;
            $l[7] += $saida;
            $l[8] += $segundos;
            self::$pendente[$chave] = $l;
            if (!self::$noFim) {
                self::$noFim = true;
                self::$gravadoEm = time();
                register_shutdown_function([self::class, 'gravar']);
            } elseif (PHP_SAPI === 'cli' && time() - self::$gravadoEm >= self::INTERVALO) {
                self::gravar();
            }
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Medidor de API: ' . get_class($e));
        }
    }

    /** Grava o que esta em memoria. Rotinas usam conexao propria e curta (a delas pode estar em transacao ou caida). */
    public static function gravar(?PDO $db = null): void
    {
        $linhas = self::$pendente;
        self::$pendente = [];
        self::$gravadoEm = time();
        if ($linhas === []) {
            return;
        }
        try {
            $db ??= PHP_SAPI === 'cli' ? Database::novaConexao() : Database::connect();
            if (!Esquema::tem($db, 'custos_api')) {
                return;
            }
            if ($db->inTransaction()) {
                $db = Database::novaConexao();
            }
            ksort($linhas); // mesma ordem em todos os processos: sem bloqueio cruzado
            $q = $db->prepare('INSERT INTO api_uso (dia, api, recurso, loja, chamadas, erros, entrada, saida, segundos) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE chamadas = chamadas + VALUES(chamadas), erros = erros + VALUES(erros), entrada = entrada + VALUES(entrada), saida = saida + VALUES(saida), segundos = segundos + VALUES(segundos)');
            foreach ($linhas as $l) {
                $q->execute($l);
            }
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Medidor de API nao gravou: ' . get_class($e));
        }
    }

    /** @param array<mixed>|string|null $corpo @return array{0:string,1:string} api e recurso */
    private static function identificar(string $url, array|string|null $corpo): array
    {
        $casa = static fn (string $base): bool => $base !== '' && str_starts_with($url, rtrim($base, '/'));
        $modelo = static fn (mixed $m): string => is_string($m) && preg_match('~\A[A-Za-z0-9._/:-]{1,80}\z~', $m) === 1 ? $m : 'outro';
        if (str_ends_with($url, '/audio/transcriptions')) {
            return ['audio', $modelo(is_string($corpo) && preg_match('/name="model"\r\n\r\n([^\r]{1,80})\r\n/', substr($corpo, 0, 2000), $m) === 1 ? $m[1] : null)];
        }
        foreach (['gemini' => 'https://generativelanguage.googleapis.com', 'groq' => 'https://api.groq.com'] as $ia => $base) {
            if ($casa(Config::get('BOT_IA_URL_' . strtoupper($ia), $base))) {
                return [$ia, $modelo(is_array($corpo) ? ($corpo['model'] ?? null) : null)];
            }
        }
        if ($casa('https://graph.facebook.com')) {
            $texto = is_array($corpo) && str_ends_with($url, '/messages') ? (string) ($corpo['type'] ?? '') : '';
            // So o codigo de acesso sai da conta da plataforma; as mensagens das lojas a Meta cobra de cada loja.
            return ['meta', match (true) {
                $texto === '' => 'consulta',
                $texto === 'template' && !str_starts_with((string) ($corpo['template']['name'] ?? ''), 'deliveryzim_v') => 'codigo',
                default => 'mensagem_loja',
            }];
        }
        foreach ([['google_rotas', 'https://routes.googleapis.com'], ['ifood', Config::get('IFOOD_BASE_URL', 'https://merchant-api.ifood.com.br')],
            ['asaas', Config::get('ASAAS_URL_PRODUCAO', 'https://api.asaas.com')], ['asaas', Config::get('ASAAS_URL_SANDBOX', 'https://api-sandbox.asaas.com')],
            ['fiscal', 'https://www.apinext.com.br'], ['waha', Config::get('WAHA_URL')]] as [$api, $base]) {
            if ($casa($base)) {
                return [$api, 'geral'];
            }
        }
        if (str_contains($url, '/3rdparty/v1')) {
            return ['sms', 'geral'];
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_match('/\A[a-z0-9.-]{1,80}\z/', $host) === 1 ? $host : 'outro';
        return [preg_match('/viacep|brasilapi|nominatim|ibge/', $host) === 1 ? 'enderecos' : 'outras', $host];
    }
}
