<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

use Cardapim\Core\Config;
use Cardapim\Repositories\UsuarioRepository;
use Cardapim\Services\Auth\Autorizacao;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Plataforma\AssinaturaCobranca;
use Cardapim\Shared\Esquema;
use PDO;

/** Aplicativos registrados, conexoes das lojas e tokens (OAuth 2.1 com PKCE). Banco guarda so o SHA-256 dos segredos. */
final class Conexoes
{
    public const CODIGO_SEGUNDOS = 120;
    public const ACESSO_SEGUNDOS = 3600;
    public const RENOVACAO_SEGUNDOS = 60 * 86400;
    /** Resposta perdida na rede: a IA repete a renovacao com o mesmo token logo em seguida. */
    private const TOLERANCIA_SEGUNDOS = 30;
    public const MAX_POR_LOJA = 10;

    public function __construct(private readonly PDO $db)
    {
    }

    /** MCP_ATIVO=0 no .env desliga tudo na hora, sem publicar de novo. */
    public static function disponivel(PDO $db): bool
    {
        return Config::get('MCP_ATIVO', '1') !== '0' && Esquema::tem($db, 'mcp');
    }

    public static function endereco(string $caminho = '/mcp'): string
    {
        return rtrim(Config::get('APP_URL', ''), '/') . $caminho;
    }

    /** O gerente ativo da loja, com assinatura em dia. Qualquer outro cargo (inclusive o master) fica de fora. */
    public function gerenteLiberado(?UsuarioLogado $u): bool
    {
        if ($u === null || $u->cargo !== 'gerente' || $u->idRestaurante === null || !$u->ativo
            || !Autorizacao::podeAcessarRestaurante($u, 'gerencia', $u->idRestaurante) || $u->restauranteStatus === 'inadimplente') {
            return false;
        }
        try {
            return !(new AssinaturaCobranca($this->db))->conferirAtraso($u->idRestaurante);
        } catch (\Throwable $erro) {
            error_log('[Cardapim] MCP: conferencia de atraso indisponivel: ' . get_class($erro));
            return true; // mesma regra das telas (AcessoRestaurante)
        }
    }

    /* ---------- aplicativos ---------- */

    /** Aplicativo com os mesmos dados reaproveita o registro (a IA se registra a cada loja que conecta). @param list<string> $retornos */
    public function registrarAplicativo(array $retornos): array
    {
        $retornos = array_values(array_unique($retornos));
        sort($retornos);
        $nome = (string) Aplicativos::nome($retornos[0]);
        $impressao = hash('sha256', json_encode($retornos, JSON_THROW_ON_ERROR));
        $this->db->prepare('INSERT IGNORE INTO mcp_clientes (id, nome, retornos, impressao) VALUES (?, ?, ?, ?)')
            ->execute(['dz_' . bin2hex(random_bytes(16)), $nome, json_encode($retornos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $impressao]);
        $q = $this->db->prepare('SELECT id, nome, retornos FROM mcp_clientes WHERE impressao = ?');
        $q->execute([$impressao]);
        return $this->linhaAplicativo($q->fetch(PDO::FETCH_ASSOC));
    }

    /** @return array{id:string,nome:string,retornos:list<string>}|null */
    public function aplicativo(string $id): ?array
    {
        $q = $this->db->prepare('SELECT id, nome, retornos FROM mcp_clientes WHERE id = ?');
        $q->execute([$id]);
        $linha = $q->fetch(PDO::FETCH_ASSOC);
        return $linha === false ? null : $this->linhaAplicativo($linha);
    }

    private function linhaAplicativo(array $l): array
    {
        return ['id' => (string) $l['id'], 'nome' => (string) $l['nome'], 'retornos' => json_decode((string) $l['retornos'], true, 4, JSON_THROW_ON_ERROR)];
    }

    /* ---------- autorizacao ---------- */

    /** O gerente aprovou: cria a conexao e devolve o codigo (uso unico, 2 minutos). */
    public function autorizar(UsuarioLogado $gerente, array $aplicativo, string $retorno, string $desafio, bool $podeAlterar): string
    {
        $this->db->prepare('INSERT INTO mcp_autorizacoes (id_restaurante, id_user, id_cliente, aplicativo, pode_alterar, marca_senha, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$gerente->idRestaurante, $gerente->id, $aplicativo['id'], (string) Aplicativos::nome($retorno), $podeAlterar ? 1 : 0, $this->marcaSenha($gerente->id), self::agora()]);
        return $this->emitir((int) $this->db->lastInsertId(), 'codigo', self::CODIGO_SEGUNDOS, $desafio, $retorno);
    }

    /** @return array<string,mixed>|null resposta do token, ou null se o codigo nao vale */
    public function trocarCodigo(string $codigo, string $cliente, string $retorno, string $verificador): ?array
    {
        $this->db->beginTransaction();
        try {
            $t = $this->token($codigo, 'codigo', true);
            if ($t !== null && $t['usado_em'] !== null) {
                // Codigo usado duas vezes: alguem copiou. Encerra a conexao inteira.
                $this->revogar((int) $t['id_autorizacao']);
                $this->db->commit();
                return null;
            }
            $confere = $t !== null && $t['vigente'] && $t['id_cliente'] === $cliente && $t['retorno'] === $retorno
                && preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verificador) === 1
                && hash_equals((string) $t['desafio'], rtrim(strtr(base64_encode(hash('sha256', $verificador, true)), '+/', '-_'), '='));
            if (!$confere) {
                $this->db->rollBack();
                return null;
            }
            $this->gastar((int) $t['id']);
            $saida = $this->parDeTokens((int) $t['id_autorizacao'], (int) $t['pode_alterar'] === 1);
            $this->db->commit();
            return $saida;
        } catch (\Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
    }

    /** Renovacao com troca do token a cada uso; token antigo reapresentado depois da tolerancia encerra a conexao. */
    public function renovar(string $renovacao, string $cliente): ?array
    {
        $this->db->beginTransaction();
        try {
            $t = $this->token($renovacao, 'renovacao', true);
            if ($t === null || !$t['vigente'] || $t['id_cliente'] !== $cliente) {
                $this->db->rollBack();
                return null;
            }
            if ($t['usado_em'] !== null && time() - (int) strtotime((string) $t['usado_em']) > self::TOLERANCIA_SEGUNDOS) {
                $this->revogar((int) $t['id_autorizacao']);
                $this->db->commit();
                return null;
            }
            if ($t['usado_em'] === null) {
                $this->gastar((int) $t['id']);
            }
            $saida = $this->parDeTokens((int) $t['id_autorizacao'], (int) $t['pode_alterar'] === 1);
            $this->db->commit();
            return $saida;
        } catch (\Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
    }

    /** O proprio aplicativo pede para sair (RFC 7009). */
    public function encerrarPeloToken(string $token): void
    {
        foreach (['renovacao', 'acesso'] as $tipo) {
            $t = $this->token($token, $tipo);
            if ($t !== null) {
                $this->revogar((int) $t['id_autorizacao']);
                return;
            }
        }
    }

    /** Confere tudo de novo a cada chamada: token, conexao, gerente, loja, assinatura e senha. */
    public function entrar(string $acesso): ?Contexto
    {
        $t = $this->token($acesso, 'acesso');
        if ($t === null || !$t['vigente']) {
            return null;
        }
        $linha = (new UsuarioRepository($this->db))->buscarParaSessao((int) $t['id_user']);
        $u = $linha !== null ? UsuarioLogado::deLinha($linha) : null;
        // Gerente rebaixado, desativado, trocado de loja ou que mudou a senha: a conexao acaba na hora.
        if ($u === null || !$u->ativo || $u->cargo !== 'gerente' || $u->idRestaurante !== (int) $t['id_restaurante']
            || !hash_equals((string) $t['marca_senha'], $this->marcaSenha($u->id))) {
            $this->revogar((int) $t['id_autorizacao']);
            return null;
        }
        if (!$this->gerenteLiberado($u)) {
            return null; // loja suspensa ou com fatura atrasada: volta sozinha quando regularizar
        }
        $this->db->prepare('UPDATE mcp_autorizacoes SET ultimo_uso_em = ? WHERE id = ?')->execute([self::agora(), $t['id_autorizacao']]);
        return new Contexto($this->db, $u, (int) $t['id_restaurante'], (string) $u->restauranteNome, (string) $u->restauranteSlug,
            (int) $t['id_autorizacao'], (string) $t['aplicativo'], (int) $t['pode_alterar'] === 1);
    }

    /* ---------- painel ---------- */

    /** Conexoes que chegaram a ser usadas pela IA (codigo trocado). @return list<array<string,mixed>> */
    public function ativas(int $loja): array
    {
        $q = $this->db->prepare("SELECT a.id, a.aplicativo, a.pode_alterar, a.criado_em, a.ultimo_uso_em, u.nome, u.sobrenome
            FROM mcp_autorizacoes a JOIN `user` u ON u.id = a.id_user
            WHERE a.id_restaurante = ? AND a.revogado_em IS NULL
              AND EXISTS (SELECT 1 FROM mcp_tokens t WHERE t.id_autorizacao = a.id AND t.tipo = 'renovacao' AND t.expira_em > ?)
            ORDER BY a.id DESC");
        $q->execute([$loja, self::agora()]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function ultimasAlteracoes(int $loja, int $limite = 15): array
    {
        $q = $this->db->prepare('SELECT c.ferramenta, c.ok, c.resumo, c.criado_em, a.aplicativo FROM mcp_chamadas c
            JOIN mcp_autorizacoes a ON a.id = c.id_autorizacao WHERE c.id_restaurante = ? AND c.alteracao = 1 ORDER BY c.id DESC LIMIT ' . max(1, min(100, $limite)));
        $q->execute([$loja]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function desconectar(int $loja, int $id): ?string
    {
        $q = $this->db->prepare('SELECT aplicativo FROM mcp_autorizacoes WHERE id = ? AND id_restaurante = ? AND revogado_em IS NULL');
        $q->execute([$id, $loja]);
        $nome = $q->fetchColumn();
        if ($nome === false) {
            return null;
        }
        $this->revogar($id);
        return (string) $nome;
    }

    public function registrarChamada(Contexto $c, string $ferramenta, bool $alteracao, bool $ok, string $resumo, int $ms): void
    {
        $this->db->prepare('INSERT INTO mcp_chamadas (id_autorizacao, id_restaurante, ferramenta, alteracao, ok, resumo, duracao_ms, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$c->autorizacao, $c->loja, $ferramenta, $alteracao ? 1 : 0, $ok ? 1 : 0, mb_substr($resumo, 0, 300), $ms, self::agora()]);
        if (random_int(1, 200) === 1) {
            $this->limpar();
        }
    }

    /** Vencidos ha mais de um dia e consultas antigas. As alteracoes ficam 1 ano. */
    public function limpar(): void
    {
        $ontem = date('Y-m-d H:i:s', time() - 86400);
        $this->db->prepare('DELETE FROM mcp_tokens WHERE expira_em < ?')->execute([$ontem]);
        $this->db->prepare('DELETE FROM mcp_previas WHERE expira_em < ?')->execute([$ontem]);
        $this->db->prepare('DELETE FROM mcp_chamadas WHERE (alteracao = 0 AND criado_em < ?) OR criado_em < ?')
            ->execute([date('Y-m-d H:i:s', time() - 30 * 86400), date('Y-m-d H:i:s', time() - 365 * 86400)]);
    }

    /* ---------- internos ---------- */

    public function revogar(int $autorizacao): void
    {
        $this->db->prepare('UPDATE mcp_autorizacoes SET revogado_em = COALESCE(revogado_em, ?) WHERE id = ?')->execute([self::agora(), $autorizacao]);
        $this->db->prepare("DELETE FROM mcp_tokens WHERE id_autorizacao = ? AND tipo <> 'codigo'")->execute([$autorizacao]);
    }

    private function parDeTokens(int $autorizacao, bool $podeAlterar): array
    {
        return [
            'access_token' => $this->emitir($autorizacao, 'acesso', self::ACESSO_SEGUNDOS),
            'token_type' => 'Bearer',
            'expires_in' => self::ACESSO_SEGUNDOS,
            'refresh_token' => $this->emitir($autorizacao, 'renovacao', self::RENOVACAO_SEGUNDOS),
            'scope' => $podeAlterar ? 'loja.ler loja.editar' : 'loja.ler',
        ];
    }

    private function emitir(int $autorizacao, string $tipo, int $segundos, ?string $desafio = null, ?string $retorno = null): string
    {
        $segredo = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->prepare('INSERT INTO mcp_tokens (id_autorizacao, tipo, hash, desafio, retorno, expira_em) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$autorizacao, $tipo, hash('sha256', $segredo), $desafio, $retorno, date('Y-m-d H:i:s', time() + $segundos)]);
        return $segredo;
    }

    private function token(string $segredo, string $tipo, bool $travar = false): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $segredo) !== 1) {
            return null;
        }
        $q = $this->db->prepare('SELECT t.id, t.id_autorizacao, t.desafio, t.retorno, t.expira_em, t.usado_em, a.id_cliente, a.id_user, a.id_restaurante,
                a.aplicativo, a.pode_alterar, a.marca_senha, a.revogado_em
            FROM mcp_tokens t JOIN mcp_autorizacoes a ON a.id = t.id_autorizacao WHERE t.hash = ? AND t.tipo = ?' . ($travar ? ' FOR UPDATE' : ''));
        $q->execute([hash('sha256', $segredo), $tipo]);
        $t = $q->fetch(PDO::FETCH_ASSOC);
        if ($t === false) {
            return null;
        }
        $t['vigente'] = $t['revogado_em'] === null && (string) $t['expira_em'] > self::agora();
        return $t;
    }

    private function gastar(int $id): void
    {
        $this->db->prepare('UPDATE mcp_tokens SET usado_em = ? WHERE id = ?')->execute([self::agora(), $id]);
    }

    private function marcaSenha(int $idUser): string
    {
        $q = $this->db->prepare('SELECT senha_hash FROM `user` WHERE id = ?');
        $q->execute([$idUser]);
        return hash('sha256', 'mcp|' . $idUser . '|' . (string) $q->fetchColumn());
    }

    private static function agora(): string
    {
        return date('Y-m-d H:i:s');
    }
}
