<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

use Cardapim\Services\Auth\UsuarioLogado;
use PDO;

/** Quem esta chamando: sempre um gerente e a loja da conexao. A loja nunca vem dos argumentos da IA. */
final class Contexto
{
    public function __construct(
        public readonly PDO $db,
        public readonly UsuarioLogado $usuario,
        public readonly int $loja,
        public readonly string $nomeLoja,
        public readonly string $slug,
        public readonly int $autorizacao,
        public readonly string $aplicativo,
        public readonly bool $podeAlterar,
    ) {
    }
}
