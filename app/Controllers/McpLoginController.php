<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\CabecalhosSeguranca;
use Cardapim\Core\Database;
use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Core\Router;
use Cardapim\Core\Session;
use Cardapim\Core\View;
use Cardapim\Modules\Mcp\Aplicativos;
use Cardapim\Modules\Mcp\Conexoes;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\Guard;

/**
 * Login dos aplicativos de IA (OAuth 2.1, codigo com PKCE S256, clientes publicos).
 * O gerente entra na tela normal do Deliveryzim: a IA nunca ve a senha nem o codigo da segunda etapa.
 */
final class McpLoginController
{
    private const PEDIDO = 'mcp_pedido';
    private const PEDIDO_SEGUNDOS = 900;

    /* ---------- metadados (publicos) ---------- */

    public function recurso(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        return Response::json([
            'resource' => Conexoes::endereco(),
            'authorization_servers' => [Conexoes::endereco('')],
            'scopes_supported' => ['loja.ler', 'loja.editar'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => marca(),
        ]);
    }

    public function servidor(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        return Response::json([
            'issuer' => Conexoes::endereco(''),
            'authorization_endpoint' => Conexoes::endereco('/mcp/autorizar'),
            'token_endpoint' => Conexoes::endereco('/mcp/token'),
            'registration_endpoint' => Conexoes::endereco('/mcp/registrar'),
            'revocation_endpoint' => Conexoes::endereco('/mcp/encerrar'),
            'scopes_supported' => ['loja.ler', 'loja.editar'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /* ---------- registro do aplicativo ---------- */

    public function registrar(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        if (!RateLimiter::padrao(120, 3600)->permitir('mcp-registro|' . $this->ip())) {
            return self::erro('temporarily_unavailable', 'Muitos registros seguidos. Tente mais tarde.', 429);
        }
        $corpo = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
        $retornos = is_array($corpo) && is_array($corpo['redirect_uris'] ?? null) ? array_values($corpo['redirect_uris']) : [];
        if ($retornos === [] || count($retornos) > 5) {
            return self::erro('invalid_redirect_uri', 'Informe de 1 a 5 redirect_uris.');
        }
        foreach ($retornos as $uri) {
            if (!is_string($uri) || strlen($uri) > 500 || Aplicativos::nome($uri) === null) {
                // Fica no log para liberar uma IA nova depois de conferir o endereco oficial dela.
                error_log('[Cardapim] MCP: retorno recusado: ' . (is_string($uri) ? substr((string) preg_replace('/[^\x21-\x7E]/', '', $uri), 0, 200) : 'invalido'));
                return self::erro('invalid_redirect_uri', 'Este aplicativo ainda nao esta liberado no ' . marca() . '.');
            }
        }
        $app = (new Conexoes(Database::connect()))->registrarAplicativo($retornos);
        return Response::json([
            'client_id' => $app['id'],
            'client_id_issued_at' => time(),
            'client_name' => $app['nome'],
            'redirect_uris' => $app['retornos'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    /* ---------- autorizacao pelo gerente ---------- */

    /** Confere o pedido, guarda na sessao e segue para a tela (que passa pelo login, se precisar). */
    public function iniciar(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        $g = static fn (string $c): string => is_string($_GET[$c] ?? null) ? $_GET[$c] : '';
        $app = (new Conexoes(Database::connect()))->aplicativo(substr($g('client_id'), 0, 60));
        $retorno = $g('redirect_uri') !== '' ? $g('redirect_uri') : ($app !== null && count($app['retornos']) === 1 ? $app['retornos'][0] : '');
        if ($app === null || strlen($retorno) > 500 || !Aplicativos::confere($retorno, $app['retornos'])) {
            // Endereco nao conferido: nunca redireciona para ele.
            return $this->aviso('Não foi possível conectar', 'O pedido desse aplicativo não é válido. Volte à sua IA e comece a conexão de novo.', 400);
        }
        $estado = mb_substr($g('state'), 0, 1000);
        if ($g('response_type') !== 'code') {
            return self::devolver($retorno, ['error' => 'unsupported_response_type', 'state' => $estado]);
        }
        if ($g('code_challenge_method') !== 'S256' || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $g('code_challenge')) !== 1) {
            return self::devolver($retorno, ['error' => 'invalid_request', 'error_description' => 'PKCE S256 obrigatorio.', 'state' => $estado]);
        }
        if ($g('resource') !== '' && rtrim($g('resource'), '/') !== Conexoes::endereco()) {
            return self::devolver($retorno, ['error' => 'invalid_target', 'state' => $estado]);
        }
        $escopos = array_filter(explode(' ', $g('scope')));
        Session::set(self::PEDIDO, [
            'id' => bin2hex(random_bytes(16)), 'cliente' => $app['id'], 'retorno' => $retorno, 'estado' => $estado, 'desafio' => $g('code_challenge'),
            // A IA pediu so leitura? O gerente nao consegue dar mais do que foi pedido.
            'so_leitura' => $escopos !== [] && !in_array('loja.editar', $escopos, true),
            'expira' => time() + self::PEDIDO_SEGUNDOS,
        ]);
        return Response::redirect('/mcp/autorizar/confirmar', 303);
    }

    public function confirmar(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        $pedido = $this->pedido();
        if ($pedido === null) {
            return $this->aviso('A conexão expirou', 'Volte à sua IA e comece a conexão de novo.', 410);
        }
        $usuario = Guard::exigirLogin();
        if ($usuario instanceof Response) {
            return $usuario;
        }
        if (!(new Conexoes(Database::connect()))->gerenteLiberado($usuario)) {
            return $this->aviso('Só o gerente pode conectar', 'Entre com a conta de gerente da loja, com a assinatura em dia, e tente de novo.', 403);
        }
        $politica = str_replace("form-action 'self'", "form-action 'self' " . self::origem($pedido['retorno']), CabecalhosSeguranca::politica());
        return $this->pagina('mcp/autorizar', 'Conectar assistente de IA', [
            'aplicativo' => (string) Aplicativos::nome($pedido['retorno']),
            'destino' => (string) (parse_url($pedido['retorno'], PHP_URL_HOST) ?: 'aplicativo instalado'),
            'loja' => (string) $usuario->restauranteNome,
            'gerente' => $usuario->nomeCompleto(),
            'soLeitura' => $pedido['so_leitura'],
            'idPedido' => $pedido['id'],
            'csrf' => Session::tokenCsrf(),
        ])->comCabecalhos(['Content-Security-Policy' => str_replace("frame-ancestors 'self'", "frame-ancestors 'none'", $politica), 'X-Frame-Options' => 'DENY']);
    }

    public function decidir(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        $usuario = Guard::exigirLogin();
        if ($usuario instanceof Response) {
            return $usuario;
        }
        $pedido = $this->pedido();
        // O id prende a resposta ao aplicativo que estava na tela (outra aba pode ter trocado o pedido).
        if ($pedido === null || !Session::csrfValido($_POST['_csrf'] ?? null) || !is_string($_POST['pedido'] ?? null) || !hash_equals($pedido['id'], $_POST['pedido'])) {
            return $this->aviso('A conexão expirou', 'Volte à sua IA e comece a conexão de novo.', 410);
        }
        Session::remover(self::PEDIDO);
        if (($_POST['decisao'] ?? '') !== 'permitir') {
            return self::devolver($pedido['retorno'], ['error' => 'access_denied', 'state' => $pedido['estado']]);
        }
        $conexoes = new Conexoes(Database::connect());
        if (!$conexoes->gerenteLiberado($usuario)) {
            return $this->aviso('Só o gerente pode conectar', 'Entre com a conta de gerente da loja e tente de novo.', 403);
        }
        if (count($conexoes->ativas((int) $usuario->idRestaurante)) >= Conexoes::MAX_POR_LOJA) {
            return $this->aviso('Muitas IAs conectadas', 'A loja já tem ' . Conexoes::MAX_POR_LOJA . ' conexões. Desconecte uma em Integrações > Assistente de IA.', 409);
        }
        $app = $conexoes->aplicativo($pedido['cliente']);
        if ($app === null) {
            return $this->aviso('A conexão expirou', 'Volte à sua IA e comece a conexão de novo.', 410);
        }
        $altera = !$pedido['so_leitura'] && ($_POST['acesso'] ?? '') === 'alterar';
        $codigo = $conexoes->autorizar($usuario, $app, $pedido['retorno'], $pedido['desafio'], $altera);
        Auditoria::registrar($usuario, 'Assistente de IA autorizado', Aplicativos::nome($pedido['retorno']) . ': ' . ($altera ? 'consultar e alterar' : 'só consultar') . '.');
        return self::devolver($pedido['retorno'], ['code' => $codigo, 'state' => $pedido['estado']]);
    }

    /* ---------- tokens ---------- */

    public function token(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        $p = static fn (string $c): string => is_string($_POST[$c] ?? null) ? $_POST[$c] : '';
        if ($p('resource') !== '' && rtrim($p('resource'), '/') !== Conexoes::endereco()) {
            return self::erro('invalid_target', 'Recurso desconhecido.');
        }
        $conexoes = new Conexoes(Database::connect());
        $saida = match ($p('grant_type')) {
            'authorization_code' => $conexoes->trocarCodigo($p('code'), $p('client_id'), $p('redirect_uri'), $p('code_verifier')),
            'refresh_token' => $conexoes->renovar($p('refresh_token'), $p('client_id')),
            default => false,
        };
        if ($saida === false) {
            return self::erro('unsupported_grant_type', 'Use authorization_code ou refresh_token.');
        }
        return $saida === null ? self::erro('invalid_grant', 'Codigo ou token invalido ou vencido. Conecte de novo.') : Response::json($saida, 200, ['Pragma' => 'no-cache']);
    }

    /** RFC 7009: responde 200 mesmo para token desconhecido. */
    public function encerrar(): Response
    {
        if ($r = $this->desligado()) {
            return $r;
        }
        if (is_string($_POST['token'] ?? null)) {
            (new Conexoes(Database::connect()))->encerrarPeloToken($_POST['token']);
        }
        return Response::json([]);
    }

    /* ---------- apoio ---------- */

    /** @return array{id:string,cliente:string,retorno:string,estado:string,desafio:string,so_leitura:bool,expira:int}|null */
    private function pedido(): ?array
    {
        $p = Session::get(self::PEDIDO);
        return is_array($p) && (int) ($p['expira'] ?? 0) > time() ? $p : null;
    }

    /** Volta para o aplicativo. O endereco ja foi conferido contra a lista (Aplicativos::confere). */
    private static function devolver(string $retorno, array $dados): Response
    {
        $dados = array_filter($dados, static fn (string $v): bool => $v !== '') + ['iss' => Conexoes::endereco('')];
        return new Response('', 302, ['Location' => $retorno . '?' . http_build_query($dados, '', '&', PHP_QUERY_RFC3986), 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private static function origem(string $retorno): string
    {
        $u = parse_url($retorno);
        $esquema = (string) ($u['scheme'] ?? '');
        return in_array($esquema, ['http', 'https'], true) ? $esquema . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') : $esquema . ':';
    }

    private static function erro(string $codigo, string $descricao, int $status = 400): Response
    {
        return Response::json(['error' => $codigo, 'error_description' => $descricao], $status);
    }

    private function aviso(string $titulo, string $texto, int $status): Response
    {
        return $this->pagina('mcp/aviso', $titulo, ['titulo' => $titulo, 'texto' => $texto], $status);
    }

    private function pagina(string $view, string $titulo, array $dados, int $status = 200): Response
    {
        return Guard::semCache(Response::html(View::render($view, [
            'pageTitle' => $titulo . ' | ' . marca(), 'pageDescription' => 'Conexão de assistente de IA com o ' . marca() . '.', 'noIndex' => true, ...$dados,
        ], 'layouts/mcp'), $status));
    }

    private function desligado(): ?Response
    {
        return Conexoes::disponivel(Database::connect()) ? null : Router::naoEncontrada();
    }

    private function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }
}
