<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Repositories\LogUserRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Gerencia\FiltrosRelatorios;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Influenciadores\Comissoes;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Services\Influenciadores\Saques;
use Cardapim\Shared\Numero;
use PDO;

/** Painel > Influenciadores: controle total do programa. Acoes de dinheiro pedem a senha do adm de novo. */
final class InfluenciadoresController extends BasePlataforma
{
    private const URL = '/painel/influenciadores';
    public const ABAS = ['resumo' => 'Resumo', 'cadastros' => 'Influenciadores', 'restaurantes' => 'Restaurantes', 'parcerias' => 'Parcerias', 'vendas' => 'Vendas', 'faturas' => 'Faturas', 'repasses' => 'Repasses', 'regras' => 'Regras'];

    public function inicio(): Response
    {
        return $this->entrar() ?? $this->mostrar(is_string($_GET['aba'] ?? null) && isset(self::ABAS[$_GET['aba']]) ? $_GET['aba'] : 'resumo');
    }

    private function mostrar(string $aba, ?Resultado $r = null): Response
    {
        $programa = new Programa($this->db);
        $comissoes = new Comissoes($this->db);
        $busca = is_string($_GET['busca'] ?? null) ? mb_substr($_GET['busca'], 0, 80) : '';
        $mes = $this->mes();
        $dados = match ($aba) {
            'cadastros' => ['lista' => (new Conta($this->db))->listar($busca, is_string($_GET['status'] ?? null) ? $_GET['status'] : '')],
            'restaurantes' => ['lista' => $this->restaurantes($busca)],
            'parcerias' => ['lista' => (new Parcerias($this->db))->todas()],
            'vendas' => ['lista' => $comissoes->extrato(['competencia' => $mes], 1000)],
            'faturas' => ['lista' => (new Faturas($this->db))->todas()],
            'repasses' => ['lista' => (new Saques($this->db))->todos()],
            'resumo' => ['resumo' => $comissoes->resumo(), 'divergencias' => $comissoes->conferir(), 'contestacoes' => $comissoes->extrato(['contestacao' => 'aberta']),
                'pendentes' => (int) $this->db->query("SELECT COUNT(*) FROM influenciadores WHERE status = 'pendente' AND email_confirmado_em IS NOT NULL")->fetchColumn(),
                'saques' => (int) $this->db->query("SELECT COUNT(*) FROM influenciador_saques WHERE status = 'pedido'")->fetchColumn(),
                'comErro' => array_values(array_filter((new Faturas($this->db))->todas(), static fn (array $f): bool => $f['erro'] !== null && $f['status'] !== 'cancelada'))],
            default => ['tarifas' => $programa->tarifas()],
        };
        return $this->tela('plataforma/influenciadores/' . ($aba === 'repasses' ? 'repasses' : 'inicio'), 'influenciadores', 'Influenciadores', $dados + ['aba' => $aba, 'config' => $programa->config(), 'programa' => $programa, 'busca' => $busca, 'mes' => $mes,
            'erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem, 'enviado' => $r !== null ? $_POST : [], 'pageStyles' => ['css/influenciadores.css'], 'pageScripts' => ['js/forms.js', 'js/planos.js']], $r !== null ? 422 : 200);
    }

    public function regras(): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = (new Programa($this->db))->salvarConfig($_POST, $this->usuario);
        return $res->ok ? $this->responder($res, self::URL . '?aba=regras') : $this->mostrar('regras', $res);
    }

    /* ---------- Influenciador ---------- */

    public function influenciador(string $id): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $conta = ctype_digit($id) ? (new Conta($this->db))->buscar((int) $id) : null;
        if ($conta === null) {
            return $this->voltar(self::URL . '?aba=cadastros', 'erro', 'Influenciador não encontrado.');
        }
        $comissoes = new Comissoes($this->db);
        return $this->tela('plataforma/influenciadores/influenciador', 'influenciadores', (string) $conta['nome'], ['c' => $conta, 'parcerias' => (new Parcerias($this->db))->doInfluenciador((int) $id), 'saldo' => $comissoes->saldo((int) $id),
            'vendas' => $comissoes->extrato(['id_influenciador' => (int) $id], 200), 'saques' => (new Saques($this->db))->doInfluenciador((int) $id), 'pageStyles' => ['css/influenciadores.css'], 'pageScripts' => ['js/forms.js']]);
    }

    public function acaoInfluenciador(string $id, string $acao): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $contas = new Conta($this->db);
        $n = ctype_digit($id) ? (int) $id : 0;
        $res = match ($acao) {
            'aprovar' => $contas->mudarStatus($n, 'aprovado', '', $this->usuario),
            'recusar' => $contas->mudarStatus($n, 'recusado', $this->post('motivo'), $this->usuario),
            'bloquear' => $contas->mudarStatus($n, 'bloqueado', $this->post('motivo'), $this->usuario),
            'corrigir' => $this->comSenha(fn (): Resultado => $contas->corrigir($n, $_POST, $this->usuario)),
            default => Resultado::falha('Ação desconhecida.'),
        };
        return $this->responder($res, self::URL . '/pessoas/' . $n);
    }

    /* ---------- Restaurante e parcerias ---------- */

    public function restaurante(string $id): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $q = $this->db->prepare('SELECT id, nome, slug, cnpj, email, status_rest FROM restaurantes WHERE id = ?');
        $q->execute([ctype_digit($id) ? $id : 0]);
        $rest = $q->fetch(PDO::FETCH_ASSOC);
        if ($rest === false) {
            return $this->voltar(self::URL . '?aba=restaurantes', 'erro', 'Restaurante não encontrado.');
        }
        return $this->tela('plataforma/influenciadores/restaurante', 'influenciadores', (string) $rest['nome'], ['rest' => $rest, 'p' => (new Programa($this->db))->programa((int) $id), 'parcerias' => (new Parcerias($this->db))->doRestaurante((int) $id),
            'faturas' => (new Faturas($this->db))->doRestaurante((int) $id), 'config' => (new Programa($this->db))->config(), 'pageStyles' => ['css/influenciadores.css']]);
    }

    public function liberar(string $id): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $q = $this->db->prepare('SELECT 1 FROM restaurantes WHERE id = ?');
        $q->execute([ctype_digit($id) ? $id : 0]);
        $res = $q->fetchColumn() !== false ? (new Programa($this->db))->mudarLiberacao((int) $id, $this->post('liberacao'), $this->usuario) : Resultado::falha('Restaurante não encontrado.');
        return $this->responder($res, $this->post('volta') === 'lista' ? self::URL . '?aba=restaurantes' : self::URL . '/restaurantes/' . (int) $id);
    }

    public function parceria(string $id, ?Resultado $r = null): Response
    {
        if ($r === null && ($bloqueio = $this->entrar())) {
            return $bloqueio;
        }
        $p = ctype_digit($id) ? (new Parcerias($this->db))->buscar((int) $id) : null;
        if ($p === null) {
            return $this->voltar(self::URL . '?aba=parcerias', 'erro', 'Parceria não encontrada.');
        }
        return $this->tela('plataforma/influenciadores/parceria', 'influenciadores', (string) $p['influenciador'], ['p' => $p, 'config' => (new Programa($this->db))->config(), 'erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem, 'enviado' => $r !== null ? $_POST : [],
            'vendas' => (new Comissoes($this->db))->extrato(['id_parceria' => (int) $id], 200), 'pageStyles' => ['css/influenciadores.css'], 'pageScripts' => ['js/forms.js']], $r !== null ? 422 : 200);
    }

    public function salvarParceria(string $id): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = (new Parcerias($this->db))->salvar(null, (int) $id, $_POST, $this->usuario);
        return $res->ok || $res->erros === [] ? $this->responder($res, self::URL . '/parcerias/' . (int) $id) : $this->parceria($id, $res);
    }

    public function acaoParceria(string $id, string $acao): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = $acao === 'ajuste'
            ? $this->comSenha(fn (): Resultado => (new Comissoes($this->db))->ajustar((int) $id, $this->post('sinal'), $this->post('valor'), $this->post('motivo'), $this->usuario))
            : (new Parcerias($this->db))->acao(null, (int) $id, $acao, $this->post('motivo'), $this->usuario);
        return $this->responder($res, self::URL . '/parcerias/' . (int) $id);
    }

    public function decidirContestacao(string $id): Response
    {
        return $this->entrar(true) ?? $this->responder((new Comissoes($this->db))->decidir((int) $id, $this->post('decisao') === 'aceitar', $this->usuario), self::URL);
    }

    /* ---------- Faturas e repasses ---------- */

    public function acaoFatura(string $id, string $acao): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $faturas = new Faturas($this->db);
        $n = (int) $id;
        $res = match ($acao) {
            'prorrogar' => $faturas->prorrogar($n, $this->post('data'), $this->usuario),
            'gerar' => $faturas->gerarDeNovo($n, $this->usuario),
            'paga' => $this->comSenha(fn (): Resultado => $faturas->pagaPorFora($n, $this->post('observacao'), $this->usuario)),
            'cancelar' => $this->comSenha(fn (): Resultado => $faturas->cancelar($n, $this->post('motivo'), $this->usuario)),
            default => Resultado::falha('Ação desconhecida.'),
        };
        return $this->responder($res, self::URL . '?aba=faturas');
    }

    public function acaoSaque(string $id, string $acao): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $saques = new Saques($this->db);
        if ($acao === 'chave') {
            $chave = $saques->chaveCompleta((int) $id, $this->usuario);
            return $chave === null ? $this->voltar(self::URL . '?aba=repasses', 'erro', 'Este saque já foi decidido.')
                : $this->tela('plataforma/influenciadores/repasses', 'influenciadores', 'Influenciadores', ['aba' => 'repasses', 'lista' => $saques->todos(), 'aberta' => (int) $id, 'chave' => $chave, 'pageStyles' => ['css/influenciadores.css'], 'pageScripts' => ['js/planos.js']]);
        }
        $res = match ($acao) {
            'pago' => $this->comSenha(fn (): Resultado => $saques->pagar((int) $id, $this->post('codigo_pix'), $this->usuario)),
            'recusar' => $saques->recusar((int) $id, $this->post('motivo'), $this->usuario),
            default => Resultado::falha('Ação desconhecida.'),
        };
        return $this->responder($res, self::URL . '?aba=repasses');
    }

    /** Planilhas (CSV) para o contador: vendas do mes, faturas ou repasses. */
    public function exportar(string $tipo): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $mes = $this->mes();
        $n = static fn (mixed $v): string => Numero::dinheiroCampo((string) $v);
        [$cabecalho, $linhas] = match ($tipo) {
            'vendas' => [['Data', 'Restaurante', 'Influenciador', 'Cupom', 'Tipo', 'Descrição', 'Venda', 'Comissão', 'Taxa'], array_map(static fn (array $l): array => [$l['criado_em'], $l['restaurante'], $l['influenciador'], $l['codigo'], $l['tipo'], $l['descricao'], $n($l['venda']), $n($l['valor']), $n($l['taxa_plataforma'])], (new Comissoes($this->db))->extrato(['competencia' => $mes], 20000))],
            'faturas' => [['Mês', 'Restaurante', 'Comissões', 'Taxa', 'Tarifa', 'Total', 'Vencimento', 'Situação', 'Paga em'], array_map(static fn (array $f): array => [$f['competencia'], $f['restaurante'], $n($f['comissoes']), $n($f['taxa_plataforma']), $n($f['tarifa']), $n($f['total']), $f['vencimento'], Faturas::STATUS[$f['status']], $f['paga_em'] ?? ''], (new Faturas($this->db))->todas())],
            'repasses' => [['Pedido em', 'Influenciador', 'CPF', 'CNPJ', 'Valor', 'Situação', 'Pago em', 'Código do Pix'], $this->linhasRepasses($n)],
            default => [null, []],
        };
        if ($cabecalho === null) {
            return $this->voltar(self::URL, 'erro', 'Planilha não encontrada.');
        }
        Auditoria::registrar($this->usuario, 'Influenciadores: planilha exportada', $tipo . ' (' . count($linhas) . ' linhas).');
        $saida = fopen('php://temp', 'r+');
        fwrite($saida, "\xEF\xBB\xBF");
        fputcsv($saida, $cabecalho, ';', '"', '');
        foreach ($linhas as $l) {
            fputcsv($saida, array_map(static fn (mixed $c): string => preg_match('/\A-?[\d.]+,\d{2}\z/', (string) $c) === 1 ? (string) $c : FiltrosRelatorios::csvSeguro((string) $c), $l), ';', '"', '');
        }
        rewind($saida);
        return new Response((string) stream_get_contents($saida), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="influenciadores-' . $tipo . ($tipo === 'vendas' ? '-' . $mes : '') . '.csv"', 'Cache-Control' => 'no-store']);
    }

    /** O contador precisa do CPF completo de quem recebeu. @return list<list<string>> */
    private function linhasRepasses(callable $n): array
    {
        $contas = new Conta($this->db);
        return array_map(static function (array $s) use ($contas, $n): array {
            $c = $contas->buscar((int) $s['id_influenciador']) ?? [];
            return [$s['pedido_em'], $s['nome'], \Cardapim\Shared\Validation\Documento::formatarCpf(\Cardapim\Shared\Seguranca\Cripto::decifrar((string) $c['cpf_cifrado'])), $c['cnpj'] !== null ? \Cardapim\Shared\Validation\Documento::formatarCnpj((string) $c['cnpj']) : '',
                $n($s['valor']), Saques::STATUS[$s['status']], $s['status'] === 'pago' ? $s['decidido_em'] : '', $s['codigo_pix'] ?? ''];
        }, (new Saques($this->db))->todos());
    }

    /* ---------- Apoio ---------- */

    /** Dinheiro e identidade pedem a senha do adm de novo. @param callable():Resultado $fazer */
    private function comSenha(callable $fazer): Resultado
    {
        $limite = RateLimiter::padrao(5, 900);
        $chave = 'influenciadores-adm|' . $this->usuario->id;
        if ($limite->excedido($chave)) {
            return Resultado::falha('Muitas tentativas com senha incorreta. Aguarde 15 minutos.');
        }
        $q = $this->db->prepare('SELECT senha_hash FROM `user` WHERE id = ?');
        $q->execute([$this->usuario->id]);
        $senha = is_string($_POST['senha_adm'] ?? null) ? $_POST['senha_adm'] : '';
        if ($senha === '' || strlen($senha) > 1024 || !password_verify($senha, (string) $q->fetchColumn())) {
            $limite->permitir($chave);
            (new LogUserRepository($this->db))->registrar('Influenciadores: ação recusada', 'Senha do administrador incorreta.', $this->usuario->id, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            return Resultado::falha('Senha incorreta. Digite a senha da sua conta de administrador.');
        }
        $limite->limpar($chave);
        return $fazer();
    }

    private function mes(): string
    {
        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', is_string($_GET['mes'] ?? null) ? $_GET['mes'] : '') === 1 ? $_GET['mes'] : date('Y-m');
    }

    /** @return list<array<string,mixed>> */
    private function restaurantes(string $busca): array
    {
        $q = $this->db->prepare("SELECT r.id, r.nome, r.slug, r.cidade, COALESCE(p.liberacao, 'padrao') AS liberacao, COALESCE(p.ativo, 0) AS ativo,
                (SELECT COUNT(*) FROM influenciador_parcerias x WHERE x.id_restaurante = r.id AND x.status = 'ativa') AS parcerias,
                (SELECT COALESCE(SUM(l.valor), 0) FROM influenciador_lancamentos l WHERE l.id_restaurante = r.id) AS comissoes
            FROM restaurantes r LEFT JOIN influenciador_programas p ON p.id_restaurante = r.id WHERE r.nome LIKE ? OR r.slug LIKE ? ORDER BY ativo DESC, r.nome LIMIT 500");
        $like = '%' . addcslashes(trim($busca), '%_\\') . '%';
        $q->execute([$like, $like]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
