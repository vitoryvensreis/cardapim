<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\Database;
use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Core\Session;
use Cardapim\Core\View;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Geo\Geocodificador;
use Cardapim\Services\Influenciadores\Comissoes;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Services\Influenciadores\Saques;
use PDO;

/**
 * Site dos influenciadores (docs/architecture/influenciadores.md). Conta e sessao proprias, separadas da equipe.
 * Toda consulta usa o id da sessao: o que nao e da pessoa conectada responde "nao encontrado".
 */
final class ParceirosController
{
    private const LINK_SENHA = 'parceiro_link_senha';

    private PDO $db;
    private Conta $contas;
    private string $base;

    public function __construct()
    {
        $this->db = Database::connect();
        $this->contas = new Conta($this->db);
        $this->base = Programa::base();
    }

    /* ---------- Paginas abertas ---------- */

    public function apresentacao(): Response
    {
        $programa = new Programa($this->db);
        return $this->tela('apresentacao', 'Ganhe com os restaurantes que você indica', ['restaurantes' => count($programa->participantes()), 'config' => $programa->config(),
            'pageDescription' => 'Divulgue cupons de restaurantes e ganhe comissão por venda. Cadastro grátis no ' . marca() . ' Parceiros.', 'noIndex' => Programa::noEnderecoProprio()]);
    }

    public function termos(): Response
    {
        return $this->tela('termos', 'Termos do programa', ['config' => (new Programa($this->db))->config()]);
    }

    public function cep(string $cep): Response
    {
        if (!RateLimiter::padrao(40, 600)->permitir('cep|' . $this->ip())) {
            return Response::json(['erro' => 'Muitas consultas. Digite o endereço.'], 429);
        }
        $achado = (new Geocodificador())->cep($cep);
        if ($achado === null) {
            return Response::json(['erro' => 'CEP não encontrado. Digite o endereço.'], 404);
        }
        unset($achado['latitude'], $achado['longitude']);
        return Response::json($achado);
    }

    public function cadastro(): Response
    {
        return $this->contas->atual() !== null ? $this->ir('/inicio') : $this->formulario('cadastro', 'Cadastro de parceiro');
    }

    public function cadastrar(): Response
    {
        if (!$this->csrf()) {
            return $this->formulario('cadastro', 'Cadastro de parceiro', Resultado::falha('Sua sessão expirou. Envie de novo.'), 419);
        }
        $r = $this->contas->cadastrar($_POST, $this->ip());
        if (!$r->ok) {
            return $this->formulario('cadastro', 'Cadastro de parceiro', $r, 422);
        }
        $entrada = $this->contas->entrar((string) $this->post('usuario'), (string) ($_POST['senha'] ?? ''), $this->ip());
        return $this->ir($entrada->ok ? '/inicio' : '/entrar', Resultado::sucesso('Cadastro feito! Agora confirme seu e-mail.'));
    }

    public function entrar(): Response
    {
        return $this->contas->atual() !== null ? $this->ir('/inicio') : $this->formulario('entrar', 'Entrar');
    }

    public function autenticar(): Response
    {
        if (!$this->csrf()) {
            return $this->formulario('entrar', 'Entrar', Resultado::falha('Sua sessão expirou. Tente de novo.'), 419);
        }
        $r = $this->contas->entrar($this->post('identificacao'), is_string($_POST['senha'] ?? null) ? $_POST['senha'] : '', $this->ip(), $this->post('lembrar') === '1');
        return $r->ok ? $this->ir('/inicio') : $this->formulario('entrar', 'Entrar', $r, 401);
    }

    public function sair(): Response
    {
        if ($this->csrf()) {
            $this->contas->sair();
        }
        return $this->ir('/entrar', Resultado::sucesso('Você saiu da sua conta.'));
    }

    public function recuperar(): Response
    {
        return $this->formulario('senha', 'Recuperar senha', null, 200, ['etapa' => 'pedir']);
    }

    public function enviarLink(): Response
    {
        if (!$this->csrf()) {
            return $this->ir('/recuperar-senha', Resultado::falha('Sua sessão expirou. Tente de novo.'));
        }
        $this->contas->pedirNovaSenha($this->post('identificacao'), $this->ip());
        // A mesma resposta com ou sem cadastro.
        return $this->ir('/recuperar-senha', Resultado::sucesso('Se existe uma conta com esses dados, enviamos um link para o e-mail dela. Ele vale por 1 hora.'));
    }

    /** Guarda o link na sessao e tira da barra de endereco. */
    public function linkSenha(string $token): Response
    {
        if ($this->contas->contaDoLink($token) === null) {
            return $this->ir('/recuperar-senha', Resultado::falha('Este link venceu ou já foi usado. Peça um novo.'));
        }
        Session::set(self::LINK_SENHA, $token);
        return $this->ir('/nova-senha');
    }

    public function novaSenha(): Response
    {
        return is_string(Session::get(self::LINK_SENHA)) ? $this->formulario('senha', 'Nova senha', null, 200, ['etapa' => 'nova']) : $this->ir('/recuperar-senha');
    }

    public function salvarNovaSenha(): Response
    {
        $token = Session::get(self::LINK_SENHA);
        if (!is_string($token) || !$this->csrf()) {
            return $this->ir('/recuperar-senha', Resultado::falha('Sua sessão expirou. Peça um link novo.'));
        }
        $r = $this->contas->novaSenhaPeloLink($token, $_POST, $this->ip());
        if (!$r->ok && $r->erros !== []) {
            return $this->formulario('senha', 'Nova senha', $r, 422, ['etapa' => 'nova']);
        }
        Session::remover(self::LINK_SENHA);
        return $this->ir($r->ok ? '/entrar' : '/recuperar-senha', $r->ok ? Resultado::sucesso('Senha alterada. Entre com a senha nova.') : $r);
    }

    /* ---------- Area do parceiro ---------- */

    public function inicio(): Response
    {
        return $this->logado(function (array $conta): Response {
            $parcerias = (new Parcerias($this->db))->doInfluenciador((int) $conta['id']);
            return $this->tela('inicio', 'Início', ['parcerias' => array_values(array_filter($parcerias, static fn (array $p): bool => !in_array($p['status'], ['encerrada', 'recusada'], true) || $p['vendas'] > 0)),
                'saldo' => (new Comissoes($this->db))->saldo((int) $conta['id'])]);
        });
    }

    public function restaurantes(): Response
    {
        return $this->logado(function (array $conta): Response {
            $minhas = [];
            foreach ((new Parcerias($this->db))->doInfluenciador((int) $conta['id']) as $p) {
                $minhas[(int) $p['id_restaurante']] = $p['status'];
            }
            return $this->tela('restaurantes', 'Restaurantes', ['restaurantes' => (new Programa($this->db))->participantes(), 'minhas' => $minhas,
                'sugestao' => strtoupper(substr((string) preg_replace('/[^a-z0-9]/', '', (string) $conta['usuario']), 0, 14)) . '10']);
        });
    }

    public function pedirParceria(): Response
    {
        return $this->acao(fn (array $conta): Resultado => (new Parcerias($this->db))->pedir($conta, (int) $this->post('restaurante'), $this->post('codigo')), '/inicio', '/restaurantes');
    }

    public function responderParceria(string $id, string $acao): Response
    {
        return $this->acao(function (array $conta) use ($id, $acao): Resultado {
            $parcerias = new Parcerias($this->db);
            return match (true) {
                !ctype_digit($id) => Resultado::falha('Parceria não encontrada.'),
                $acao === 'aceitar' || $acao === 'recusar' => $parcerias->responderProposta((int) $conta['id'], (int) $id, $acao === 'aceitar'),
                $acao === 'sair' => $parcerias->sair((int) $conta['id'], (int) $id),
                default => Resultado::falha('Ação desconhecida.'),
            };
        }, '/inicio');
    }

    public function financeiro(): Response
    {
        return $this->logado(function (array $conta): Response {
            $comissoes = new Comissoes($this->db);
            $saques = new Saques($this->db);
            $saldo = $comissoes->saldo((int) $conta['id']);
            return $this->tela('financeiro', 'Financeiro', ['saldo' => $saldo, 'extrato' => $comissoes->extrato(['id_influenciador' => (int) $conta['id']]), 'saques' => $saques->doInfluenciador((int) $conta['id']),
                'impedimento' => $saques->impedimento($conta, $saldo), 'codigoEnviado' => Session::flash('parceiro_codigo') === 'saque']);
        });
    }

    public function pedirSaque(): Response
    {
        return $this->acao(fn (array $conta): Resultado => (new Saques($this->db))->pedir($conta, $this->post('codigo')), '/financeiro');
    }

    public function conta(): Response
    {
        return $this->logado(fn (array $conta): Response => $this->telaConta($conta));
    }

    public function salvarConta(string $parte): Response
    {
        return $this->logado(function (array $conta) use ($parte): Response {
            if (!$this->csrf()) {
                return $this->ir('/conta', Resultado::falha('Sua sessão expirou. Tente de novo.'));
            }
            $r = match ($parte) {
                'dados' => $this->contas->salvarDados($conta, $_POST, $this->ip()),
                'pix' => $this->contas->salvarPix($conta, $_POST, $this->ip()),
                'senha' => $this->contas->trocarSenha($conta, $_POST, $this->ip()),
                default => Resultado::falha('Ação desconhecida.'),
            };
            return $r->ok ? $this->ir('/conta', $r) : $this->telaConta($conta, $r, $parte);
        });
    }

    /** @param array<string,mixed> $conta */
    private function telaConta(array $conta, ?Resultado $r = null, string $parte = ''): Response
    {
        return $this->tela('conta', 'Minha conta', ['erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem, 'parte' => $parte, 'enviado' => $r !== null ? $_POST : [],
            'codigoEnviado' => Session::flash('parceiro_codigo') === 'pix' || $parte === 'pix'], $r !== null ? 422 : 200);
    }

    public function confirmarEmail(): Response
    {
        return $this->acao(fn (array $conta): Resultado => $this->contas->confirmarEmail((int) $conta['id'], $this->post('codigo')), '/inicio');
    }

    /** Envia o codigo por e-mail para confirmar o e-mail, trocar o Pix ou sacar. */
    public function codigo(): Response
    {
        $para = $this->post('para');
        return $this->acao(function (array $conta) use ($para): Resultado {
            $r = $this->contas->enviarCodigo($conta, $para);
            if ($r->ok) {
                Session::set('parceiro_codigo', $para);
            }
            return $r;
        }, ['email' => '/inicio', 'pix' => '/conta#pix', 'saque' => '/financeiro#saque'][$para] ?? '/inicio');
    }

    /* ---------- Base ---------- */

    /** @param callable(array<string,mixed>):Response $tela */
    private function logado(callable $tela): Response
    {
        $conta = $this->contas->atual();
        return $conta === null ? $this->ir('/entrar') : $tela($conta);
    }

    /** @param callable(array<string,mixed>):Resultado $fazer */
    private function acao(callable $fazer, string $volta, ?string $voltaErro = null): Response
    {
        return $this->logado(function (array $conta) use ($fazer, $volta, $voltaErro): Response {
            $r = $this->csrf() ? $fazer($conta) : Resultado::falha('Sua sessão expirou. Tente de novo.');
            return $this->ir($r->ok ? $volta : ($voltaErro ?? $volta), $r);
        });
    }

    private function ir(string $caminho, ?Resultado $r = null): Response
    {
        if ($r !== null) {
            Session::set('parceiro_flash', ['ok' => $r->ok, 'mensagem' => $r->mensagem]);
        }
        return Response::redirect($this->base . $caminho, 303);
    }

    /** @param array<string,mixed> $dados */
    private function formulario(string $view, string $titulo, ?Resultado $r = null, int $status = 200, array $dados = []): Response
    {
        // Senhas nunca voltam para a tela.
        $enviado = array_diff_key($r !== null ? $_POST : [], array_flip(['senha', 'senha_confirmacao', '_csrf']));
        return $this->tela($view, $titulo, $dados + ['erros' => $r->erros ?? [], 'erroGeral' => $r?->mensagem, 'enviado' => $enviado], $status);
    }

    /** @param array<string,mixed> $dados */
    private function tela(string $view, string $titulo, array $dados = [], int $status = 200): Response
    {
        $flash = Session::flash('parceiro_flash');
        return Guard::semCache(Response::html(View::render('parceiros/' . $view, $dados + ['pageTitle' => $titulo . ' | ' . marca() . ' Parceiros', 'noIndex' => true, 'b' => $this->base, 'pagina' => $view,
            'conta' => $this->contas->atual(), 'csrf' => Session::tokenCsrf(), 'flash' => is_array($flash) ? $flash : null], 'layouts/parceiros'), $status));
    }

    private function csrf(): bool
    {
        return Session::csrfValido($_POST['_csrf'] ?? null);
    }

    private function post(string $campo): string
    {
        return is_string($_POST[$campo] ?? null) ? trim($_POST[$campo]) : '';
    }

    private function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }
}
