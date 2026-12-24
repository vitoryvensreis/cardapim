<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Estoque;

use Cardapim\Shared\Esquema;
use PDO;

/** Produtos do cardapio e suas fichas tecnicas. Toda consulta filtra por id_restaurante. */
final class ProdutoRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function listar(int $idRestaurante): array
    {
        // Estoque contado no proprio produto: id do insumo proprio (para o "Chegou mais" da lista).
        $proprio = \Cardapim\Shared\Esquema::tem($this->db, 'estoque_produto');
        $query = $this->db->prepare(
            'SELECT p.id, p.nome, p.imagem_path, p.preco, p.unidade_venda, p.codigo, p.id_categoria, c.nome AS categoria, p.controla_estoque, p.disponivel, p.ativo,
                    ' . ($proprio ? 'ip.id' : 'NULL') . ' AS id_insumo_proprio, ' . ($proprio ? 'ip.estoque_atual' : 'NULL') . ' AS saldo_proprio
             FROM produtos p
             LEFT JOIN categorias c ON c.id = p.id_categoria AND c.id_restaurante = p.id_restaurante
             ' . ($proprio ? 'LEFT JOIN insumos ip ON ip.id_produto_proprio = p.id AND ip.id_restaurante = p.id_restaurante AND ip.excluido_em IS NULL' : '') . '
             WHERE p.id_restaurante = ? AND p.ativo = 1
             ORDER BY c.ordem IS NULL, c.ordem, c.nome, p.ordem, p.nome'
        );
        $query->execute([$idRestaurante]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $idRestaurante, int $id): ?array
    {
        $query = $this->db->prepare(
            'SELECT p.id, p.nome, p.descricao, p.preco, p.unidade_venda, p.venda_minima, p.codigo, p.imagem_path, p.id_categoria, c.nome AS categoria, p.controla_estoque, p.disponivel, p.ativo' . (Esquema::tem($this->db, 'agendamentos')
                ? ', p.permite_agendamento, p.agendamento_antecedencia_minutos, p.agendamento_prazo_maximo_minutos' : '') . '
             FROM produtos p
             LEFT JOIN categorias c ON c.id = p.id_categoria AND c.id_restaurante = p.id_restaurante
             WHERE p.id = ? AND p.id_restaurante = ?'
        );
        $query->execute([$id, $idRestaurante]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array{id_insumo:int,nome:string,unidade:string,quantidade:string}> */
    public function ficha(int $idRestaurante, int $idProduto): array
    {
        $flag = Esquema::tem($this->db, 'insumo_sem_controle') ? 'pi.controla_estoque' : '1';
        $query = $this->db->prepare(
            'SELECT pi.id_insumo, i.nome, i.unidade, pi.quantidade, ' . $flag . ' AS linha_controla_estoque
             FROM produto_insumos pi
             JOIN insumos i ON i.id = pi.id_insumo AND i.id_restaurante = pi.id_restaurante
             WHERE pi.id_produto = ? AND pi.id_restaurante = ?
             ORDER BY i.nome'
        );
        $query->execute([$idProduto, $idRestaurante]);
        return array_map(static fn (array $r): array => [
            'id_insumo' => (int) $r['id_insumo'], 'nome' => (string) $r['nome'], 'unidade' => (string) $r['unidade'], 'quantidade' => $r['quantidade'] === null ? null : (string) $r['quantidade'], 'linha_controla_estoque' => (int) $r['linha_controla_estoque'],
        ], $query->fetchAll(PDO::FETCH_ASSOC));
    }

    public function nomeEmUso(int $idRestaurante, string $nome, ?int $ignorarId = null): bool
    {
        return $this->emUso('LOWER(nome) = LOWER(?)', $idRestaurante, $nome, $ignorarId);
    }

    public function codigoEmUso(int $idRestaurante, string $codigo, ?int $ignorarId = null): bool
    {
        return $this->emUso('codigo = ?', $idRestaurante, $codigo, $ignorarId);
    }

    /** @param array{nome:string,descricao:?string,preco:string,unidade_venda?:string,venda_minima?:?string,codigo:?string,id_categoria:?int,controla_estoque:int,disponivel:int} $d */
    public function criar(int $idRestaurante, array $d): int
    {
        $ordem = $this->proximaOrdem($idRestaurante, $d['id_categoria']);
        $this->db->prepare(
            'INSERT INTO produtos (id_restaurante, id_categoria, nome, descricao, preco, unidade_venda, venda_minima, codigo, controla_estoque, disponivel, ordem)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$idRestaurante, $d['id_categoria'], $d['nome'], $d['descricao'], $d['preco'], $d['unidade_venda'] ?? 'un', $d['venda_minima'] ?? null,
            $d['codigo'], $d['controla_estoque'], $d['disponivel'], $ordem]);
        $id = $this->db->prepare('SELECT id FROM produtos WHERE id_restaurante = ? AND nome = ?');
        $id->execute([$idRestaurante, $d['nome']]);
        $idProduto = (int) $id->fetchColumn();
        $this->salvarAgendamento($idRestaurante, $idProduto, $d);
        return $idProduto;
    }

    /** @param array{nome:string,descricao:?string,preco:string,unidade_venda?:string,venda_minima?:?string,codigo:?string,id_categoria:?int,controla_estoque:int,disponivel:int} $d */
    public function atualizar(int $idRestaurante, int $id, array $d): void
    {
        $q = $this->db->prepare('SELECT id_categoria FROM produtos WHERE id = ? AND id_restaurante = ?'
            . ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $q->execute([$id, $idRestaurante]);
        $atual = $q->fetch(PDO::FETCH_ASSOC);
        if ($atual === false) {
            return;
        }
        $categoriaAnterior = $atual['id_categoria'] === null ? null : (int) $atual['id_categoria'];
        $categoriaNova = $d['id_categoria'] === null ? null : (int) $d['id_categoria'];
        $params = [$d['id_categoria'], $d['nome'], $d['descricao'], $d['preco'], $d['unidade_venda'] ?? 'un', $d['venda_minima'] ?? null,
            $d['codigo'], $d['controla_estoque'], $d['disponivel']];
        $set = 'id_categoria = ?, nome = ?, descricao = ?, preco = ?, unidade_venda = ?, venda_minima = ?, codigo = ?, controla_estoque = ?, disponivel = ?';
        if ($categoriaAnterior !== $categoriaNova) {
            $set .= ', ordem = ?';
            $params[] = $this->proximaOrdem($idRestaurante, $categoriaNova);
        }
        $this->db->prepare('UPDATE produtos SET ' . $set . ' WHERE id = ? AND id_restaurante = ?')
            ->execute([...$params, $id, $idRestaurante]);
        $this->salvarAgendamento($idRestaurante, $id, $d);
    }

    /** Cadastros antigos que nao enviam a agenda preservam a configuracao. */
    private function salvarAgendamento(int $idRestaurante, int $id, array $d): void
    {
        if (!array_key_exists('permite_agendamento', $d) || !Esquema::tem($this->db, 'agendamentos')) {
            return;
        }
        $this->db->prepare('UPDATE produtos SET permite_agendamento = ?, agendamento_antecedencia_minutos = ?,
            agendamento_prazo_maximo_minutos = ? WHERE id = ? AND id_restaurante = ?')
            ->execute([$d['permite_agendamento'], $d['agendamento_antecedencia_minutos'],
                $d['agendamento_prazo_maximo_minutos'], $id, $idRestaurante]);
    }

    /** Novos produtos ficam no fim da categoria, sem alterar os demais. */
    private function proximaOrdem(int $idRestaurante, ?int $idCategoria): int
    {
        $q = $this->db->prepare('SELECT COALESCE(MAX(ordem), 0) + 1 FROM produtos WHERE id_restaurante = ? AND ativo = 1 AND '
            . ($idCategoria === null ? 'id_categoria IS NULL' : 'id_categoria = ?'));
        $q->execute($idCategoria === null ? [$idRestaurante] : [$idRestaurante, $idCategoria]);
        return min(65535, (int) $q->fetchColumn());
    }

    /** Porcoes do cardapio online (produto por quilo/litro), em ordem. @return list<string> decimais ("0.500") */
    public function porcoes(int $idRestaurante, int $idProduto): array
    {
        $q = $this->db->prepare('SELECT quantidade FROM produto_porcoes WHERE id_produto = ? AND id_restaurante = ? ORDER BY ordem, quantidade');
        $q->execute([$idProduto, $idRestaurante]);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Substitui as porcoes do cardapio online. Chamar dentro de transacao.
     * @param list<string> $porcoes decimais ("0.250"), ja validados e em ordem
     */
    public function salvarPorcoes(int $idRestaurante, int $idProduto, array $porcoes): void
    {
        $this->db->prepare('DELETE FROM produto_porcoes WHERE id_produto = ? AND id_restaurante = ?')->execute([$idProduto, $idRestaurante]);
        $insert = $this->db->prepare('INSERT INTO produto_porcoes (id_restaurante, id_produto, quantidade, ordem) VALUES (?, ?, ?, ?)');
        foreach (array_values($porcoes) as $ordem => $quantidade) {
            $insert->execute([$idRestaurante, $idProduto, $quantidade, $ordem]);
        }
    }

    /** Foto do produto (caminho publico de ImagemCardapio, ou null para tirar). */
    public function definirImagem(int $idRestaurante, int $id, ?string $caminho): void
    {
        $this->db->prepare('UPDATE produtos SET imagem_path = ? WHERE id = ? AND id_restaurante = ?')->execute([$caminho, $id, $idRestaurante]);
    }

    public function definirDisponivel(int $idRestaurante, int $id, bool $disponivel): void
    {
        $this->db->prepare('UPDATE produtos SET disponivel = ? WHERE id = ? AND id_restaurante = ?')->execute([$disponivel ? 1 : 0, $id, $idRestaurante]);
    }

    /**
     * Substitui a ficha tecnica inteira. Chamar dentro de transacao.
     * @param array<int,string> $itens id_insumo => quantidade decimal ("0.080")
     */
    public function salvarFicha(int $idRestaurante, int $idProduto, array $itens): void
    {
        $this->db->prepare('DELETE FROM produto_insumos WHERE id_produto = ? AND id_restaurante = ?')->execute([$idProduto, $idRestaurante]);
        $novo = Esquema::tem($this->db, 'insumo_sem_controle');
        $insert = $this->db->prepare('INSERT INTO produto_insumos (id_restaurante, id_produto, id_insumo, quantidade'
            . ($novo ? ', controla_estoque) VALUES (?, ?, ?, ?, ?)' : ') VALUES (?, ?, ?, ?)'));
        foreach ($itens as $idInsumo => $linha) {
            $quantidade = is_array($linha) ? $linha['quantidade'] : $linha;
            $controla = is_array($linha) ? (int) ($linha['linha_controla_estoque'] ?? 1) : 1;
            $params = [$idRestaurante, $idProduto, $idInsumo, $quantidade];
            if ($novo) {
                $params[] = $controla;
            }
            $insert->execute($params);
        }
    }

    /** Ja foi vendido? (produto com pedidos nao e apagado: e arquivado para manter o historico) */
    public function temPedidos(int $idRestaurante, int $id): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM pedido_itens WHERE id_produto = ? AND id_restaurante = ? LIMIT 1');
        $q->execute([$id, $idRestaurante]);
        return $q->fetchColumn() !== false;
    }

    /** Itens importados/publicados pelo iFood mantem FK para o produto, mesmo sem pedidos. */
    public function temVinculoIfood(int $idRestaurante, int $id): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM ifood_itens WHERE id_produto = ? AND id_restaurante = ? LIMIT 1');
        $q->execute([$id, $idRestaurante]);
        return $q->fetchColumn() !== false;
    }

    /** Arquiva: some do cardapio e do painel, libera o nome e o codigo, e os pedidos antigos continuam intactos. */
    public function arquivar(int $idRestaurante, int $id, string $nome): void
    {
        $sufixo = ' (arquivado ' . $id . ')';
        $this->db->prepare('UPDATE produtos SET ativo = 0, disponivel = 0, codigo = NULL, nome = ?, atualizado_em = CURRENT_TIMESTAMP WHERE id = ? AND id_restaurante = ?')
            ->execute([mb_substr($nome, 0, 150 - mb_strlen($sufixo)) . $sufixo, $id, $idRestaurante]);
    }

    /** Exclui produto e ficha. Chamar dentro de transacao. */
    public function excluir(int $idRestaurante, int $id): void
    {
        $this->db->prepare('DELETE FROM produto_insumos WHERE id_produto = ? AND id_restaurante = ?')->execute([$id, $idRestaurante]);
        $this->db->prepare('DELETE FROM produto_porcoes WHERE id_produto = ? AND id_restaurante = ?')->execute([$id, $idRestaurante]);
        $this->db->prepare('DELETE FROM produtos WHERE id = ? AND id_restaurante = ?')->execute([$id, $idRestaurante]);
    }

    private function emUso(string $condicao, int $idRestaurante, string $valor, ?int $ignorarId): bool
    {
        $query = $this->db->prepare('SELECT id FROM produtos WHERE id_restaurante = ? AND ' . $condicao);
        $query->execute([$idRestaurante, $valor]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ((int) $id !== $ignorarId) {
                return true;
            }
        }
        return false;
    }
}
