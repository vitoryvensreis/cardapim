<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\ErroHttp;

/** Custo e quantidade que a propria Meta informa por conta do WhatsApp (campo pricing_analytics). Valores aproximados: a fatura e a da Meta. */
final class MetaCustosApi
{
    public function __construct(private readonly ClienteHttp $http = new ClienteHttp(15))
    {
    }

    /** @return array{moeda:string, pontos:list<array{inicio:int, numero:?string, categoria:string, cobranca:string, volume:int, custo:float}>} */
    public function consultar(string $waba, string $token, int $de, int $ate): array
    {
        if (!MetaRestauranteApi::idValido($waba) || $token === '') {
            throw new IntegracaoErro('Falta o número da conta (WABA) ou a chave de acesso da Meta.');
        }
        $campos = 'currency,pricing_analytics.start(' . $de . ').end(' . $ate . ').granularity(DAILY).metric_types(COST,VOLUME).dimensions(PHONE,PRICING_CATEGORY,PRICING_TYPE)';
        try {
            $r = $this->http->enviar('GET', 'https://graph.facebook.com/' . MetaRestauranteApi::VERSAO . '/' . $waba . '?fields=' . $campos, ['Authorization' => 'Bearer ' . $token]);
        } catch (ErroHttp $e) {
            throw new IntegracaoErro('A Meta não respondeu. O sistema tenta de novo sozinho.', 0, $e);
        }
        $d = $r->json();
        if (!$r->ok() || !is_array($d) || isset($d['error'])) {
            $codigo = (int) ($d['error']['code'] ?? 0);
            throw new IntegracaoErro(match (true) {
                $codigo === 190 => 'A chave de acesso da Meta venceu ou foi retirada.',
                $codigo === 10 || $codigo === 100 || ($codigo >= 200 && $codigo < 300) => 'A chave de acesso não pode ver os custos desta conta. Ela precisa da permissão whatsapp_business_management e de acesso à conta do WhatsApp.',
                default => 'A Meta não informou os custos agora (código ' . ($codigo ?: $r->status) . ').',
            });
        }
        return self::ler($d);
    }

    /** @param array<string,mixed> $d @return array{moeda:string, pontos:list<array{inicio:int, numero:?string, categoria:string, cobranca:string, volume:int, custo:float}>} */
    public static function ler(array $d): array
    {
        $moeda = strtoupper((string) ($d['currency'] ?? ''));
        $pontos = [];
        $semCusto = false;
        foreach ((array) ($d['pricing_analytics']['data'] ?? []) as $grupo) {
            foreach ((array) ($grupo['data_points'] ?? []) as $p) {
                if (!is_array($p) || !is_numeric($p['start'] ?? null)) {
                    continue;
                }
                $semCusto = $semCusto || !is_numeric($p['cost'] ?? null);
                $pontos[] = ['inicio' => (int) $p['start'], 'numero' => isset($p['phone_number']) ? (string) preg_replace('/\D+/', '', (string) $p['phone_number']) : null,
                    'categoria' => self::termo($p['pricing_category'] ?? null), 'cobranca' => self::termo($p['pricing_type'] ?? null),
                    'volume' => max(0, (int) ($p['volume'] ?? 0)), 'custo' => max(0.0, (float) ($p['cost'] ?? 0))];
            }
        }
        if ($semCusto) {
            throw new IntegracaoErro('A Meta informou só a quantidade desta conta, sem o custo. Isso acontece quando quem paga é outra empresa.');
        }
        if (preg_match('/\A[A-Z]{3}\z/', $moeda) !== 1) {
            throw new IntegracaoErro('A Meta não informou a moeda desta conta.');
        }
        return ['moeda' => $moeda, 'pontos' => $pontos];
    }

    private static function termo(mixed $v): string
    {
        return is_string($v) && preg_match('/\A[A-Za-z_]{2,40}\z/', $v) === 1 ? strtolower($v) : 'outra';
    }
}
