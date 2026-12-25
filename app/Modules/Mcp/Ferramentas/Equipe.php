<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Gerencia\EquipeRepository;
use Cardapim\Services\Gerencia\EquipeService;
use Cardapim\Services\Gerencia\Resultado;

/** Equipe da loja. Cadastrar, excluir e trocar senha ficam no painel: a IA nunca lida com senha. */
final class Equipe extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('equipe_consultar', 'Ver equipe', 'Pessoas da equipe, função, se podem entrar e o último acesso.', [], static fn (Contexto $c): array => ['equipe' => array_map(static fn (array $p): array => self::campos($p, 'id nome sobrenome cargo usuario ativo ultimo_acesso'), (new EquipeRepository($c->db))->listar($c->loja))]),
            new Ferramenta('equipe_editar', 'Editar pessoa da equipe', 'Muda nome ou função de quem já está na equipe.', ['id' => self::id('Pessoa.'), 'nome' => self::texto('Nome.', false, 120), 'sobrenome' => self::texto('Sobrenome.', false, 150), 'cargo' => self::opcao('Função.', EquipeRepository::CARGOS)],
                static function (Contexto $c, array $a) {
                    $p = self::pessoa($c, $a['id']);
                    return (new EquipeService($c->db, $c->usuario, $c->loja))->salvar($a['id'], array_map('strval', self::campos($a, 'nome sobrenome cargo') + self::campos($p, 'nome sobrenome cargo usuario email cpf whatsapp')));
                }, true, static fn (Contexto $c, array $a): string => 'Alterar ' . self::pessoa($c, $a['id'])['nome'] . ': ' . implode('; ', array_map(static fn (string $k): string => $k . ' = ' . $a[$k], array_values(array_diff(array_keys($a), ['id'])))) . '.'),
            new Ferramenta('equipe_acesso', 'Bloquear ou liberar acesso', 'Bloqueia (e desconecta) ou libera o login de uma pessoa da equipe.', ['id' => self::id('Pessoa.'), 'liberado' => self::sim('true libera, false bloqueia.', true)],
                static fn (Contexto $c, array $a) => ((int) self::pessoa($c, $a['id'])['ativo'] === 1) === $a['liberado'] ? Resultado::sucesso('Já estava assim.') : (new EquipeService($c->db, $c->usuario, $c->loja))->alternarAcesso($a['id']),
                true, static fn (Contexto $c, array $a): string => ($a['liberado'] ? 'Liberar' : 'Bloquear') . ' o acesso de ' . self::pessoa($c, $a['id'])['nome'] . '.'),
        ];
    }

    private static function pessoa(Contexto $c, int $id): array
    {
        return self::achar((new EquipeRepository($c->db))->buscar($c->loja, $id), 'Pessoa');
    }
}
