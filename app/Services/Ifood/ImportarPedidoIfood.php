<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Catalog\Combo;
use Cardapim\Modules\Catalog\Complementos;
use Cardapim\Modules\Catalog\MeioAMeio;
use Cardapim\Modules\Entrega\TextoLocal;
use Cardapim\Modules\Inventory\BaixaEstoque;
use Cardapim\Modules\Inventory\QuantidadeVenda;
use Cardapim\Modules\Inventory\EstoqueInsuficiente;
use Cardapim\Modules\Inventory\Quantidade;
use Cardapim\Realtime\TempoReal;
use Cardapim\Repositories\PedidoRepository;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Grava o pedido do iFood no sistema: aparece no delivery do caixa (com o aviso de pedido novo),
 * baixa o estoque dos produtos ligados e, se o gerente quiser, ja aceita no iFood.
 * O pedido ja foi vendido no iFood: se faltar estoque no sistema, entra mesmo assim com um aviso.
 */
final class ImportarPedidoIfood
{
    public function __construct(private readonly PDO $db, private readonly int $idRestaurante)
    {
    }

    /**
     * @param array<string,mixed> $pedidoIfood resposta do iFood (GET /order/v1.0/orders/{id})
     * @return array{id:int, numero:int, novo:bool}
     */
    public function importar(array $pedidoIfood, bool $aceitarAutomatico): array
    {
        $p = PedidoIfood::converter($pedidoIfood);
        $existente = $this->existente($p['ifood_id']);
        if ($existente !== null) {
            return $existente + ['novo' => false];
        }
        $catalogo = new IfoodCatalogo($this->db, $this->idRestaurante);
        foreach ($p['itens'] as &$item) {
            // Pedido de teste: o iFood troca o nome de TODOS os itens. Esse nome nao identifica nada e nao pode ir para o cardapio.
            $nomeDeTeste = self::nomeDeTeste($item['nome_ifood']);
            if ($item['ifood_item_id'] !== null && !$nomeDeTeste) {
                $catalogo->guardar($item['ifood_item_id'], $item['nome_ifood'] !== '' ? $item['nome_ifood'] : $item['nome'], $item['codigo_externo']);
            }
            $item['id_produto'] = $catalogo->produtoDoItem($item['ifood_item_id'], $item['codigo_externo'], $nomeDeTeste ? '' : $item['nome_ifood'])
                ?? $this->meioPelosSabores($item);
            $item['id_produto'] = $this->conferirPizza($item);
        }
        unset($item);

        for ($tentativa = 1; ; $tentativa++) {
            try {
                $gravado = $this->gravar($p, $aceitarAutomatico);
                if ($aceitarAutomatico) {
                    // Aceito sozinho: as vias de producao saem agora (fora da transacao do pedido).
                    \Cardapim\Services\Impressao\FilaImpressao::producaoDoSistema($this->db, $this->idRestaurante, $gravado['id']);
                }
                return $gravado + ['novo' => true];
            } catch (\PDOException $erro) {
                // Numero repetido (outro pedido entrou no mesmo instante) ou o mesmo pedido gravado em paralelo.
                if ($erro->getCode() !== '23000' || $tentativa >= 3) {
                    throw $erro;
                }
                $existente = $this->existente($p['ifood_id']);
                if ($existente !== null) {
                    return $existente + ['novo' => false];
                }
            }
        }
    }

    private static function nomeDeTeste(string $nome): bool
    {
        return str_starts_with(TextoLocal::chave($nome), 'pedido de teste');
    }

    /**
     * Pizza ligada sozinha a um produto que NAO e Meio a Meio (ex.: um combo com o mesmo nome num pedido de teste): os sabores
     * escolhidos valem mais. Corrige a ligacao guardada. A ligacao feita pelo gerente nunca e trocada.
     * @param array<string,mixed> $item item de PedidoIfood, com id_produto
     */
    private function conferirPizza(array $item): ?int
    {
        $atual = $item['id_produto'];
        if ($atual === null || !OpcoesIfood::temSabores($item['opcoes'] ?? []) || !MeioAMeio::ativo($this->db)
            || MeioAMeio::carregar($this->db, $this->idRestaurante, [$atual]) !== []) {
            return $atual;
        }
        $q = $this->db->prepare("SELECT 1 FROM ifood_itens WHERE id_restaurante = ? AND ifood_item_id = ? AND id_produto IS NOT NULL AND vinculo = 'manual'");
        $q->execute([$this->idRestaurante, (string) $item['ifood_item_id']]);
        if ($q->fetchColumn() !== false) {
            return $atual;
        }
        $certo = $this->meioPelosSabores($item);
        if ($certo === null) {
            return $atual;
        }
        $this->db->prepare("UPDATE ifood_itens SET id_produto = ?, enviado_status = NULL, enviado_estoque = NULL WHERE id_restaurante = ? AND ifood_item_id = ? AND vinculo = 'automatico'")
            ->execute([$certo, $this->idRestaurante, (string) $item['ifood_item_id']]);
        return $certo;
    }

    /**
     * Pizza do iFood sem ligacao: no pedido cada tamanho e quantidade de sabores vem com outro id e outro nome
     * ("Pizzas MEDIA 2 SABORES (6 PEDACOS)"), que nao estao no cardapio. Reconhece o Meio a Meio pelos sabores escolhidos.
     * So responde quando ha um unico Meio a Meio possivel; na duvida devolve null e o pedido entra com aviso.
     * @param array<string,mixed> $item item de PedidoIfood
     */
    private function meioPelosSabores(array $item): ?int
    {
        $opcoes = $item['opcoes'] ?? [];
        if (!OpcoesIfood::temSabores($opcoes) || !MeioAMeio::ativo($this->db)) {
            return null;
        }
        $q = $this->db->prepare('SELECT m.id_produto, p.nome FROM produto_meio_a_meio m
            JOIN produtos p ON p.id = m.id_produto AND p.id_restaurante = m.id_restaurante WHERE m.id_restaurante = ? AND p.ativo = 1');
        $q->execute([$this->idRestaurante]);
        $nomes = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        $completos = [];
        $parciais = [];
        foreach (MeioAMeio::carregar($this->db, $this->idRestaurante, array_map('intval', array_keys($nomes))) as $id => $grupo) {
            $s = OpcoesIfood::sabores($grupo, $opcoes);
            if ($s['sabores'] !== []) {
                $s['nao_reconhecidos'] === [] ? $completos[] = (int) $id : $parciais[] = (int) $id;
            }
        }
        $candidatos = $completos !== [] ? $completos : $parciais;
        if (count($candidatos) <= 1) {
            return $candidatos[0] ?? null;
        }
        // Varios (ex.: um Meio a Meio por tamanho): decide pelo comeco do nome, daqui ou do item do iFood ja ligado.
        $nome = TextoLocal::chave((string) ($item['nome_ifood'] ?? ''));
        if (self::nomeDeTeste($nome)) {
            return null; // o nome nao diz o tamanho: nao adivinha
        }
        $ligados = $this->db->prepare('SELECT id_produto, nome FROM ifood_itens WHERE id_restaurante = ? AND id_produto IS NOT NULL');
        $ligados->execute([$this->idRestaurante]);
        $apelidos = array_map(static fn (int $id): array => [$id, (string) $nomes[$id]], $candidatos);
        foreach ($ligados->fetchAll(PDO::FETCH_NUM) as [$id, $apelido]) {
            if (in_array((int) $id, $candidatos, true)) {
                $apelidos[] = [(int) $id, (string) $apelido];
            }
        }
        $achados = [];
        foreach ($apelidos as [$id, $apelido]) {
            $chave = TextoLocal::chave($apelido);
            if ($chave !== '' && ($nome === $chave || str_starts_with($nome, $chave . ' '))) {
                $achados[mb_strlen($chave)][$id] = true;
            }
        }
        krsort($achados); // o nome mais completo vale mais: "Pizza Grande" antes de "Pizza"
        $melhor = array_keys(reset($achados) ?: []);
        return count($melhor) === 1 ? (int) $melhor[0] : null;
    }

    /** @param array<string,mixed> $p @return array{id:int, numero:int} */
    private function gravar(array $p, bool $aceitar): array
    {
        $agora = date('Y-m-d H:i:s');
        $status = $aceitar ? 'em_preparo' : 'recebido';
        $end = $p['endereco'];
        $dados = $p['dados'];
        $this->db->beginTransaction();
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $this->db->prepare('SELECT id FROM restaurantes WHERE id = ? FOR UPDATE')->execute([$this->idRestaurante]);
            }
            $n = $this->db->prepare('SELECT COALESCE(MAX(numero), 0) + 1 FROM pedidos WHERE id_restaurante = ?');
            $n->execute([$this->idRestaurante]);
            $numero = (int) $n->fetchColumn();
            $this->db->prepare('INSERT INTO pedidos (id_restaurante, numero, origem, tipo, status, forma_pagamento, pagamento_status, troco_para,
                    subtotal, taxa_entrega, desconto, total, observacao, cliente_nome, cliente_whatsapp, entrega_cep, entrega_logradouro, entrega_numero,
                    entrega_complemento, entrega_bairro, entrega_cidade, entrega_estado, entrega_referencia, entrega_latitude, entrega_longitude,
                    area_descricao, chave_idempotencia, ifood_id, ifood_display_id, ifood_entregue_por, ifood_codigo_coleta, ifood_dados, pago_em, criado_em, atualizado_em)
                VALUES (?, ?, \'ifood\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $this->idRestaurante, $numero, $p['tipo'], $status, $p['forma_pagamento'], $p['pagamento_status'],
                    $p['troco_para'] !== null ? PedidoIfood::decimal($p['troco_para']) : null,
                    PedidoIfood::decimal($p['subtotal']), PedidoIfood::decimal($p['taxa_entrega']), PedidoIfood::decimal($p['desconto']), PedidoIfood::decimal($p['total']),
                    $p['observacao'], $p['cliente_nome'],
                    $end['cep'] ?? null, $end['logradouro'] ?? null, $end['numero'] ?? null, $end['complemento'] ?? null, $end['bairro'] ?? null,
                    $end['cidade'] ?? null, $end['estado'] ?? null, $end['referencia'] ?? null,
                    isset($end['latitude']) ? (string) $end['latitude'] : null, isset($end['longitude']) ? (string) $end['longitude'] : null,
                    $p['tipo'] === 'entrega' ? ($p['entregue_por'] === 'ifood' ? 'Entrega pelo iFood' : 'Entrega da loja (pedido do iFood)') : null,
                    md5('ifood:' . $p['ifood_id']), $p['ifood_id'], $p['display_id'], $p['entregue_por'], $p['codigo_coleta'],
                    json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    $p['pagamento_status'] === 'pago' ? $agora : null, $agora, $agora,
                ]);
            $q = $this->db->prepare('SELECT id FROM pedidos WHERE id_restaurante = ? AND ifood_id = ?');
            $q->execute([$this->idRestaurante, $p['ifood_id']]);
            $idPedido = (int) $q->fetchColumn();
            if ($idPedido < 1) {
                throw new \RuntimeException('Pedido do iFood nao gravado.');
            }
            $numero = \Cardapim\Services\Pedidos\NumeroDoDia::atribuir($this->db, $this->idRestaurante, $idPedido, $numero);
            $ins = $this->db->prepare('INSERT INTO pedido_itens (id_pedido, id_restaurante, id_produto, nome, preco_unitario, quantidade, unidade, observacao, total, criado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $baixar = [];
            $extrasCombo = []; // ficha de opcoes de combo e de complementos (insumo => milesimos)
            $naoLigados = [];  // sabores e complementos que vieram do iFood sem ligacao (o estoque deles nao baixou)
            $combosInteiros = []; // combos que entraram numa linha so (os itens deles nao baixaram)
            $idsProdutos = array_values(array_unique(array_filter(array_column($p['itens'], 'id_produto'))));
            $unidades = $this->unidadesVenda($idsProdutos);
            $combos = Combo::carregar($this->db, $this->idRestaurante, $idsProdutos);
            // Meio a Meio: os sabores escolhidos no iFood baixam a fracao do estoque de cada um.
            $meios = MeioAMeio::carregar($this->db, $this->idRestaurante, $idsProdutos);
            // Complementos e bordas: cada um baixa a propria ficha tecnica (leitura do cadastro, sem alterar nada).
            $grupos = $idsProdutos !== [] ? Complementos::carregar($this->db, $this->idRestaurante, $idsProdutos) : [];
            foreach ($p['itens'] as $i) {
                // Combo publicado pelo Cardapim: entra com os itens separados (estoque e impressao de cada um),
                // dividindo o valor que o iFood cobrou. Se algo nao for reconhecido, entra como antes (uma linha).
                if ($this->gravarCombo($idPedido, $i, $combos, $agora, $baixar, $extrasCombo)) {
                    continue;
                }
                [$quantidade, $unidade, $preco, $nome] = [QuantidadeVenda::paraBanco($i['quantidade'] * 1000), 'un', $i['preco_unitario'], $i['nome']];
                $baixa = $i['baixa'] * 1000;
                // Peso do iFood num produto vendido por quilo/litro aqui: grava o peso real (quando o valor fecha ao centavo).
                $peso = $i['peso'] ?? null;
                if ($i['id_produto'] !== null && $peso !== null && $peso > 0 && $peso <= QuantidadeVenda::MAX_FRACAO
                    && ($i['unidade_peso'] ?? null) === ($unidades[$i['id_produto']] ?? 'un')) {
                    $precoPeso = self::precoPorUnidade((int) $i['total'], $peso);
                    if ($precoPeso !== null) {
                        [$quantidade, $unidade, $preco] = [QuantidadeVenda::paraBanco($peso), (string) $i['unidade_peso'], $precoPeso];
                        $nome = ($i['nome_ifood'] ?? '') !== '' ? (string) $i['nome_ifood'] : $nome; // o peso ja aparece na quantidade
                        $baixa = $peso;
                    }
                }
                $totalItem = $unidade === 'un' ? $i['preco_unitario'] * $i['quantidade'] : (int) $i['total'];
                $ins->execute([$idPedido, $this->idRestaurante, $i['id_produto'], $nome, PedidoIfood::decimal($preco), $quantidade, $unidade,
                    $i['observacao'], PedidoIfood::decimal($totalItem), $agora]);
                if ($i['id_produto'] !== null) {
                    $baixar[$i['id_produto']] = ($baixar[$i['id_produto']] ?? 0) + $baixa;
                    if (isset($combos[$i['id_produto']])) {
                        $combosInteiros[] = ($i['nome_ifood'] ?? '') !== '' ? (string) $i['nome_ifood'] : (string) $i['nome'];
                    } elseif ($unidade === 'un') {
                        $this->baixasDasOpcoes($i, $meios[$i['id_produto']] ?? null, $grupos[$i['id_produto']] ?? [], $baixar, $extrasCombo, $naoLigados);
                    }
                }
            }
            $semLigacao = array_values(array_unique(array_map(static fn (array $i): string => $i['nome_ifood'] ?: $i['nome'],
                array_filter($p['itens'], static fn (array $i): bool => $i['id_produto'] === null && !OpcoesIfood::temSabores($i['opcoes'] ?? [])))));
            // Pizza nao aparece na tela de ligar itens (o id muda por tamanho): o aviso explica o que conferir.
            $pizzas = array_values(array_unique(array_map(static fn (array $i): string => $i['nome_ifood'] ?: $i['nome'],
                array_filter($p['itens'], static fn (array $i): bool => $i['id_produto'] === null && OpcoesIfood::temSabores($i['opcoes'] ?? [])))));
            [$consumo, $faltou] = $this->baixarEstoque($baixar);
            if ($extrasCombo !== []) { // ficha das opcoes de combo sem produto ligado e dos complementos
                try {
                    $todos = [];
                    foreach ($consumo as $idInsumo => $qtd) {
                        $todos[(int) $idInsumo] = Quantidade::paraMilesimos((string) $qtd);
                    }
                    foreach ((new BaixaEstoque($this->db))->baixarMilesimos($this->idRestaurante, [], $extrasCombo) as $idInsumo => $qtd) {
                        $todos[(int) $idInsumo] = ($todos[(int) $idInsumo] ?? 0) + Quantidade::paraMilesimos((string) $qtd);
                    }
                    ksort($todos);
                    $consumo = array_map(static fn (int $m): string => Quantidade::paraDecimal($m), $todos);
                } catch (EstoqueInsuficiente | InvalidArgumentException) {
                    $faltou[] = 'complementos e opções de combo';
                }
            }
            if ($naoLigados !== []) {
                $dados['avisos'][] = 'Escolha sem ligação (o estoque dela não baixou): ' . implode(', ', array_values(array_unique($naoLigados)))
                    . '. Confira o código PDV no cardápio do iFood.';
            }
            if ($combosInteiros !== []) {
                $dados['avisos'][] = 'Combo não separado (o estoque dos itens não baixou): ' . implode(', ', array_values(array_unique($combosInteiros))) . '. Confira as escolhas do combo no iFood.';
            }
            if ($faltou !== []) {
                $dados['avisos'][] = 'Faltou estoque no sistema para: ' . implode(', ', $faltou) . '. Confira o estoque.';
            }
            if ($pizzas !== []) {
                $dados['avisos'][] = 'Pizza sem ligação (o estoque dos sabores não baixou): ' . implode(', ', $pizzas)
                    . '. Confira se os sabores têm aqui o mesmo nome ou código PDV do iFood, no produto Meio a Meio.';
            }
            if ($semLigacao !== []) {
                $dados['avisos'][] = 'Sem produto ligado (o estoque não baixou): ' . implode(', ', $semLigacao) . '. Ligue em Integrações, iFood, Cardápio do iFood.';
            }
            $this->db->prepare('UPDATE pedidos SET consumo_estoque = ?, ifood_dados = ? WHERE id = ? AND id_restaurante = ?')
                ->execute([$consumo !== [] ? json_encode($consumo, JSON_THROW_ON_ERROR) : null, json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $idPedido, $this->idRestaurante]);
            $repo = new PedidoRepository($this->db);
            $repo->registrarEvento($this->idRestaurante, $idPedido, 'recebido', 'Pedido recebido do iFood' . ($p['display_id'] ? ' (código ' . $p['display_id'] . ')' : '') . '.');
            if ($aceitar) {
                $repo->registrarEvento($this->idRestaurante, $idPedido, 'em_preparo', 'Aceito automaticamente. Em preparo.');
                IfoodAcoes::enfileirar($this->db, $this->idRestaurante, $idPedido, 'confirmar');
            }
            TempoReal::registrar($this->db, $this->idRestaurante, 'pedidos', 'pedido.novo', ['id' => $idPedido, 'numero' => $numero, 'origem' => 'ifood']);
            $this->db->commit();
            return ['id' => $idPedido, 'numero' => $numero];
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
    }

    /**
     * Combo publicado pelo Cardapim (1 unidade, todas as escolhas com codigo reconhecido): grava os itens separados,
     * com o valor cobrado pelo iFood dividido entre eles. Devolve false quando nao da para ter certeza (entra como antes).
     * @param array<string,mixed> $i item de PedidoIfood
     * @param array<int,array<string,mixed>> $combos de Combo::carregar()
     * @param array<int,int> $baixar id_produto => milesimos (acumula)
     * @param array<int,int> $extras id_insumo => milesimos (acumula)
     */
    private function gravarCombo(int $idPedido, array $i, array $combos, string $agora, array &$baixar, array &$extras): bool
    {
        $combo = $i['id_produto'] !== null ? ($combos[$i['id_produto']] ?? null) : null;
        // Unidades do combo: 'baixa' cobre tambem "3 combos por R$ 100,00" (valor que nao divide ao centavo).
        $unidades = (int) ($i['baixa'] ?? $i['quantidade']);
        if ($combo === null || $unidades < 1 || ($i['peso'] ?? null) !== null) {
            return false;
        }
        foreach ($i['opcoes'] ?? [] as $op) {
            if (!empty($op['customizado'])) {
                return false;
            }
        }
        $escolhidos = Combo::escolhasIfood($combo, $i['opcoes'] ?? []);
        if ($escolhidos === null) {
            return false;
        }
        $m = Combo::montar($combo, $escolhidos, 0, $unidades, (int) $i['total']);
        if ($m['linhas'] === []) {
            return false;
        }
        $nome = Combo::rotulo((string) (($i['nome_ifood'] ?? '') !== '' ? $i['nome_ifood'] : $i['nome']), $unidades);
        $lote = Combo::novoLote();
        $ins = $this->db->prepare('INSERT INTO pedido_itens (id_pedido, id_restaurante, id_produto, nome, preco_unitario, quantidade, unidade, observacao, total, criado_em,
                complementos_texto, combo_lote, combo_nome) VALUES (?, ?, ?, ?, ?, ?, \'un\', ?, ?, ?, ?, ?, ?)');
        foreach ($m['linhas'] as $n => $l) {
            $ins->execute([$idPedido, $this->idRestaurante, $l['id_produto'], mb_substr($l['nome'], 0, 180), PedidoIfood::decimal($l['centavos']),
                QuantidadeVenda::paraBanco($l['unidades'] * 1000), $n === 0 ? $i['observacao'] : null,
                PedidoIfood::decimal($l['centavos'] * $l['unidades']), $agora, 'Combo: ' . $nome, $lote, $nome]);
        }
        foreach ($m['produtos'] as $idProduto => $mil) {
            $baixar[$idProduto] = ($baixar[$idProduto] ?? 0) + $mil;
        }
        foreach ($m['insumos'] as $idInsumo => $mil) {
            $extras[$idInsumo] = ($extras[$idInsumo] ?? 0) + $mil;
        }
        return true;
    }

    /**
     * Sabores do Meio a Meio, bordas e complementos de um item do iFood ligado a um produto (vendido por unidade).
     * Acumula a baixa dos sabores (produtos) e a ficha dos complementos (insumos), por unidade x unidades do item.
     * O que nao foi reconhecido vai para $naoLigados: o pedido entra igual, com aviso.
     * @param array<string,mixed> $i item de PedidoIfood
     * @param array<string,mixed>|null $meio grupo de MeioAMeio::carregar() quando o produto e Meio a Meio
     * @param list<array<string,mixed>> $grupos grupos de complementos do produto (Complementos::carregar)
     * @param array<int,int> $baixar id_produto => milesimos (acumula)
     * @param array<int,int> $extras id_insumo => milesimos (acumula)
     * @param list<string> $naoLigados nomes das escolhas nao reconhecidas (acumula)
     */
    private function baixasDasOpcoes(array $i, ?array $meio, array $grupos, array &$baixar, array &$extras, array &$naoLigados): void
    {
        $opcoes = $i['opcoes'] ?? [];
        if ($opcoes === []) {
            return;
        }
        $unidades = max(1, (int) ($i['baixa'] ?? $i['quantidade']));
        if ($meio !== null) {
            $s = OpcoesIfood::sabores($meio, $opcoes);
            foreach ($s['sabores'] as $idSabor => $mil) {
                $baixar[$idSabor] = ($baixar[$idSabor] ?? 0) + $mil * $unidades;
            }
            array_push($naoLigados, ...$s['nao_reconhecidos']);
            $opcoes = $s['resto'];
        }
        $c = OpcoesIfood::complementos($grupos, $opcoes);
        foreach ($c['insumos'] as $idInsumo => $mil) {
            $extras[$idInsumo] = ($extras[$idInsumo] ?? 0) + $mil * $unidades;
        }
        // Sem grupos cadastrados aqui (cardapio montado so no Portal), o complemento fica so no texto, como sempre foi.
        $temGrupos = array_filter($grupos, static fn (array $g): bool => !isset($g['meio'])) !== [];
        if ($temGrupos) {
            array_push($naoLigados, ...$c['nao_reconhecidos']);
        }
    }

    /**
     * Baixa tudo de uma vez; se faltar algo, baixa produto por produto e anota o que faltou.
     * @param array<int,int> $itens id_produto => quantidade em milesimos (2 un = 2000; 0,846 kg = 846)
     * @return array{0:array<int,string>, 1:list<string>} consumo e nomes dos produtos sem estoque
     */
    private function baixarEstoque(array $itens): array
    {
        if ($itens === []) {
            return [[], []];
        }
        $baixa = new BaixaEstoque($this->db);
        try {
            return [$baixa->baixarMilesimos($this->idRestaurante, $itens), []];
        } catch (EstoqueInsuficiente | InvalidArgumentException) {
            // segue produto por produto
        }
        $milesimos = [];
        $faltou = [];
        foreach ($itens as $idProduto => $quantidade) {
            try {
                foreach ($baixa->baixarMilesimos($this->idRestaurante, [$idProduto => $quantidade]) as $idInsumo => $qtd) {
                    $milesimos[$idInsumo] = ($milesimos[$idInsumo] ?? 0) + Quantidade::paraMilesimos($qtd);
                }
            } catch (EstoqueInsuficiente | InvalidArgumentException) {
                $faltou[] = $this->nomeProduto($idProduto);
            }
        }
        ksort($milesimos);
        return [array_map(static fn (int $m): string => Quantidade::paraDecimal($m), $milesimos), $faltou];
    }

    /** @param list<int> $ids @return array<int,string> id_produto => unidade de venda */
    private function unidadesVenda(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $q = $this->db->prepare('SELECT id, unidade_venda FROM produtos WHERE id_restaurante = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute([$this->idRestaurante, ...$ids]);
        $u = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u[(int) $r['id']] = QuantidadeVenda::unidade($r['unidade_venda'] ?? 'un');
        }
        return $u;
    }

    /** Preco do quilo/litro (centavos) que, vezes o peso, da exatamente o total do iFood; null se nao fechar. */
    public static function precoPorUnidade(int $totalCentavos, int $milesimos): ?int
    {
        if ($milesimos <= 0 || $totalCentavos < 0) {
            return null;
        }
        $base = intdiv($totalCentavos * 1000 + intdiv($milesimos, 2), $milesimos);
        foreach ([0, -1, 1, -2, 2] as $ajuste) {
            $preco = $base + $ajuste;
            if ($preco >= 0 && QuantidadeVenda::totalCentavos($preco, $milesimos) === $totalCentavos) {
                return $preco;
            }
        }
        return null;
    }

    private function nomeProduto(int $id): string
    {
        $q = $this->db->prepare('SELECT nome FROM produtos WHERE id = ? AND id_restaurante = ?');
        $q->execute([$id, $this->idRestaurante]);
        return (string) ($q->fetchColumn() ?: 'produto');
    }

    /** @return array{id:int, numero:int}|null */
    private function existente(string $ifoodId): ?array
    {
        $q = $this->db->prepare('SELECT id, ' . \Cardapim\Services\Pedidos\NumeroDoDia::sql($this->db, '') . ' AS numero FROM pedidos WHERE id_restaurante = ? AND ifood_id = ?');
        $q->execute([$this->idRestaurante, $ifoodId]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : ['id' => (int) $r['id'], 'numero' => (int) $r['numero']];
    }
}
