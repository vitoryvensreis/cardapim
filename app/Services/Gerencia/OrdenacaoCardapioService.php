<?php

declare(strict_types=1);

namespace Cardapim\Services\Gerencia;

use Cardapim\Repositories\Estoque\OrdenacaoRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use DomainException;
use InvalidArgumentException;
use PDO;
use Throwable;

/** Ordena exclusivamente campos ordem; nenhuma regra de venda e alterada. */
final class OrdenacaoCardapioService
{
    private readonly OrdenacaoRepository $repo;

    public function __construct(private readonly PDO $db, private readonly UsuarioLogado $autor, private readonly int $idRestaurante)
    {
        $this->repo = new OrdenacaoRepository($db);
    }

    public function listas(): array
    {
        return $this->repo->listas($this->idRestaurante);
    }

    public static function ids(array $listas): array
    {
        $ids = [];
        foreach ($listas as $escopo => $linhas) {
            $ids[$escopo] = array_column($linhas, 'id');
        }
        ksort($ids, SORT_STRING);
        return $ids;
    }

    public static function versao(array $listas): string
    {
        return self::hash(self::ids($listas));
    }

    private static function hash(array $ids): string
    {
        ksort($ids, SORT_STRING);
        return hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
    }

    /** O cliente envia as listas completas, incluindo as vazias. O servidor decide quais mudaram. */
    public function salvar(string $versao, array $novas): string
    {
        $this->db->beginTransaction();
        try {
            $atuais = self::ids($this->repo->listas($this->idRestaurante, true));
            if (!hash_equals(self::hash($atuais), $versao)) {
                throw new DomainException('O cardápio mudou em outra tela. Atualize a página antes de organizar novamente.');
            }
            ksort($novas, SORT_STRING);
            if (array_keys($novas) !== array_keys($atuais)) {
                throw new InvalidArgumentException('Escopos inválidos.');
            }
            // Validar tudo antes de escrever: nem IDs alheios, nem itens omitidos ou duplicados.
            foreach ($atuais as $escopo => $ids) {
                $nova = $novas[$escopo];
                if (!is_array($nova) || !array_is_list($nova) || count($nova) > 65535 || count($nova) !== count($ids)) {
                    throw new InvalidArgumentException('Lista inválida.');
                }
                foreach ($nova as $id) {
                    if (!is_string($id) || !ctype_digit($id)) {
                        throw new InvalidArgumentException('ID inválido.');
                    }
                }
                $a = $ids;
                $b = $nova;
                sort($a, SORT_STRING);
                sort($b, SORT_STRING);
                if ($a !== $b) {
                    throw new InvalidArgumentException('Itens fora do escopo.');
                }
            }
            $alteradas = 0;
            foreach ($atuais as $escopo => $ids) {
                if ($novas[$escopo] !== $ids) {
                    $this->repo->gravar($this->idRestaurante, $escopo, $novas[$escopo]);
                    $alteradas++;
                }
            }
            $this->db->commit();
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
        if ($alteradas > 0) {
            Auditoria::registrar($this->autor, 'Cardápio organizado', $alteradas . ' lista(s) reordenada(s).');
        }
        return self::hash($novas);
    }
}
