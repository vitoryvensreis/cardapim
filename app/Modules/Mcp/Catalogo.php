<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/** Todas as ferramentas, na ordem em que a IA ve. Conexao "so consultar" nem recebe as que alteram. */
final class Catalogo
{
    private const AREAS = [
        Ferramentas\Loja::class, Ferramentas\Estoque::class, Ferramentas\Cardapio::class, Ferramentas\Pedidos::class, Ferramentas\Mesas::class,
        Ferramentas\Caixa::class, Ferramentas\Financeiro::class, Ferramentas\Vendas::class, Ferramentas\Entrega::class, Ferramentas\Ifood::class,
        Ferramentas\Fiscal::class, Ferramentas\Equipe::class,
    ];

    /** @return array<string,Ferramenta> */
    public static function para(Contexto $c): array
    {
        return array_filter(self::todas(), static fn (Ferramenta $f): bool => $c->podeAlterar || !$f->altera);
    }

    /** @return array<string,Ferramenta> */
    public static function todas(): array
    {
        static $lista = null;
        if ($lista === null) {
            $lista = [];
            foreach (self::AREAS as $area) {
                foreach ($area::lista() as $f) {
                    if (isset($lista[$f->nome])) {
                        throw new \LogicException('Ferramenta repetida: ' . $f->nome);
                    }
                    $lista[$f->nome] = $f;
                }
            }
        }
        return $lista;
    }
}
