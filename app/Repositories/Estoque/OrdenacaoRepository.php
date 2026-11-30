<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Estoque;

use Cardapim\Shared\Esquema;
use PDO;

/** Consultas pequenas de ordenacao, sem carregar fichas, precos ou consumo de estoque. */
final class OrdenacaoRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function listas(int $restaurante, bool $travar = false): array
    {
        $lock = $travar && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        if ($lock !== '') {
            $q = $this->db->prepare('SELECT id FROM restaurantes WHERE id = ? FOR UPDATE');
            $q->execute([$restaurante]);
            if ($q->fetchColumn() === false) {
                throw new \DomainException('Restaurante não encontrado.');
            }
        }
        $ler = function (string $sql) use ($restaurante, $lock): array {
            $q = $this->db->prepare($sql . $lock);
            $q->execute([$restaurante]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $item = static fn (array $r): array => ['id' => (string) $r['id'], 'nome' => (string) $r['nome']];
        $listas = ['categorias' => [], 'produtos:0' => []];
        foreach ($ler('SELECT id, nome FROM categorias WHERE id_restaurante = ? ORDER BY ordem, nome, id') as $c) {
            $listas['categorias'][] = $item($c);
            $listas['produtos:' . $c['id']] = [];
        }
        $produtos = [];
        foreach ($ler('SELECT id, nome, id_categoria, imagem_path FROM produtos WHERE id_restaurante = ? AND ativo = 1 ORDER BY ordem, nome, id') as $p) {
            $escopo = 'produtos:' . ($p['id_categoria'] ?? '0');
            if (!isset($listas[$escopo])) {
                continue;
            }
            $listas[$escopo][] = $item($p) + ['imagem' => $p['imagem_path']];
            $produtos[(string) $p['id']] = true;
        }
        if (!Esquema::tem($this->db, 'complementos')) {
            return $listas;
        }
        $listas['grupos'] = [];
        $grupos = [];
        foreach ($ler('SELECT id, nome FROM complemento_grupos WHERE id_restaurante = ? AND ativo = 1 ORDER BY ordem, nome, id') as $g) {
            $listas['grupos'][] = $item($g);
            $listas['opcoes:' . $g['id']] = [];
            $grupos[(string) $g['id']] = $item($g);
        }
        foreach ($ler('SELECT id, id_grupo, nome FROM complementos WHERE id_restaurante = ? AND ativo = 1 ORDER BY ordem, id') as $o) {
            if (isset($listas['opcoes:' . $o['id_grupo']])) {
                $listas['opcoes:' . $o['id_grupo']][] = $item($o);
            }
        }
        // Mesmo desempate do catalogo (ordem da ligacao, ordem geral do grupo, id).
        $posicoes = array_flip(array_keys($grupos));
        $ligacoes = $ler('SELECT id_produto, id_grupo, ordem FROM produto_complemento_grupos WHERE id_restaurante = ? ORDER BY id_produto, ordem, id_grupo');
        usort($ligacoes, static fn (array $a, array $b): int =>
            [(int) $a['id_produto'], (int) $a['ordem'], $posicoes[$a['id_grupo']] ?? PHP_INT_MAX, (int) $a['id_grupo']]
            <=> [(int) $b['id_produto'], (int) $b['ordem'], $posicoes[$b['id_grupo']] ?? PHP_INT_MAX, (int) $b['id_grupo']]);
        foreach ($ligacoes as $l) {
            if (isset($produtos[$l['id_produto']], $grupos[$l['id_grupo']])) {
                $listas['ligacoes:' . $l['id_produto']][] = $grupos[$l['id_grupo']];
            }
        }
        return $listas;
    }

    /** Escopos fixos, IDs e ordem validados pelo servico antes de chamar. */
    public function gravar(int $restaurante, string $escopo, array $ids): void
    {
        [$tipo, $pai] = array_pad(explode(':', $escopo, 2), 2, null);
        $sql = match ($tipo) {
            'categorias' => 'UPDATE categorias SET ordem = ? WHERE id_restaurante = ? AND id = ?',
            'produtos' => 'UPDATE produtos SET ordem = ? WHERE id_restaurante = ? AND id = ? AND ativo = 1 AND ' . ($pai === '0' ? 'id_categoria IS NULL' : 'id_categoria = ?'),
            'grupos' => 'UPDATE complemento_grupos SET ordem = ? WHERE id_restaurante = ? AND id = ? AND ativo = 1',
            'opcoes' => 'UPDATE complementos SET ordem = ? WHERE id_restaurante = ? AND id = ? AND ativo = 1 AND id_grupo = ?',
            'ligacoes' => 'UPDATE produto_complemento_grupos SET ordem = ? WHERE id_restaurante = ? AND id_grupo = ? AND id_produto = ?',
            default => throw new \InvalidArgumentException('Escopo inválido.'),
        };
        $q = $this->db->prepare($sql);
        foreach ($ids as $posicao => $id) {
            $params = [$posicao, $restaurante, $id];
            if ($pai !== null && !($tipo === 'produtos' && $pai === '0')) {
                $params[] = $pai;
            }
            $q->execute($params);
        }
    }
}
