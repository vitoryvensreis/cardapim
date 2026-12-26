<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\Response;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Gerencia\FiltrosRelatorios;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\CustosApi;
use Cardapim\Services\Plataforma\CustosMeta;
use Cardapim\Services\Plataforma\EnviosMensagens;

/** Painel > Custos das APIs: uso, custo estimado, precos e limites. So adm_master (BasePlataforma). */
final class CustosController extends BasePlataforma
{
    private const URL = '/painel/custos';
    public const ABAS = ['resumo' => 'Resumo', 'envios' => 'Envios', 'lojas' => 'Por loja', 'limites' => 'Limites', 'precos' => 'Preços'];

    public function inicio(): Response
    {
        return $this->entrar() ?? $this->mostrar(is_string($_GET['aba'] ?? null) && isset(self::ABAS[$_GET['aba']]) ? $_GET['aba'] : 'resumo');
    }

    private function mostrar(string $aba, ?Resultado $r = null): Response
    {
        $c = new CustosApi($this->db);
        if (!$c->disponivel()) {
            return $this->voltar('/painel', 'erro', 'O painel de custos fica pronto em instantes. Tente de novo.');
        }
        $mes = $this->mes();
        $resumo = $c->resumo($mes);
        $config = $c->config();
        $envios = $aba === 'envios' ? $this->envios() : null;
        $ids = [...array_keys($resumo['lojas']), ...array_keys($resumo['meta']['lojas']), ...($envios['lojas'] ?? [])];
        return $this->tela('plataforma/custos/inicio', 'custos', 'Custos das APIs', ['aba' => $aba, 'mes' => $mes, 'r' => $resumo, 'config' => $config, 'desde' => $c->desde(), 'nomes' => $c->nomes($ids), 'envios' => $envios,
            'precosMes' => $c->precos($mes), 'anterior' => $aba === 'resumo' ? $c->resumo(date('Y-m', (int) strtotime($mes . '-01 -1 month')))['total'] : 0.0,
            'alertas' => $mes === date('Y-m') ? $c->alertas($resumo, $config) : [], 'precos' => $c->precos(date('Y-m')), 'itens' => $c->itensDePreco(),
            'erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem, 'enviado' => $r !== null ? $_POST : [], ...$this->arquivos()], $r !== null ? 422 : 200);
    }

    public function api(string $api): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $c = new CustosApi($this->db);
        if (!isset(CustosApi::APIS[$api]) || !$c->disponivel()) {
            return $this->voltar(self::URL, 'erro', 'API não encontrada.');
        }
        $mes = $this->mes();
        $resumo = $c->resumo($mes);
        return $this->tela('plataforma/custos/api', 'custos', CustosApi::APIS[$api][0], ['api' => $api, 'mes' => $mes, 'r' => $resumo, 'precosMes' => $c->precos($mes), 'config' => $c->config(), 'nomes' => $c->nomes([...array_keys($resumo['lojas']), ...array_keys($resumo['meta']['lojas'])]), ...$this->arquivos()]);
    }

    /** Dados da aba Envios; null = a tabela ainda nao foi criada. @return array<string,mixed>|null */
    private function envios(): ?array
    {
        $s = new EnviosMensagens($this->db);
        if (!$s->disponivel()) {
            return null;
        }
        $f = EnviosMensagens::filtros($_GET);
        $resumo = $s->resumo($f);
        $pagina = is_string($_GET['pagina'] ?? null) && ctype_digit($_GET['pagina']) ? (int) substr($_GET['pagina'], 0, 7) : 1;
        $pagina = max(1, min($pagina, (int) ceil($resumo['total'] / EnviosMensagens::POR_PAGINA)));
        return ['filtros' => $f, 'resumo' => $resumo, 'pagina' => $pagina, 'linhas' => $s->pagina($f, $pagina), 'lojas' => $s->lojas()];
    }

    /** Planilha dos envios filtrados, com o telefone completo. */
    public function exportarEnvios(): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $s = new EnviosMensagens($this->db);
        if (!$s->disponivel()) {
            return $this->voltar(self::URL, 'erro', 'Planilha ainda não disponível.');
        }
        $f = EnviosMensagens::filtros($_GET);
        $linhas = $s->planilha($f);
        $nomes = (new CustosApi($this->db))->nomes(array_column($linhas, 'loja'));
        Auditoria::registrar($this->usuario, 'Custos das APIs: envios exportados', $f['de'] . ' a ' . $f['ate'] . ' (' . count($linhas) . ' linhas, com telefone).');
        return $this->csv('envios-' . $f['de'] . '-a-' . $f['ate'], ['Data', 'Hora', 'Loja', 'Telefone', 'Por quê', 'Canal', 'Situação', 'Motivo da falha', 'Cobrança', 'Custo estimado (R$)', 'Quem paga'], array_map(static function (array $l) use ($nomes): array {
            $em = (int) strtotime((string) $l['criado_em']);
            return [date('d/m/Y', $em), date('H:i:s', $em), FiltrosRelatorios::csvSeguro($l['loja'] === 0 ? 'Plataforma' : ($nomes[$l['loja']] ?? 'Loja excluída (' . $l['loja'] . ')')), $l['destino'] === null ? '' : EnviosMensagens::telefone($l['destino'], true),
                $l['motivo_texto'], EnviosMensagens::CANAIS[$l['canal']][0] ?? '', EnviosMensagens::SITUACOES[$l['situacao_chave']][0], $l['erro_texto'] ?? '', $l['custo']['tipo'] === 'pago' ? 'Cobrada' : $l['custo']['texto'],
                number_format($l['custo']['valor'], 4, ',', ''), $l['custo']['tipo'] !== 'pago' ? '' : ($l['canal'] === 'oficial' && $l['loja'] > 0 ? 'Loja' : 'Plataforma')];
        }, $linhas));
    }

    /** Consulta a Meta na hora, sem esperar a rotina. */
    public function atualizarMeta(): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        return $this->responder((new CustosMeta($this->db))->atualizarAgora(), self::URL . '/api/meta');
    }

    public function precos(): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = (new CustosApi($this->db))->salvarPrecos($_POST, $this->usuario);
        return $res->ok ? $this->responder($res, self::URL . '?aba=precos') : $this->mostrar('precos', $res);
    }

    public function limites(): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = (new CustosApi($this->db))->salvarLimites($_POST, $this->usuario);
        return $res->ok ? $this->responder($res, self::URL . '?aba=limites') : $this->mostrar('limites', $res);
    }

    public function loja(string $id): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        return $this->responder((new CustosApi($this->db))->salvarLimiteDaLoja(ctype_digit($id) ? (int) $id : 0, $this->post('limite'), $this->usuario), self::URL . '?aba=lojas');
    }

    /** Planilha do mes: uma linha por dia, API, recurso e loja. */
    public function exportar(): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $c = new CustosApi($this->db);
        if (!$c->disponivel()) {
            return $this->voltar('/painel', 'erro', 'Planilha ainda não disponível.');
        }
        $mes = $this->mes();
        $resumo = $c->resumo($mes);
        $nomes = $c->nomes(array_keys($resumo['lojas']));
        Auditoria::registrar($this->usuario, 'Custos das APIs: planilha exportada', $mes . ' (' . count($resumo['linhas']) . ' linhas).');
        return $this->csv('custos-apis-' . $mes, ['Dia', 'API', 'Recurso', 'Loja', 'Chamadas', 'Erros', 'Tokens de entrada', 'Tokens de saída', 'Segundos de áudio', 'Pagamentos', 'Mensagens cobradas pela Meta', 'Custo (R$)', 'Origem do valor'], array_map(static function (array $l) use ($nomes): array {
            $loja = $l['loja'] === 0 ? 'Plataforma' : ($nomes[$l['loja']] ?? 'Loja excluída (' . $l['loja'] . ')');
            return [$l['dia'], CustosApi::APIS[$l['api']][0], FiltrosRelatorios::csvSeguro((string) $l['recurso']), FiltrosRelatorios::csvSeguro($loja), $l['chamadas'], $l['erros'], $l['entrada'], $l['saida'], $l['segundos'], $l['pagamentos'] ?? 0,
                $l['volume'] ?? 0, number_format($l['custo'], 6, ',', ''), isset($l['informado']) ? 'Informado pela Meta' : 'Estimado'];
        }, $resumo['linhas']));
    }

    /** @param list<string> $titulos @param list<list<mixed>> $linhas */
    private function csv(string $nome, array $titulos, array $linhas): Response
    {
        $saida = fopen('php://temp', 'r+');
        fwrite($saida, "\xEF\xBB\xBF");
        foreach ([$titulos, ...$linhas] as $l) {
            fputcsv($saida, $l, ';', '"', '');
        }
        rewind($saida);
        return new Response((string) stream_get_contents($saida), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $nome . '.csv"', 'Cache-Control' => 'no-store']);
    }

    private function mes(): string
    {
        $m = is_string($_GET['mes'] ?? null) ? $_GET['mes'] : '';
        return preg_match('/\A20\d{2}-(0[1-9]|1[0-2])\z/', $m) === 1 && $m <= date('Y-m') ? $m : date('Y-m');
    }

    /** @return array<string,list<string>> */
    private function arquivos(): array
    {
        return ['pageStyles' => ['css/visao-geral.css', 'css/influenciadores.css', 'css/plataforma-gestao.css', 'css/custos.css'], 'pageScripts' => ['js/forms.js']];
    }
}
