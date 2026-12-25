<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Core\Router;
use Cardapim\Core\Session;
use Cardapim\Modules\Mcp\Catalogo;
use Cardapim\Modules\Mcp\Conexoes;
use Cardapim\Services\Auditoria;

/** Integracoes > Assistente de IA: como conectar, IAs ligadas e o que elas mudaram. */
final class AssistenteController extends BaseGerencia
{
    public function inicio(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        if (!Conexoes::disponivel($this->db)) {
            return Router::naoEncontrada();
        }
        $conexoes = new Conexoes($this->db);
        return $this->tela('gerencia/integracoes/assistente', 'integracoes', 'Assistente de IA', [
            'endereco' => Conexoes::endereco(),
            'conexoes' => $conexoes->ativas((int) $this->restaurante['id']),
            'alteracoes' => $conexoes->ultimasAlteracoes((int) $this->restaurante['id']),
            'titulos' => array_map(static fn ($f): string => $f->titulo, Catalogo::todas()),
            'csrf' => Session::tokenCsrf(),
            'pageStyles' => ['css/integracoes.css'],
            'pageScripts' => ['js/integracoes.js'],
        ]);
    }

    public function desconectar(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $nome = (new Conexoes($this->db))->desconectar((int) $this->restaurante['id'], self::id($id) ?? 0);
        if ($nome === null) {
            return $this->naoEncontrado('Conexão', $this->url('integracoes/assistente'));
        }
        Auditoria::registrar($this->usuario, 'Assistente de IA desconectado', $nome . '.');
        return $this->voltar($this->url('integracoes/assistente'), 'sucesso', $nome . ' desconectado. Ele não acessa mais a loja.');
    }
}
