<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Inventory\DisponibilidadeProdutos;
use Cardapim\Modules\Inventory\ControleInsumo;
use Cardapim\Shared\Esquema;
use PDO;

/**
 * Cardapio do iFood ligado aos produtos do restaurante.
 * - Ligacao automatica: mesmo codigo (codigo PDV do iFood = codigo do produto) ou mesmo nome.
 * - Venda no iFood baixa o estoque do produto ligado (ImportarPedidoIfood).
 * - Disponibilidade do produto (estoque da ficha tecnica, pausa, arquivado) vai para o iFood: so envia o que mudou.
 */
final class IfoodCatalogo
{
    public function __construct(private readonly PDO $db, private readonly int $idRestaurante)
    {
    }

    /** Busca os itens no iFood, guarda e liga automaticamente os que tiverem o mesmo codigo ou nome. @return array{total:int, novos:int, ligados:int} */
    public function importar(IfoodConta $conta, bool $ligarAutomaticamente = true): array
    {
        $loja = $conta->loja() ?? throw new IntegracaoErro('Escolha a loja do iFood primeiro.');
        $token = $conta->token();
        // Consultar TODOS os catalogos antes de alterar o cache. Se uma pagina falhar,
        // os vinculos e as contagens anteriores permanecem intactos.
        $vistos = [];
        foreach ($conta->api()->catalogos($token, $loja) as $catalogo) {
            foreach ($conta->api()->itensCatalogo($token, $loja, $catalogo) as $item) {
                $vistos[$item['id']] = $item; // o mesmo item pode constar em mais de um catalogo
            }
        }

        $novos = 0;
        $publicados = $this->publicadosDaqui();
        $this->db->beginTransaction();
        try {
            foreach ($vistos as $item) {
                if ($this->guardar($item['id'], $item['nome'], $item['codigo'], $item['produto'], $item['categoria'], $item['preco'], $item['status'])) {
                    $novos++;
                    if (isset($publicados[$item['id']])) {
                        $this->db->prepare("UPDATE ifood_itens SET id_produto = ?, vinculo = 'automatico' WHERE id_restaurante = ? AND ifood_item_id = ? AND id_produto IS NULL")
                            ->execute([$publicados[$item['id']], $this->idRestaurante, $item['id']]);
                    }
                }
            }

            // ifood_itens e cache de catalogo, nao historico de pedidos: itens que
            // desapareceram de um snapshot completo nao podem inflar o resumo.
            $q = $this->db->prepare('SELECT id, ifood_item_id FROM ifood_itens WHERE id_restaurante = ?');
            $q->execute([$this->idRestaurante]);
            $antigos = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $linha) {
                if (!isset($vistos[(string) $linha['ifood_item_id']])) {
                    $antigos[] = (int) $linha['id'];
                }
            }
            foreach (array_chunk($antigos, 500) as $lote) {
                $marcadores = implode(',', array_fill(0, count($lote), '?'));
                $this->db->prepare('DELETE FROM ifood_itens WHERE id_restaurante = ? AND id IN (' . $marcadores . ')')
                    ->execute([$this->idRestaurante, ...$lote]);
            }
            $ligados = $ligarAutomaticamente ? $this->ligarAutomatico() : 0;
            $this->db->commit();
        } catch (\Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
        return ['total' => count($vistos), 'novos' => $novos, 'ligados' => $ligados];
    }

    /**
     * Itens publicados por aqui: id no iFood => produto. O iFood demora ate alguns minutos para listar um item novo; se a tela
     * for aberta antes, a linha some do cache e volta depois. Com isto ela volta ja ligada ao produto certo.
     * @return array<string,int>
     */
    private function publicadosDaqui(): array
    {
        if (!IfoodPublicacao::disponivel($this->db)) {
            return [];
        }
        $q = $this->db->prepare("SELECT v.ifood_id, p.id FROM ifood_catalogo_vinculos v JOIN produtos p ON p.id = v.id_local AND p.id_restaurante = v.id_restaurante
            WHERE v.id_restaurante = ? AND v.tipo = 'item'");
        $q->execute([$this->idRestaurante]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Grava ou atualiza um item do iFood. true = item novo. Se o iFood mostra outra situacao, envia de novo na proxima rodada. */
    public function guardar(string $idItem, string $nome, ?string $codigo, ?string $idProdutoIfood = null, ?string $categoria = null, ?float $preco = null, ?string $status = null): bool
    {
        $agora = date('Y-m-d H:i:s');
        $q = $this->db->prepare('SELECT id FROM ifood_itens WHERE id_restaurante = ? AND ifood_item_id = ?');
        $q->execute([$this->idRestaurante, $idItem]);
        $id = $q->fetchColumn();
        if ($id === false) {
            $this->db->prepare('INSERT INTO ifood_itens (id_restaurante, ifood_item_id, ifood_produto_id, nome, codigo_externo, categoria, preco, status_ifood, visto_em, criado_em, atualizado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->idRestaurante, $idItem, $idProdutoIfood, $nome, $codigo, $categoria, $preco !== null ? number_format($preco, 2, '.', '') : null, $status, $agora, $agora, $agora]);
            return true;
        }
        $this->db->prepare('UPDATE ifood_itens SET nome = ?, codigo_externo = COALESCE(?, codigo_externo), ifood_produto_id = COALESCE(?, ifood_produto_id),
                categoria = COALESCE(?, categoria), preco = COALESCE(?, preco), status_ifood = COALESCE(?, status_ifood),
                enviado_status = CASE WHEN ? IS NOT NULL AND enviado_status IS NOT NULL AND enviado_status <> ? THEN NULL ELSE enviado_status END,
                visto_em = ?, atualizado_em = ?
            WHERE id = ? AND id_restaurante = ?')
            ->execute([$nome, $codigo, $idProdutoIfood, $categoria, $preco !== null ? number_format($preco, 2, '.', '') : null, $status, $status, (string) $status,
                $agora, $agora, (int) $id, $this->idRestaurante]);
        return false;
    }

    /** Liga os itens ainda soltos ao produto de mesmo codigo ou, se nao houver, de mesmo nome. @return int quantos ligou */
    public function ligarAutomatico(): int
    {
        $q = $this->db->prepare('SELECT id, nome, codigo_externo FROM ifood_itens WHERE id_restaurante = ? AND id_produto IS NULL');
        $q->execute([$this->idRestaurante]);
        $ligados = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $produto = $this->produtoParecido($item['codigo_externo'] !== null ? (string) $item['codigo_externo'] : null, (string) $item['nome']);
            if ($produto !== null) {
                $this->db->prepare("UPDATE ifood_itens SET id_produto = ?, vinculo = 'automatico', enviado_status = NULL, enviado_estoque = NULL WHERE id = ? AND id_restaurante = ? AND id_produto IS NULL")
                    ->execute([$produto, (int) $item['id'], $this->idRestaurante]);
                $ligados++;
            }
        }
        return $ligados;
    }

    /**
     * Produto do restaurante para um item vindo em pedido: ligacao do proprio item, outro item do iFood com o mesmo
     * codigo PDV ou o mesmo nome ja ligado (so se todos apontam para o mesmo produto), ou produto daqui com o mesmo
     * codigo/nome. Achado por codigo ou nome, o item novo fica ligado sozinho (o iFood pode recriar o item com outro id).
     */
    public function produtoDoItem(?string $idItem, ?string $codigo, string $nome): ?int
    {
        if ($idItem !== null) {
            $q = $this->db->prepare('SELECT id_produto FROM ifood_itens WHERE id_restaurante = ? AND ifood_item_id = ? AND id_produto IS NOT NULL');
            $q->execute([$this->idRestaurante, $idItem]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }
        $produto = null;
        if ($codigo !== null) {
            $produto = $this->unicoLigado('codigo_externo = ?', [$codigo], $idItem);
        }
        if ($produto === null && trim($nome) !== '') {
            $produto = $this->unicoLigado('LOWER(nome) = ?', [mb_strtolower(trim($nome))], $idItem);
        }
        $produto ??= $this->produtoParecido($codigo, $nome);
        if ($produto !== null && $idItem !== null) {
            $this->db->prepare("UPDATE ifood_itens SET id_produto = ?, vinculo = 'automatico' WHERE id_restaurante = ? AND ifood_item_id = ? AND id_produto IS NULL")
                ->execute([$produto, $this->idRestaurante, $idItem]);
        }
        return $produto;
    }

    /** Produto ligado a outros itens do iFood que batem com a condicao, se todos apontam para o MESMO produto. @param list<string> $valores */
    private function unicoLigado(string $condicao, array $valores, ?string $menosItem): ?int
    {
        $sql = 'SELECT DISTINCT id_produto FROM ifood_itens WHERE id_restaurante = ? AND id_produto IS NOT NULL AND ' . $condicao;
        $params = [$this->idRestaurante, ...$valores];
        if ($menosItem !== null) {
            $sql .= ' AND ifood_item_id <> ?';
            $params[] = $menosItem;
        }
        $q = $this->db->prepare($sql);
        $q->execute($params);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /** Liga (ou solta, com null) um item a um produto deste restaurante. */
    public function ligar(int $idItem, ?int $idProduto): bool
    {
        if ($idProduto !== null) {
            $p = $this->db->prepare('SELECT 1 FROM produtos WHERE id = ? AND id_restaurante = ? AND ativo = 1');
            $p->execute([$idProduto, $this->idRestaurante]);
            if ($p->fetchColumn() === false) {
                return false;
            }
        }
        $u = $this->db->prepare('UPDATE ifood_itens SET id_produto = ?, vinculo = ?, enviado_status = NULL, enviado_estoque = NULL, ultimo_erro = NULL WHERE id = ? AND id_restaurante = ?');
        $u->execute([$idProduto, $idProduto !== null ? 'manual' : null, $idItem, $this->idRestaurante]);
        return $u->rowCount() === 1 || $this->existe($idItem);
    }

    /** @return list<array<string,mixed>> itens com o produto ligado e o que o sistema quer mostrar no iFood */
    public function itens(): array
    {
        $novo = Esquema::tem($this->db, 'insumo_sem_controle');
        $q = $this->db->prepare('SELECT i.id, i.ifood_item_id, i.nome, i.codigo_externo, i.categoria, i.preco, i.status_ifood, i.id_produto, i.vinculo,
                i.enviado_status, i.enviado_estoque, i.sincronizado_em, i.ultimo_erro, p.nome AS produto_nome, p.ativo AS produto_ativo'
                . ($novo ? ', i.pausa_insumo_versao, i.pausa_insumo_confirmada, i.pausa_insumo_gerenciada' : ', 0 AS pausa_insumo_versao, 0 AS pausa_insumo_confirmada, 0 AS pausa_insumo_gerenciada') . '
            FROM ifood_itens i LEFT JOIN produtos p ON p.id = i.id_produto AND p.id_restaurante = i.id_restaurante
            WHERE i.id_restaurante = ? ORDER BY i.categoria, i.nome, i.id');
        $q->execute([$this->idRestaurante]);
        $itens = $q->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_values(array_filter(array_map(static fn (array $i): int => (int) $i['id_produto'], $itens)));
        $disp = $ids !== [] ? (new DisponibilidadeProdutos($this->db))->verificar($this->idRestaurante, $ids) : [];
        foreach ($itens as &$i) {
            $d = $i['id_produto'] !== null ? ($disp[(int) $i['id_produto']] ?? null) : null;
            $i['desejado'] = $d === null ? null : (self::vende($d) ? 'AVAILABLE' : 'UNAVAILABLE');
            $i['pausa_pendente'] = $d !== null && (
                (string) $i['pausa_insumo_versao'] !== (string) $i['pausa_insumo_confirmada']
                || ((!empty($d['pausa_insumo']) || (int) $i['pausa_insumo_gerenciada'] === 1) && $i['desejado'] !== $i['enviado_status'])
            );
            $i['porcoes'] = $d['porcoes'] ?? null;
            $i['restante'] = $d['restante'] ?? null;
            $i['unidade'] = $d['unidade'] ?? 'un';
        }
        unset($i);
        return $itens;
    }

    /** @return list<array{id:int,nome:string}> produtos ativos para escolher na ligacao */
    public function produtos(): array
    {
        $q = $this->db->prepare('SELECT id, nome FROM produtos WHERE id_restaurante = ? AND ativo = 1 ORDER BY nome');
        $q->execute([$this->idRestaurante]);
        return array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'nome' => (string) $p['nome']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Persiste a intencao na mesma transacao da pausa; a rotina existente envia o estado vigente. */
    public function marcarPausaInsumo(array $idsProdutos): int
    {
        if ($idsProdutos === [] || !Esquema::tem($this->db, 'insumo_sem_controle')) {
            return 0;
        }
        $total = 0;
        foreach (array_chunk(array_values(array_unique(array_map('intval', $idsProdutos))), 500) as $ids) {
            $q = $this->db->prepare('UPDATE ifood_itens SET pausa_insumo_versao = pausa_insumo_versao + 1
                WHERE id_restaurante = ? AND id_produto IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $q->execute([$this->idRestaurante, ...$ids]);
            $total += $q->rowCount();
        }
        return $total;
    }

    /**
     * Envia ao iFood a disponibilidade (e a quantidade, quando o produto controla estoque) dos itens ligados.
     * So envia o que mudou desde o ultimo envio aceito; $forcar envia tudo de novo.
     * @return array{enviados:int, erros:int, ultimo_erro:?string}
     */
    public function sincronizar(IfoodConta $conta, bool $forcar = false, bool $somenteArquivados = false): array
    {
        // O cron e o envio manual usam a mesma trava por restaurante. Nao manter
        // transacao MySQL aberta durante chamadas HTTP.
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $this->sincronizarItens($conta, $forcar, $somenteArquivados);
        }
        $chave = 'cardapim-ifood-catalogo-' . $this->idRestaurante;
        $q = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $q->execute([$chave]);
        if ((int) $q->fetchColumn() !== 1) {
            return ['enviados' => 0, 'erros' => 1, 'ultimo_erro' => 'Já existe uma atualização do cardápio em andamento.'];
        }
        try {
            return $this->sincronizarItens($conta, $forcar, $somenteArquivados);
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$chave]);
        }
    }

    private function sincronizarItens(IfoodConta $conta, bool $forcar, bool $somenteArquivados): array
    {
        $loja = $conta->loja();
        if ($loja === null) {
            return ['enviados' => 0, 'erros' => 0, 'ultimo_erro' => null];
        }
        // Pausa de insumo e arquivamento propagam mesmo com sincronizacao quantitativa desligada.
        $novo = Esquema::tem($this->db, 'insumo_sem_controle');
        $liberado = ControleInsumo::liberado($this->db);
        $temPausados = false;
        if ($somenteArquivados && $liberado) {
            $q = $this->db->prepare('SELECT 1 FROM insumos WHERE id_restaurante = ? AND ativo = 0 AND excluido_em IS NULL LIMIT 1');
            $q->execute([$this->idRestaurante]);
            $temPausados = $q->fetchColumn() !== false;
        }
        $sql = 'SELECT i.id, i.ifood_item_id, i.ifood_produto_id, i.id_produto, i.enviado_status, i.enviado_estoque, p.ativo AS produto_ativo'
            . ($novo ? ', i.pausa_insumo_versao, i.pausa_insumo_confirmada, i.pausa_insumo_gerenciada' : ', 0 AS pausa_insumo_versao, 0 AS pausa_insumo_confirmada, 0 AS pausa_insumo_gerenciada') . '
            FROM ifood_itens i JOIN produtos p ON p.id = i.id_produto AND p.id_restaurante = i.id_restaurante
            WHERE i.id_restaurante = ? AND i.id_produto IS NOT NULL';
        if ($somenteArquivados && !$temPausados) {
            $sql .= $novo ? ' AND (p.ativo = 0 OR i.pausa_insumo_versao <> i.pausa_insumo_confirmada OR i.pausa_insumo_gerenciada = 1)' : ' AND p.ativo = 0';
        }
        $q = $this->db->prepare($sql . ' ORDER BY i.id');
        $q->execute([$this->idRestaurante]);
        $itens = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($itens === []) {
            return ['enviados' => 0, 'erros' => 0, 'ultimo_erro' => null];
        }
        $disp = (new DisponibilidadeProdutos($this->db))->verificar($this->idRestaurante, array_map(static fn (array $i): int => (int) $i['id_produto'], $itens));
        $token = null;
        $enviados = 0;
        $erros = 0;
        $ultimoErro = null;
        $agora = date('Y-m-d H:i:s');
        foreach ($itens as $item) {
            $d = $disp[(int) $item['id_produto']] ?? ['disponivel' => false, 'porcoes' => 0];
            $status = self::vende($d) ? 'AVAILABLE' : 'UNAVAILABLE';
            // Produto por peso: so liga/desliga (o estoque do iFood conta unidades).
            $quantidade = !$somenteArquivados && $d['porcoes'] !== null && $item['ifood_produto_id'] !== null && ($d['unidade'] ?? 'un') === 'un' ? min((int) $d['porcoes'], 9999) : null;
            $pendente = (string) $item['pausa_insumo_versao'] !== (string) $item['pausa_insumo_confirmada'];
            $pausaInsumo = $liberado && !empty($d['pausa_insumo']);
            $gerenciada = (int) $item['pausa_insumo_gerenciada'] === 1;
            if ($somenteArquivados && (int) $item['produto_ativo'] === 1 && !$pendente && !$pausaInsumo && !$gerenciada) {
                continue; // respeitar a escolha de nao sincronizar os demais itens
            }
            $novaGerenciada = ($pendente || $pausaInsumo || $gerenciada) && $status === 'UNAVAILABLE';
            // Nao inventar saldo alto para representar estoque ilimitado. Remover o limite anterior
            // antes de liberar o item. Se ainda esta pausado, manter o ultimo saldo conhecido.
            $removerLimite = $novo && $liberado && !$somenteArquivados
                && $status === 'AVAILABLE' && $d['porcoes'] === null && ($d['unidade'] ?? 'un') === 'un'
                && $item['ifood_produto_id'] !== null && $item['enviado_estoque'] !== null;
            $mudouStatus = $forcar || $pendente || $removerLimite || $gerenciada !== $novaGerenciada || $item['enviado_status'] !== $status;
            $mudouQtd = $quantidade !== null && ($forcar || $item['enviado_estoque'] === null || (int) $item['enviado_estoque'] !== $quantidade);
            if (!$mudouStatus && !$mudouQtd) {
                continue;
            }
            try {
                $token ??= $conta->token();
                $erroQtd = null;
                if ($removerLimite) {
                    $conta->api()->removerEstoqueProduto($token, $loja, (string) $item['ifood_produto_id']);
                }
                if ($mudouQtd) {
                    try {
                        $conta->api()->estoqueProduto($token, $loja, (string) $item['ifood_produto_id'], (int) $quantidade);
                    } catch (IntegracaoErro $e) {
                        if ($e->getCode() < 400 || $e->getCode() >= 500 || $e->getCode() === 401 || $e->getCode() === 429) {
                            throw $e;
                        }
                        // A loja pode nao usar o controle de quantidade do iFood: segue so com a disponibilidade.
                        $erroQtd = 'O iFood não aceitou a quantidade; só a disponibilidade é enviada.';
                    }
                }
                if ($mudouStatus) {
                    $conta->api()->disponibilidadeItem($token, $loja, (string) $item['ifood_item_id'], $status === 'AVAILABLE');
                }
                // Confirma somente a versao efetivamente enviada. Uma nova pausa durante HTTP continua pendente.
                $estoqueEnviado = $somenteArquivados ? $item['enviado_estoque'] : $quantidade;
                if ($novo && !$removerLimite && ($quantidade === null || $erroQtd !== null)) {
                    $estoqueEnviado = $item['enviado_estoque'];
                }
                $params = [$status, $estoqueEnviado, $status, $agora, $erroQtd];
                if ($novo) {
                    $params[] = $item['pausa_insumo_versao'];
                    $params[] = $novaGerenciada ? 1 : 0;
                }
                $this->db->prepare('UPDATE ifood_itens SET enviado_status = ?, enviado_estoque = ?, status_ifood = ?, sincronizado_em = ?, ultimo_erro = ?'
                    . ($novo ? ', pausa_insumo_confirmada = ?, pausa_insumo_gerenciada = ?' : '')
                    . ' WHERE id = ? AND id_restaurante = ? AND id_produto = ?')
                    ->execute([...$params, (int) $item['id'], $this->idRestaurante, (int) $item['id_produto']]);
                $enviados++;
            } catch (IntegracaoErro $e) {
                $erros++;
                $ultimoErro = $e->getMessage();
                $this->db->prepare('UPDATE ifood_itens SET ultimo_erro = ? WHERE id = ? AND id_restaurante = ?')
                    ->execute([mb_substr($e->getMessage(), 0, 255), (int) $item['id'], $this->idRestaurante]);
                if ($e->getCode() === 401 || $e->getCode() === 429 || $e->getCode() === 0) {
                    break; // acesso recusado, limite de chamadas ou iFood fora: tenta na proxima rodada
                }
            }
        }
        return ['enviados' => $enviados, 'erros' => $erros, 'ultimo_erro' => $ultimoErro];
    }

    /** @param array{disponivel:bool, porcoes:?int} $d */
    private static function vende(array $d): bool
    {
        return $d['disponivel'] && ($d['porcoes'] === null || $d['porcoes'] > 0);
    }

    private function produtoParecido(?string $codigo, string $nome): ?int
    {
        if ($codigo !== null && $codigo !== '') {
            $q = $this->db->prepare('SELECT id FROM produtos WHERE id_restaurante = ? AND codigo = ? AND ativo = 1');
            $q->execute([$this->idRestaurante, $codigo]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }
        $nome = trim($nome);
        if ($nome === '') {
            return null;
        }
        $q = $this->db->prepare('SELECT id FROM produtos WHERE id_restaurante = ? AND LOWER(nome) = ? AND ativo = 1');
        $q->execute([$this->idRestaurante, mb_strtolower($nome)]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    private function existe(int $idItem): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM ifood_itens WHERE id = ? AND id_restaurante = ?');
        $q->execute([$idItem, $this->idRestaurante]);
        return $q->fetchColumn() !== false;
    }
}
