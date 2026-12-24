<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

use Cardapim\Shared\Esquema;
use PDO;

/** Preco proprio de cada produto no iFood (tabela ifood_precos). Sem linha = segue a regra da loja. Sempre filtra por id_restaurante. */
final class IfoodPrecoRepository
{
    public function __construct(private readonly PDO $db, private readonly int $idRestaurante)
    {
    }

    public static function disponivel(PDO $db): bool
    {
        return Esquema::tem($db, 'ifood_precos');
    }

    /** @return array<int,float> id do produto => preco no iFood */
    public function todos(): array
    {
        if (!self::disponivel($this->db)) {
            return [];
        }
        $q = $this->db->prepare('SELECT id_produto, preco FROM ifood_precos WHERE id_restaurante = ?');
        $q->execute([$this->idRestaurante]);
        return array_map('floatval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Dos ids pedidos, os produtos ativos desta loja vendidos por unidade. @param list<int> $ids @return array<int,string> id => nome */
    public function produtosDaLoja(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $q = $this->db->prepare("SELECT id, nome FROM produtos WHERE id_restaurante = ? AND ativo = 1 AND unidade_venda = 'un' AND id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute([$this->idRestaurante, ...$ids]);
        return $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @param array<int,?string> $precos id do produto => preco decimal (null = volta a seguir a regra) */
    public function salvar(array $precos): void
    {
        $grava = $this->db->prepare('INSERT INTO ifood_precos (id_restaurante, id_produto, preco) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE preco = VALUES(preco)');
        $apaga = $this->db->prepare('DELETE FROM ifood_precos WHERE id_restaurante = ? AND id_produto = ?');
        $this->db->beginTransaction();
        try {
            foreach ($precos as $id => $preco) {
                $preco === null ? $apaga->execute([$this->idRestaurante, $id]) : $grava->execute([$this->idRestaurante, $id, $preco]);
            }
            $this->db->commit();
        } catch (\Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
    }
}
