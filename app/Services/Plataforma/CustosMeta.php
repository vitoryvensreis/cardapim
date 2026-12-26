<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaCustosApi;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use Throwable;

/**
 * Traz da Meta o custo do WhatsApp oficial (tabela meta_custos): a conta da plataforma (loja 0, paga por ela) e a de cada
 * loja conectada (paga pela loja). Roda no vigia, cada conta a cada 6 horas, e no botao "Atualizar agora".
 */
final class CustosMeta
{
    private const CHAVE = 'meta_custos';
    private const INTERVALO = 6 * 3600;
    /** A Meta ainda corrige os ultimos dias: cada consulta refaz esta janela. */
    private const JANELA_DIAS = 35;
    private const PRIMEIRA_DIAS = 90;
    /** Os dias mais novos ainda podem estar incompletos na Meta: neles vale a estimativa. */
    private const ESPERA_DIAS = 2;

    public function __construct(private readonly PDO $db, private readonly MetaCustosApi $api = new MetaCustosApi())
    {
    }

    /** @return array<int,array{em:?string, certo:?string, de:?string, ate:?string, erro:?string}> loja => situacao da ultima consulta */
    public function situacao(): array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $q->execute([self::CHAVE]);
        $d = json_decode((string) $q->fetchColumn(), true);
        return is_array($d) ? array_map(static fn (array $c): array => $c + ['em' => null, 'certo' => null, 'de' => null, 'ate' => null, 'erro' => null], array_filter($d, 'is_array')) : [];
    }

    /** Consulta as contas vencidas. Retorna quantas deram certo. */
    public function sincronizar(int $limite = 3, bool $agora = false): int
    {
        if (!Esquema::tem($this->db, 'envios')) {
            return 0;
        }
        $certas = 0;
        $contas = $this->contas();
        $situacao = array_intersect_key($this->situacao(), $contas);
        uksort($contas, static fn (int $a, int $b): int => [$situacao[$a]['em'] ?? '', $a] <=> [$situacao[$b]['em'] ?? '', $b]);
        foreach ($contas as $loja => $conta) {
            $s = $situacao[$loja] ?? ['em' => null, 'certo' => null, 'de' => null, 'ate' => null, 'erro' => null];
            if (!$agora && $s['em'] !== null && strtotime($s['em']) > time() - self::INTERVALO) {
                continue;
            }
            if ($limite-- <= 0) {
                break;
            }
            try {
                $s = $this->conta($loja, $conta, $s);
                $certas++;
            } catch (IntegracaoErro $e) {
                $s['erro'] = $e->getMessage();
            } catch (Throwable $e) {
                $s['erro'] = 'Não foi possível ler os custos desta conta.';
                error_log('[Deliveryzim] Custos da Meta, conta ' . $loja . ': ' . get_class($e));
            }
            $situacao[$loja] = ['em' => date('Y-m-d H:i:s')] + $s;
        }
        $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', 'Custos informados pela Meta: ultima consulta de cada conta') ON DUPLICATE KEY UPDATE valor = VALUES(valor)")
            ->execute([self::CHAVE, json_encode($situacao === [] ? new \stdClass() : $situacao, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        CustosApi::esquecer();
        return $certas;
    }

    public function atualizarAgora(): Resultado
    {
        if ($this->contas() === []) {
            return Resultado::falha('Configure o WhatsApp oficial em Integrações, com o número da conta (WABA), para buscar os custos.');
        }
        $ultima = max([...array_column($this->situacao(), 'em'), '']);
        if ($ultima !== '' && strtotime($ultima) > time() - 60) {
            return Resultado::falha('Acabamos de consultar a Meta. Espere um minuto para tentar de novo.');
        }
        $this->sincronizar(5, true);
        $erro = $this->situacao()[0]['erro'] ?? null;
        return $erro !== null ? Resultado::falha($erro) : Resultado::sucesso('Custos da Meta atualizados.');
    }

    /** @return array<int,array{waba:string, token:string, numero:?string}> */
    private function contas(): array
    {
        $r = [];
        try {
            $otp = (new MetaOtpRepository($this->db))->buscar();
            $waba = (string) ((new MetaWebhookRepository($this->db))->buscar()['waba_id'] ?? '');
            if ($waba !== '' && ($otp['token'] ?? '') !== '') {
                $r[0] = ['waba' => $waba, 'token' => (string) $otp['token'], 'numero' => null];
            }
        } catch (Throwable $e) {
            error_log('[Deliveryzim] Custos da Meta, conta da plataforma: ' . get_class($e));
        }
        if (Esquema::tem($this->db, 'meta_restaurantes')) {
            foreach ($this->db->query('SELECT id_restaurante, waba_id, numero, credenciais FROM meta_restaurantes WHERE credenciais IS NOT NULL AND inscrito = 1')->fetchAll(PDO::FETCH_ASSOC) as $l) {
                try {
                    // A mesma conta pode ter numeros que nao sao desta loja: so o numero dela entra.
                    $r[(int) $l['id_restaurante']] = ['waba' => (string) $l['waba_id'], 'token' => Cripto::decifrar((string) $l['credenciais']), 'numero' => (string) preg_replace('/\D+/', '', (string) $l['numero'])];
                } catch (Throwable) {
                    // autorizacao ilegivel: a tela da loja ja avisa
                }
            }
        }
        return $r;
    }

    /** @param array{waba:string, token:string, numero:?string} $conta @param array<string,?string> $s @return array<string,?string> */
    private function conta(int $loja, array $conta, array $s): array
    {
        $dias = $s['certo'] === null ? self::PRIMEIRA_DIAS : self::JANELA_DIAS;
        $de = (int) strtotime('today -' . $dias . ' days');
        $d = $this->api->consultar($conta['waba'], $conta['token'], $de, time());
        $primeiro = date('Y-m-d', $de + 86400 + 43200); // o primeiro dia da janela pode vir pela metade
        $soma = [];
        foreach ($d['pontos'] as $p) {
            if ($conta['numero'] !== null && $p['numero'] !== null && $p['numero'] !== $conta['numero']) {
                continue;
            }
            // O dia da Meta segue o fuso da conta: o meio do periodo cai sempre no dia certo.
            $dia = date('Y-m-d', $p['inicio'] + 43200);
            if ($dia < $primeiro) {
                continue;
            }
            $k = $dia . '|' . $p['categoria'] . '|' . $p['cobranca'];
            $soma[$k] ??= [$dia, $loja, $p['categoria'], $p['cobranca'], $d['moeda'], 0.0, 0];
            $soma[$k][5] += $p['custo'];
            $soma[$k][6] += $p['volume'];
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM meta_custos WHERE loja = ? AND dia >= ?')->execute([$loja, $primeiro]);
            $q = $this->db->prepare('INSERT INTO meta_custos (dia, loja, categoria, cobranca, moeda, custo, volume) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($soma as $l) {
                $l[5] = sprintf('%.6F', $l[5]);
                $q->execute($l);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['certo' => date('Y-m-d H:i:s'), 'de' => min($s['de'] ?? $primeiro, $primeiro), 'ate' => date('Y-m-d', time() - self::ESPERA_DIAS * 86400), 'erro' => null] + $s;
    }
}
