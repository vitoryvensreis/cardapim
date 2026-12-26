<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Repositories\SuporteRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Email\Mailer;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Numero;
use PDO;
use Throwable;

/**
 * Custos das APIs (painel do adm): uso medido x precos do mes = custo ESTIMADO em reais. A cobranca real e a do provedor.
 * Precos valem a partir do mes em que foram salvos; meses anteriores mantem os precos deles.
 */
final class CustosApi
{
    /** api => [nome, icone, o que faz, como cobra] */
    public const APIS = [
        'gemini' => ['Gemini', 'sparkles', 'Responde os clientes no bot do WhatsApp', 'tokens'],
        'groq' => ['Groq', 'zap', 'Assume o bot quando o Gemini falha', 'tokens'],
        'audio' => ['Groq (áudio)', 'volume-2', 'Transcreve os áudios dos clientes', 'horas'],
        'google_rotas' => ['Google Rotas', 'map-pin', 'Mede a distância da entrega pelas ruas', 'mil'],
        'meta' => ['WhatsApp oficial (Meta)', 'message-circle', 'Código de acesso dos clientes', 'unidade'],
        'asaas' => ['Asaas', 'qr-code', 'Recebe assinaturas e faturas da plataforma', 'pagamento'],
        'fiscal' => ['Next Fiscal', 'receipt', 'Emite as notas fiscais', 'mil'],
        'ifood' => ['iFood', 'shopping-bag', 'Pedidos, cardápio e horários', 'mil'],
        'waha' => ['WhatsApp por QR Code', 'message-circle', 'Mensagens pelo seu servidor', 'mil'],
        'sms' => ['SMS', 'smartphone', 'Códigos pelo celular da plataforma', 'mil'],
        'enderecos' => ['Endereços (CEP e mapa)', 'map-pin', 'ViaCEP, BrasilAPI, IBGE e Nominatim', 'mil'],
        'outras' => ['Outras', 'plug-zap', 'Serviços ainda sem nome no painel', 'mil'],
    ];
    /** APIs que podem parar sem derrubar pedidos nem login: cada uma tem outro caminho. */
    public const PARAVEIS = [
        'gemini' => 'Parado, o Groq responde no lugar.',
        'groq' => 'Parado, só o Gemini responde. Sem os dois, o bot manda o link do cardápio e chama a equipe.',
        'audio' => 'Parado, o bot pede para o cliente escrever.',
        'google_rotas' => 'Parado, a distância é medida em linha reta, sem custo.',
    ];
    /** Para que serve o gasto: finalidade => [texto, icone, APIs]. Toda API de APIS aparece em uma so. */
    public const FINALIDADES = [
        'atendimento' => ['Responder clientes com o bot', 'sparkles', ['gemini', 'groq', 'audio']],
        'acesso' => ['Enviar códigos de acesso', 'key-round', ['meta', 'sms']],
        'avisos' => ['Enviar mensagens pelo QR Code', 'message-circle', ['waha']],
        'entrega' => ['Calcular a entrega', 'map-pin', ['google_rotas', 'enderecos']],
        'recebimentos' => ['Receber assinaturas e faturas', 'wallet', ['asaas']],
        'notas' => ['Emitir notas fiscais', 'receipt', ['fiscal']],
        'ifood' => ['Integrar com o iFood', 'shopping-bag', ['ifood']],
        'outras' => ['Outros serviços', 'plug-zap', ['outras']],
    ];
    /** Por que cada API cobra, em linguagem simples. */
    public const PORQUES = [
        'gemini' => 'A cada resposta, o bot lê a conversa e o cardápio e escreve o texto. O Google cobra pelo que ele lê e pelo que ele escreve.',
        'groq' => 'Entra no lugar do Gemini quando ele falha. Também cobra pelo que o bot lê e escreve.',
        'audio' => 'O cliente mandou áudio e ele virou texto para o bot entender. A cobrança é pelo tempo, com mínimo de 10 segundos por áudio.',
        'google_rotas' => 'O sistema mediu a distância da loja até o cliente para achar a taxa de entrega. Cada medição conta uma vez.',
        'meta' => 'Um cliente pediu para entrar no cardápio e recebeu o código pelo WhatsApp oficial. A Meta cobra por código entregue.',
        'asaas' => 'Uma loja pagou a assinatura ou uma fatura. O Asaas cobra uma tarifa por pagamento recebido.',
        'fiscal' => 'O sistema emitiu ou consultou notas fiscais das lojas.',
        'ifood' => 'O sistema busca pedidos novos e atualiza cardápio e horários no iFood o tempo todo.',
        'waha' => 'Mensagens das lojas e conferência das conexões, a cada minuto. Roda no seu servidor, por isso não há cobrança por mensagem.',
        'sms' => 'O código de acesso foi por SMS, pelo chip do celular da plataforma.',
        'enderecos' => 'Busca de endereço pelo CEP e posição no mapa. São serviços gratuitos.',
        'outras' => 'Serviços que o sistema usou e que ainda não têm nome no painel.',
    ];
    private const IAS = ['gemini', 'groq', 'audio'];
    /** Precos publicos conferidos em 23/12/2026. item => [moeda, valor, valor de saida, franquia por mes] */
    private const PADRAO = [
        'gemini:gemini-3.1-flash-lite' => ['USD', 0.25, 1.5, 0],
        'gemini:gemini-3.5-flash-lite' => ['USD', 0.3, 2.5, 0],
        'gemini:gemini-2.5-flash-lite' => ['USD', 0.1, 0.4, 0],
        'gemini:gemini-3-flash-preview' => ['USD', 0.5, 3.0, 0],
        'groq:openai/gpt-oss-120b' => ['USD', 0.33, 0.71, 0],
        'groq:openai/gpt-oss-20b' => ['USD', 0.17, 0.36, 0],
        'audio:whisper-large-v3' => ['USD', 0.111, 0, 0],
        'audio:whisper-large-v3-turbo' => ['USD', 0.04, 0, 0],
        'google_rotas:geral' => ['USD', 5.0, 0, 10000],
        'meta:codigo' => ['BRL', 0.035, 0, 0],
        // Quem paga e a loja: so para estimar no relatorio de envios. Tabela da Meta para o Brasil desde 01/10/2026.
        'meta:mensagem' => ['BRL', 0.035, 0, 0],
        'meta:marketing' => ['BRL', 0.3217, 0, 0],
    ];
    /** Itens que aparecem na tela de precos mesmo sem uso. */
    private const SEMPRE = ['gemini:gemini-3.1-flash-lite', 'groq:openai/gpt-oss-120b', 'audio:whisper-large-v3', 'audio:whisper-large-v3-turbo', 'google_rotas:geral', 'meta:codigo', 'meta:mensagem', 'meta:marketing', 'asaas:pix', 'asaas:boleto', 'asaas:credit_card'];
    /** Uso sem custo para a plataforma: a Meta cobra da loja; consultas sao gratis. */
    private const DE_GRACA = ['meta:mensagem_loja', 'meta:consulta', 'asaas:geral'];
    private const DOLAR = 5.6568;
    private const CHAVE = 'api_custos';
    private const CHAVE_AVISOS = 'api_custos_avisos';

    /** @var array<string,array{0:int,1:array<string,mixed>}> */
    private static array $cache = [];

    public function __construct(private readonly PDO $db)
    {
    }

    public function disponivel(): bool
    {
        return Esquema::tem($this->db, 'custos_api');
    }

    /* ---------- Controle (usado pelo bot e pela entrega) ---------- */

    /** A API pode ser usada agora? Qualquer falha aqui responde sim: o painel de custos nunca derruba o atendimento. */
    public static function liberada(PDO $db, string $api, int $loja = 0): bool
    {
        try {
            $c = new self($db);
            if (!$c->disponivel()) {
                return true;
            }
            $config = $c->config();
            if (in_array($api, $config['desligadas'], true)) {
                return false;
            }
            $limite = (float) ($config['limites'][$api] ?? 0);
            $parar = $limite > 0 && in_array($api, $config['parar'], true);
            $daLoja = $loja > 0 && in_array($api, self::IAS, true) ? (float) ($config['lojas'][$loja] ?? $config['loja']) : 0.0;
            if (!$parar && $daLoja <= 0) {
                return true;
            }
            $mes = $c->mesAtual();
            return !($parar && $mes['apis'][$api]['custo'] >= $limite) && !($daLoja > 0 && ($mes['lojas'][$loja]['ia'] ?? 0.0) >= $daLoja);
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Custos das APIs: ' . get_class($e));
            return true;
        }
    }

    /** Resumo do mes, refeito no maximo a cada 20 s no mesmo processo. @return array<string,mixed> */
    private function mesAtual(): array
    {
        $mes = date('Y-m');
        if (!isset(self::$cache[$mes]) || self::$cache[$mes][0] < time() - 20) {
            self::$cache = [$mes => [time(), $this->resumo($mes)]];
        }
        return self::$cache[$mes][1];
    }

    public static function esquecer(): void
    {
        self::$cache = [];
    }

    /** @return array{limites:array<string,string>, parar:list<string>, desligadas:list<string>, loja:string, lojas:array<int,string>} */
    public function config(): array
    {
        $c = $this->ler(self::CHAVE);
        return ['limites' => is_array($c['limites'] ?? null) ? $c['limites'] : [], 'parar' => array_values((array) ($c['parar'] ?? [])), 'desligadas' => array_values((array) ($c['desligadas'] ?? [])),
            'loja' => (string) ($c['loja'] ?? '0'), 'lojas' => is_array($c['lojas'] ?? null) ? $c['lojas'] : []];
    }

    /* ---------- Conta do mes ---------- */

    /**
     * @return array{mes:string, variavel:float, fixo:float, total:float, previsao:float, chamadas:int, erros:int, apis:array<string,array<string,mixed>>,
     *   itens:array<string,array<string,mixed>>, lojas:array<int,array{custo:float, ia:float, chamadas:int, apis:array<string,float>}>, dias:array<string,float>, linhas:list<array<string,mixed>>, sem_preco:list<string>}
     */
    public function resumo(string $mes): array
    {
        $precos = $this->precos($mes);
        $meta = $this->daMeta($mes, $precos['cambio']['valor']);
        $linhas = [...self::semRepetir($this->uso($mes), $meta), ...$meta['linhas'], ...$this->pagamentos($mes)];
        $itens = [];
        foreach ($linhas as &$l) {
            $l['item'] = $l['api'] . ':' . $l['recurso'];
            $l['bruto'] = $l['informado'] ?? self::custo($l, $precos[$l['item']] ?? null, $precos['cambio']['valor'], $precos['acrescimo']['valor']);
            $l['quantidade'] = $l['volume'] ?? self::quantidade($l);
            $i = &$itens[$l['item']];
            $i ??= ['api' => $l['api'], 'recurso' => $l['recurso'], 'chamadas' => 0, 'erros' => 0, 'entrada' => 0, 'saida' => 0, 'segundos' => 0, 'quantidade' => 0, 'bruto' => 0.0, 'custo' => 0.0];
            foreach (['chamadas', 'erros', 'entrada', 'saida', 'segundos', 'quantidade', 'bruto'] as $k) {
                $i[$k] += $l[$k];
            }
            unset($i);
        }
        unset($l);
        $semPreco = [];
        foreach ($itens as $nome => &$i) {
            // A franquia gratis do mes e dividida entre todos os usos, na proporcao de cada um.
            $franquia = (int) ($precos[$nome]['franquia'] ?? 0);
            $i['franquia'] = $franquia;
            $i['cobrado'] = $i['quantidade'] > 0 ? max(0, $i['quantidade'] - $franquia) / $i['quantidade'] : 0.0;
            $i['custo'] = $i['bruto'] * $i['cobrado'];
            if (!isset($precos[$nome]) && (in_array($i['api'], self::IAS, true) || ($i['api'] === 'asaas' && $i['quantidade'] > 0))) {
                $semPreco[] = $nome;
            }
        }
        unset($i);
        $apis = [];
        foreach (array_keys(self::APIS) as $api) {
            $apis[$api] = ['custo' => 0.0, 'fixo' => (float) ($precos['fixo:' . $api]['valor'] ?? 0), 'chamadas' => 0, 'erros' => 0, 'entrada' => 0, 'saida' => 0, 'segundos' => 0, 'quantidade' => 0];
        }
        foreach ($itens as $i) {
            foreach (['custo', 'quantidade', 'chamadas', 'erros', 'entrada', 'saida', 'segundos'] as $k) {
                $apis[$i['api']][$k] += $i[$k];
            }
        }
        $lojas = [];
        $dias = [];
        foreach ($linhas as &$l) {
            $l['custo'] = $l['bruto'] * $itens[$l['item']]['cobrado'];
            $dias[$l['dia']] = ($dias[$l['dia']] ?? 0.0) + $l['custo'];
            $x = &$lojas[(int) $l['loja']];
            $x ??= ['custo' => 0.0, 'ia' => 0.0, 'chamadas' => 0, 'apis' => []];
            $x['custo'] += $l['custo'];
            $x['ia'] += in_array($l['api'], self::IAS, true) ? $l['custo'] : 0.0;
            $x['chamadas'] += $l['chamadas'];
            $x['apis'][$l['api']] = ($x['apis'][$l['api']] ?? 0.0) + $l['custo'];
            unset($x);
        }
        unset($l);
        uasort($lojas, static fn (array $a, array $b): int => [$b['custo'], $b['chamadas']] <=> [$a['custo'], $a['chamadas']]);
        $variavel = array_sum(array_column($apis, 'custo'));
        $fixo = array_sum(array_column($apis, 'fixo'));
        return ['mes' => $mes, 'variavel' => $variavel, 'fixo' => $fixo, 'total' => $variavel + $fixo, 'previsao' => self::previsao($mes, $variavel, array_keys($dias)) + $fixo,
            'chamadas' => array_sum(array_column($apis, 'chamadas')), 'erros' => array_sum(array_column($apis, 'erros')), 'apis' => $apis, 'itens' => $itens, 'lojas' => $lojas, 'dias' => $dias, 'linhas' => $linhas, 'sem_preco' => $semPreco,
            'meta' => ['de' => $meta['de'], 'ate' => $meta['ate'], 'erro' => $meta['erro'], 'certo' => $meta['certo'], 'lojas' => $meta['lojas']]];
    }

    /**
     * Custo informado pela Meta neste mes. Linhas = conta da plataforma, nos dias ja fechados; lojas = o que cada loja paga direto a Meta.
     * @return array{linhas:list<array<string,mixed>>, de:?string, ate:?string, erro:?string, certo:?string, lojas:array<int,array{custo:float, volume:int, gratis:int}>}
     */
    private function daMeta(string $mes, float $cambio): array
    {
        $r = ['linhas' => [], 'de' => null, 'ate' => null, 'erro' => null, 'certo' => null, 'lojas' => []];
        if (!Esquema::tem($this->db, 'envios')) {
            return $r;
        }
        $s = (new CustosMeta($this->db))->situacao()[0] ?? null;
        $r['erro'] = $s['erro'] ?? null;
        $r['certo'] = $s['certo'] ?? null;
        $q = $this->db->prepare('SELECT dia, loja, categoria, cobranca, moeda, custo, volume FROM meta_custos WHERE dia BETWEEN ? AND ? ORDER BY dia');
        $q->execute([$mes . '-01', date('Y-m-t', (int) strtotime($mes . '-01'))]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $reais = match ($l['moeda']) {
                'BRL' => (float) $l['custo'],
                'USD' => (float) $l['custo'] * $cambio,
                default => null,
            };
            if ($reais === null) {
                $r['erro'] = 'A conta da Meta usa a moeda ' . $l['moeda'] . ', que o painel ainda não converte.';
            } elseif ((int) $l['loja'] > 0) {
                $x = &$r['lojas'][(int) $l['loja']];
                $x ??= ['custo' => 0.0, 'volume' => 0, 'gratis' => 0];
                $x['custo'] += $reais;
                $x['volume'] += (int) $l['volume'];
                $x['gratis'] += $l['cobranca'] === 'regular' ? 0 : (int) $l['volume'];
                unset($x);
            } elseif (($s['ate'] ?? null) !== null && $l['dia'] <= $s['ate']) {
                $r['linhas'][] = ['dia' => $l['dia'], 'api' => 'meta', 'recurso' => 'informado_' . ($l['cobranca'] === 'regular' ? $l['categoria'] : 'gratis'), 'loja' => 0, 'chamadas' => 0, 'erros' => 0,
                    'entrada' => 0, 'saida' => 0, 'segundos' => 0, 'valor' => 0.0, 'volume' => (int) $l['volume'], 'informado' => $reais];
            }
        }
        // Conta sem nenhuma mensagem no mes: a Meta pode nao ter fechado ainda, entao segue a estimativa.
        if ($r['linhas'] !== []) {
            $r['de'] = max($mes . '-01', (string) $s['de']);
            $r['ate'] = min(date('Y-m-t', (int) strtotime($mes . '-01')), (string) $s['ate']);
        }
        return $r;
    }

    /** Nos dias que a Meta ja informou, a estimativa dos codigos sai da conta (as chamadas continuam contadas). @param list<array<string,mixed>> $uso @param array<string,mixed> $meta @return list<array<string,mixed>> */
    private static function semRepetir(array $uso, array $meta): array
    {
        if ($meta['ate'] === null) {
            return $uso;
        }
        return array_map(static fn (array $l): array => $l['api'] === 'meta' && $l['recurso'] === 'codigo' && $l['dia'] >= $meta['de'] && $l['dia'] <= $meta['ate'] ? $l + ['volume' => 0, 'informado' => 0.0] : $l, $uso);
    }

    /** Media por dia desde o primeiro uso do mes, levada ate o ultimo dia. @param list<string> $dias */
    private static function previsao(string $mes, float $variavel, array $dias): float
    {
        if ($mes !== date('Y-m') || $dias === []) {
            return $variavel;
        }
        $hoje = (int) date('j');
        $medidos = max(1, $hoje - (int) substr(min($dias), 8) + 1);
        return $variavel + $variavel / $medidos * ((int) date('t') - $hoje);
    }

    /** @return list<array<string,mixed>> */
    private function uso(string $mes): array
    {
        $q = $this->db->prepare('SELECT dia, api, recurso, loja, chamadas, erros, entrada, saida, segundos FROM api_uso WHERE dia BETWEEN ? AND ? ORDER BY dia');
        $q->execute([$mes . '-01', date('Y-m-t', (int) strtotime($mes . '-01'))]);
        return array_map(static function (array $l): array {
            foreach (['loja', 'chamadas', 'erros', 'entrada', 'saida', 'segundos'] as $k) {
                $l[$k] = (int) $l[$k];
            }
            $l['api'] = isset(self::APIS[$l['api']]) ? $l['api'] : 'outras';
            return $l + ['valor' => 0.0];
        }, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Pagamentos recebidos na conta Asaas da plataforma: a tarifa e por pagamento, nao por chamada. @return list<array<string,mixed>> */
    private function pagamentos(string $mes): array
    {
        $de = $mes . '-01';
        $ate = date('Y-m-d', (int) strtotime($de . ' +1 month'));
        $sql = "SELECT DATE(pago_em) AS dia, LOWER(COALESCE(forma, 'outra')) AS recurso, id_restaurante AS loja, COUNT(*) AS n, SUM(valor) AS valor FROM assinatura_faturas
            WHERE status = 'paga' AND ambiente = 'producao' AND pago_em >= ? AND pago_em < ? GROUP BY 1, 2, 3";
        $dados = [$de, $ate];
        if (Esquema::tem($this->db, 'influenciadores')) {
            $sql .= " UNION ALL SELECT DATE(paga_em), forma, id_restaurante, COUNT(*), SUM(total) FROM influenciador_faturas
                WHERE status = 'paga' AND ambiente = 'producao' AND paga_por IS NULL AND paga_em >= ? AND paga_em < ? GROUP BY 1, 2, 3";
            $dados = [...$dados, $de, $ate];
        }
        $q = $this->db->prepare($sql);
        $q->execute($dados);
        return array_map(static fn (array $l): array => ['dia' => $l['dia'], 'api' => 'asaas', 'recurso' => $l['recurso'], 'loja' => (int) $l['loja'], 'chamadas' => 0, 'erros' => 0, 'entrada' => 0, 'saida' => 0, 'segundos' => 0,
            'pagamentos' => (int) $l['n'], 'valor' => (float) $l['valor']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $l */
    private static function quantidade(array $l): int
    {
        return match (self::APIS[$l['api']][3]) {
            'tokens' => $l['entrada'] + $l['saida'],
            'horas' => $l['segundos'],
            'pagamento' => $l['pagamentos'] ?? 0,
            default => max(0, $l['chamadas'] - $l['erros']),
        };
    }

    /** Custo em reais, sem a franquia. @param array<string,mixed> $l @param array<string,mixed>|null $p */
    private static function custo(array $l, ?array $p, float $cambio, float $acrescimo): float
    {
        if ($p === null) {
            return 0.0;
        }
        $v = match (self::APIS[$l['api']][3]) {
            'tokens' => ($l['entrada'] * $p['valor'] + $l['saida'] * $p['saida']) / 1000000,
            'horas' => $l['segundos'] / 3600 * $p['valor'],
            'pagamento' => ($l['pagamentos'] ?? 0) * $p['valor'] + $l['valor'] * $p['saida'] / 100,
            'unidade' => self::quantidade($l) * $p['valor'],
            default => self::quantidade($l) / 1000 * $p['valor'],
        };
        return $p['moeda'] === 'USD' ? $v * $cambio * (1 + $acrescimo / 100) : $v;
    }

    /**
     * A conta aberta de um item: quanto foi usado, a que preco e quanto deu.
     * @param array<string,mixed> $i item de resumo()['itens'] @param array<string,array<string,mixed>> $precos @return list<array{nome:string, uso:string, preco:string, custo:float}>
     */
    public static function conta(array $i, array $precos): array
    {
        $p = $precos[$i['api'] . ':' . $i['recurso']] ?? null;
        $n = static fn (int $v): string => number_format($v, 0, ',', '.');
        if (str_starts_with($i['recurso'], 'informado_')) {
            return [['nome' => '', 'uso' => $n($i['quantidade']) . ($i['quantidade'] === 1 ? ' mensagem' : ' mensagens'), 'preco' => 'valor informado pela Meta', 'custo' => $i['custo']]];
        }
        if ($p === null) {
            return [];
        }
        $dolar = $p['moeda'] === 'USD';
        $fator = ($dolar ? $precos['cambio']['valor'] * (1 + $precos['acrescimo']['valor'] / 100) : 1) * $i['cobrado'];
        $m = static fn (float $v): string => ($dolar ? 'US$ ' : 'R$ ') . (round($v, 2) === $v ? number_format($v, 2, ',', '.') : self::campo($v));
        $gratis = $i['franquia'] > 0 ? ' (' . $n(min($i['quantidade'], $i['franquia'])) . ' grátis)' : '';
        return match (self::APIS[$i['api']][3]) {
            'tokens' => [
                ['nome' => 'O que o bot leu', 'uso' => $n($i['entrada']) . ' tokens', 'preco' => $m($p['valor']) . ' por milhão', 'custo' => $i['entrada'] * $p['valor'] / 1000000 * $fator],
                ['nome' => 'O que o bot escreveu', 'uso' => $n($i['saida']) . ' tokens', 'preco' => $m($p['saida']) . ' por milhão', 'custo' => $i['saida'] * $p['saida'] / 1000000 * $fator],
            ],
            'horas' => [['nome' => 'Áudio que virou texto', 'uso' => $n($i['segundos']) . ' segundos', 'preco' => $m($p['valor']) . ' por hora', 'custo' => $i['custo']]],
            'pagamento' => [['nome' => '', 'uso' => $n($i['quantidade']) . ($i['quantidade'] === 1 ? ' pagamento' : ' pagamentos'),
                'preco' => $m($p['valor']) . ' cada' . ($p['saida'] > 0 ? ' mais ' . self::campo($p['saida']) . '% do valor' : ''), 'custo' => $i['custo']]],
            'unidade' => $i['quantidade'] === 0 ? [] : [['nome' => '', 'uso' => $n($i['quantidade']) . ($i['quantidade'] === 1 ? ' mensagem' : ' mensagens') . $gratis, 'preco' => $m($p['valor']) . ' cada', 'custo' => $i['custo']]],
            default => [['nome' => '', 'uso' => $n($i['quantidade']) . ' chamadas' . $gratis, 'preco' => $m($p['valor']) . ' por mil', 'custo' => $i['custo']]],
        };
    }

    /* ---------- Precos ---------- */

    /** Preco de cada item neste mes. @return array<string,array{moeda:string, valor:float, saida:float, franquia:int, salvo:bool}> */
    public function precos(string $mes): array
    {
        $p = [];
        $por = static fn (string $moeda, float $valor, float $saida = 0.0, int $franquia = 0, bool $salvo = false): array => ['moeda' => $moeda, 'valor' => $valor, 'saida' => $saida, 'franquia' => $franquia, 'salvo' => $salvo];
        foreach (self::PADRAO as $item => $x) {
            $p[$item] = $por($x[0], (float) $x[1], (float) $x[2], $x[3]);
        }
        $p['cambio'] = $por('BRL', self::DOLAR);
        $p['acrescimo'] = $por('BRL', 0.0);
        // Tarifas da propria conta Asaas, ja consultadas pelo programa de influenciadores (sem nova chamada).
        $tarifas = $this->ler('influenciadores_tarifas');
        foreach (['pix', 'boleto'] as $f) {
            if (is_array($tarifas[$f] ?? null)) {
                $p['asaas:' . $f] = $por('BRL', (float) ($tarifas[$f]['fixo'] ?? 0) / 100, (float) ($tarifas[$f]['percentual'] ?? 0));
            }
        }
        $q = $this->db->prepare('SELECT item, valor, valor_saida, franquia FROM api_precos WHERE mes <= ? ORDER BY mes');
        $q->execute([$mes]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $p[$l['item']] = $por(self::moeda($l['item']), (float) $l['valor'], (float) $l['valor_saida'], (int) $l['franquia'], true);
        }
        return $p;
    }

    /** Provedores de fora cobram em dolar; os daqui, em reais. */
    public static function moeda(string $item): string
    {
        return in_array(strstr($item, ':', true), ['gemini', 'groq', 'audio', 'google_rotas'], true) ? 'USD' : 'BRL';
    }

    /** Itens editaveis: os de sempre e os que apareceram no uso dos ultimos 3 meses. @return array<string,list<string>> api => itens */
    public function itensDePreco(): array
    {
        $itens = array_fill_keys(self::SEMPRE, true);
        $q = $this->db->prepare('SELECT DISTINCT api, recurso FROM api_uso WHERE dia >= ?');
        $q->execute([date('Y-m-01', (int) strtotime(date('Y-m-01') . ' -2 months'))]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $item = $l['api'] . ':' . $l['recurso'];
            if (isset(self::APIS[$l['api']]) && !in_array($item, self::DE_GRACA, true) && $l['recurso'] !== 'outro') {
                $itens[$item] = true;
            }
        }
        $r = [];
        foreach (self::APIS as $api => $x) {
            $r[$api] = array_values(array_filter(array_keys($itens), static fn (string $i): bool => str_starts_with($i, $api . ':')));
        }
        return $r;
    }

    /** @param array<string,mixed> $e */
    public function salvarPrecos(array $e, UsuarioLogado $autor): Resultado
    {
        $mes = date('Y-m');
        $atuais = $this->precos($mes);
        $permitidos = ['cambio', 'acrescimo'];
        foreach ($this->itensDePreco() as $api => $itens) {
            $permitidos = [...$permitidos, 'fixo:' . $api, ...$itens];
        }
        $enviados = is_array($e['p'] ?? null) ? $e['p'] : [];
        $erros = [];
        $novos = [];
        foreach ($permitidos as $item) {
            if (!is_array($enviados[$item] ?? null)) {
                continue;
            }
            $x = $enviados[$item];
            $valor = self::numero($x['valor'] ?? '');
            $saida = self::numero($x['saida'] ?? '');
            $franquia = is_string($x['franquia'] ?? null) ? str_replace(['.', ' '], '', trim($x['franquia'])) : '';
            $franquia = $franquia === '' ? 0 : (preg_match('/\A\d{1,9}\z/', $franquia) === 1 ? (int) $franquia : null);
            if ($valor === null || $saida === null || $franquia === null || ($item === 'cambio' && ($valor < 1 || $valor > 50)) || ($item === 'acrescimo' && $valor > 100)) {
                $erros[$item] = $item === 'cambio' ? 'Informe um valor entre 1 e 50.' : 'Valor inválido.';
                continue;
            }
            $a = $atuais[$item] ?? ['valor' => 0.0, 'saida' => 0.0, 'franquia' => 0];
            if (abs($a['valor'] - $valor) > 0.0000001 || abs($a['saida'] - $saida) > 0.0000001 || $a['franquia'] !== $franquia) {
                $novos[$item] = [$valor, $saida, $franquia, $a];
            }
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os valores destacados. Nada foi salvo.', $erros);
        }
        if ($novos === []) {
            return Resultado::sucesso('Nenhum preço mudou.');
        }
        $q = $this->db->prepare('INSERT INTO api_precos (mes, item, valor, valor_saida, franquia) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor), valor_saida = VALUES(valor_saida), franquia = VALUES(franquia)');
        $texto = [];
        $this->db->beginTransaction();
        try {
            foreach ($novos as $item => [$valor, $saida, $franquia, $a]) {
                $q->execute([$mes, $item, sprintf('%.6F', $valor), sprintf('%.6F', $saida), $franquia]);
                $texto[] = $item . ': ' . self::campo($a['valor']) . ' para ' . self::campo($valor);
            }
            $this->db->commit();
        } catch (Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
        self::esquecer();
        Auditoria::registrar($autor, 'Custos das APIs: preços', mb_substr(implode('; ', $texto), 0, 900));
        return Resultado::sucesso('Preços salvos. Valem de ' . date('m/Y') . ' em diante.');
    }

    /* ---------- Limites ---------- */

    /** @param array<string,mixed> $e */
    public function salvarLimites(array $e, UsuarioLogado $autor): Resultado
    {
        $c = $this->config();
        $erros = [];
        $limites = [];
        foreach (['total', ...array_keys(self::APIS)] as $k) {
            $v = is_string($e['limite'][$k] ?? null) ? trim($e['limite'][$k]) : '';
            $d = $v === '' ? '0.00' : Numero::dinheiroParaDecimal($v);
            if ($d === null) {
                $erros[$k] = 'Valor inválido.';
            } elseif ((float) $d > 0) {
                $limites[$k] = $d;
            }
        }
        $loja = is_string($e['limite_loja'] ?? null) ? trim($e['limite_loja']) : '';
        $loja = $loja === '' ? '0.00' : Numero::dinheiroParaDecimal($loja);
        if ($loja === null) {
            $erros['loja'] = 'Valor inválido.';
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os valores destacados. Nada foi salvo.', $erros);
        }
        $marcados = static fn (string $campo): array => array_values(array_filter(array_keys(self::PARAVEIS), static fn (string $a): bool => is_array($e[$campo] ?? null) && ($e[$campo][$a] ?? '') === '1'));
        $this->gravar(self::CHAVE, ['limites' => $limites, 'parar' => $marcados('parar'), 'desligadas' => array_values(array_diff(array_keys(self::PARAVEIS), $marcados('ligada'))), 'loja' => $loja] + $c);
        Auditoria::registrar($autor, 'Custos das APIs: limites', 'Limites: ' . ($limites === [] ? 'nenhum' : implode(', ', array_map(static fn (string $k, string $v): string => $k . ' ' . Numero::reais($v), array_keys($limites), $limites)))
            . '. Por loja: ' . Numero::reais($loja) . '. Param no limite: ' . (implode(', ', $marcados('parar')) ?: 'nenhuma') . '. Desligadas: ' . (implode(', ', array_diff(array_keys(self::PARAVEIS), $marcados('ligada'))) ?: 'nenhuma') . '.');
        return Resultado::sucesso('Limites salvos.');
    }

    public function salvarLimiteDaLoja(int $id, string $valor, UsuarioLogado $autor): Resultado
    {
        $q = $this->db->prepare('SELECT nome FROM restaurantes WHERE id = ?');
        $q->execute([$id]);
        $nome = $q->fetchColumn();
        $d = trim($valor) === '' ? '' : Numero::dinheiroParaDecimal($valor);
        if ($nome === false || $d === null) {
            return Resultado::falha($nome === false ? 'Loja não encontrada.' : 'Valor inválido.');
        }
        $c = $this->config();
        unset($c['lojas'][$id]);
        if ($d !== '') {
            $c['lojas'][$id] = $d;
        }
        $this->gravar(self::CHAVE, $c);
        Auditoria::registrar($autor, 'Custos das APIs: limite da loja', $nome . ': ' . ($d === '' ? 'volta ao limite geral' : ((float) $d > 0 ? Numero::reais($d) : 'sem limite')) . '.');
        return Resultado::sucesso('Limite de ' . $nome . ' salvo.');
    }

    /** E-mail aos administradores quando um limite chega a 80% e a 100% (uma vez por mes cada). Devolve quantos avisos sairam. */
    public function avisar(): int
    {
        if (!$this->disponivel()) {
            return 0;
        }
        $c = $this->config();
        if ($c['limites'] === [] && (float) $c['loja'] <= 0 && $c['lojas'] === []) {
            return 0;
        }
        $mes = date('Y-m');
        $r = $this->resumo($mes);
        $feitos = $this->ler(self::CHAVE_AVISOS);
        $feitos = ($feitos['mes'] ?? '') === $mes && is_array($feitos['itens'] ?? null) ? $feitos['itens'] : [];
        $avisos = [];
        foreach ($this->alertas($r, $c) as $a) {
            // O valor do limite entra na chave: aumentou o limite, volta a avisar.
            $chave = $a['chave'] . '|' . $a['nivel'] . '|' . $a['limite'];
            if (!isset($feitos[$chave])) {
                $feitos[$chave] = 1;
                $avisos[] = $a['texto'];
            }
        }
        if ($avisos === []) {
            return 0;
        }
        $this->gravar(self::CHAVE_AVISOS, ['mes' => $mes, 'itens' => $feitos]);
        foreach ((new SuporteRepository($this->db))->emailsAdministradores() as $email) {
            Mailer::agendar($email, 'Custos das APIs: limite do mês · ' . marca(), "Olá!\n\n" . implode("\n", $avisos) . "\n\nVeja em Painel > Custos das APIs.\nOs valores são estimados pelo uso; a cobrança certa é a do provedor.\n");
        }
        return count($avisos);
    }

    /** Limites em 80% ou mais. @param array<string,mixed> $r @param array<string,mixed> $c @return list<array{chave:string, nivel:int, limite:string, texto:string}> */
    public function alertas(array $r, array $c): array
    {
        $saida = [];
        $ver = static function (string $chave, string $nome, float $gasto, string $limite, string $efeito) use (&$saida): void {
            if ((float) $limite <= 0 || $gasto < (float) $limite * 0.8) {
                return;
            }
            $passou = $gasto >= (float) $limite;
            $saida[] = ['chave' => $chave, 'nivel' => $passou ? 100 : 80, 'limite' => $limite,
                'texto' => $nome . ' ' . ($passou ? 'chegou ao limite' : 'passou de 80% do limite') . ': ' . self::reais($gasto) . ' de ' . self::reais((float) $limite) . '.' . ($passou ? ' ' . $efeito : '')];
        };
        $ver('total', 'O gasto do mês', $r['total'], (string) ($c['limites']['total'] ?? '0'), 'Nada foi parado: este limite só avisa.');
        foreach (self::APIS as $api => [$nome]) {
            $ver($api, $nome, $r['apis'][$api]['custo'], (string) ($c['limites'][$api] ?? '0'), in_array($api, $c['parar'], true) ? self::PARAVEIS[$api] : 'Nada foi parado.');
        }
        $nomes = $this->nomes(array_keys($r['lojas']));
        foreach ($r['lojas'] as $id => $l) {
            if ($id > 0) {
                $ver('loja' . $id, 'O bot de ' . ($nomes[$id] ?? 'loja ' . $id), $l['ia'], (string) ($c['lojas'][$id] ?? $c['loja']), 'O bot desta loja manda o link do cardápio e chama a equipe até o mês virar.');
            }
        }
        return $saida;
    }

    /* ---------- Apoio ---------- */

    /** @param list<int> $ids @return array<int,string> */
    public function nomes(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $q = $this->db->prepare('SELECT id, nome FROM restaurantes WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute($ids);
        return array_map('strval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Dia em que a contagem comecou (o historico da IA vem de antes). */
    public function desde(): string
    {
        $q = $this->db->query("SELECT valor FROM configuracoes WHERE chave = 'api_custos_desde'");
        return (string) ($q->fetchColumn() ?: date('Y-m-d'));
    }

    public static function reais(float $v): string
    {
        return $v > 0 && $v < 0.01 ? 'menos de R$ 0,01' : 'R$ ' . number_format($v, 2, ',', '.');
    }

    /** Numero para o campo: sem zeros sobrando. */
    public static function campo(float $v): string
    {
        return rtrim(rtrim(number_format($v, 6, ',', ''), '0'), ',');
    }

    /** "0,25" ou "0.25", ate 6 casas. '' = 0; invalido = null */
    private static function numero(mixed $t): ?float
    {
        $t = is_string($t) ? trim(str_replace(['R$', 'US$', ' '], '', $t)) : '';
        if (str_contains($t, ',')) {
            $t = str_replace(['.', ','], ['', '.'], $t);
        }
        return $t === '' ? 0.0 : (preg_match('/\A\d{1,7}(\.\d{1,6})?\z/', $t) === 1 ? (float) $t : null);
    }

    /** @return array<string,mixed> */
    private function ler(string $chave): array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $q->execute([$chave]);
        $d = json_decode((string) $q->fetchColumn(), true);
        return is_array($d) ? $d : [];
    }

    /** @param array<string,mixed> $valor */
    private function gravar(string $chave, array $valor): void
    {
        $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', 'Custos das APIs (painel do adm)') ON DUPLICATE KEY UPDATE valor = VALUES(valor)")
            ->execute([$chave, json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        self::esquecer();
    }
}
