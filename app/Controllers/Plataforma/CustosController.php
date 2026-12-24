<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\Response;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Gerencia\FiltrosRelatorios;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\CustosApi;

/** Painel > Custos das APIs: uso, custo estimado, precos e limites. So adm_master (BasePlataforma). */
final class CustosController extends BasePlataforma
{
    private const URL = '/painel/custos';
    public const ABAS = ['resumo' => 'Resumo', 'lojas' => 'Por loja', 'limites' => 'Limites', 'precos' => 'Preços'];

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
        return $this->tela('plataforma/custos/inicio', 'custos', 'Custos das APIs', ['aba' => $aba, 'mes' => $mes, 'r' => $resumo, 'config' => $config, 'desde' => $c->desde(), 'nomes' => $c->nomes(array_keys($resumo['lojas'])),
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
        return $this->tela('plataforma/custos/api', 'custos', CustosApi::APIS[$api][0], ['api' => $api, 'mes' => $mes, 'r' => $resumo, 'config' => $c->config(), 'nomes' => $c->nomes(array_keys($resumo['lojas'])), ...$this->arquivos()]);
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
        $saida = fopen('php://temp', 'r+');
        fwrite($saida, "\xEF\xBB\xBF");
        fputcsv($saida, ['Dia', 'API', 'Recurso', 'Loja', 'Chamadas', 'Erros', 'Tokens de entrada', 'Tokens de saída', 'Segundos de áudio', 'Pagamentos', 'Custo estimado (R$)'], ';', '"', '');
        foreach ($resumo['linhas'] as $l) {
            $loja = $l['loja'] === 0 ? 'Plataforma' : ($nomes[$l['loja']] ?? 'Loja excluída (' . $l['loja'] . ')');
            fputcsv($saida, [$l['dia'], CustosApi::APIS[$l['api']][0], FiltrosRelatorios::csvSeguro((string) $l['recurso']), FiltrosRelatorios::csvSeguro($loja), $l['chamadas'], $l['erros'], $l['entrada'], $l['saida'], $l['segundos'], $l['pagamentos'] ?? 0, number_format($l['custo'], 6, ',', '')], ';', '"', '');
        }
        rewind($saida);
        return new Response((string) stream_get_contents($saida), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="custos-apis-' . $mes . '.csv"', 'Cache-Control' => 'no-store']);
    }

    private function mes(): string
    {
        $m = is_string($_GET['mes'] ?? null) ? $_GET['mes'] : '';
        return preg_match('/\A20\d{2}-(0[1-9]|1[0-2])\z/', $m) === 1 && $m <= date('Y-m') ? $m : date('Y-m');
    }

    /** @return array<string,list<string>> */
    private function arquivos(): array
    {
        return ['pageStyles' => ['css/visao-geral.css', 'css/influenciadores.css', 'css/custos.css'], 'pageScripts' => ['js/forms.js']];
    }
}
