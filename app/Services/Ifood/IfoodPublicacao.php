<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Catalog\Combo;
use Cardapim\Modules\Catalog\Complementos;
use Cardapim\Modules\Catalog\ImagemCardapio;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Inventory\DisponibilidadeProdutos;
use Cardapim\Repositories\Gerencia\IfoodPrecoRepository;
use Cardapim\Repositories\Gerencia\IfoodVinculoRepository;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Numero;
use PDO;

/**
 * Publica o cardapio do restaurante no iFood (o Deliveryzim e a fonte): categoria, item com foto e preco,
 * grupos de complementos e complementos com foto e preco. Depois de publicado, mantem igual:
 * - preco do item e do complemento mudam SO por PATCH (/items/price, /options/price);
 * - pausa do complemento por PATCH (/options/status); a do item segue pelo estoque (IfoodCatalogo);
 * - nome, descricao, foto e grupos mudam pelo cadastro do item (PUT /items), com o preco do ultimo envio.
 * Meio a Meio vai como pizza oficial (PizzaIfood), sempre pelo cadastro completo.
 * Tudo que falha fica com o motivo na tela e e tentado de novo pela rotina bin/ifood.php (espera crescente).
 */
final class IfoodPublicacao
{
    private readonly IfoodVinculoRepository $vinculos;
    /** @var array<int,float>|null preco proprio por produto (lido uma vez por envio) */
    private ?array $proprios = null;

    public function __construct(private readonly PDO $db, private readonly int $idRestaurante)
    {
        $this->vinculos = new IfoodVinculoRepository($db, $idRestaurante);
    }

    public static function disponivel(PDO $db): bool
    {
        return Esquema::tem($db, 'complementos');
    }

    /**
     * Produtos por categoria com a situacao no iFood, para a tela.
     * @param array{tipo:string, valor:float, arredondar:string} $regraPreco regra da loja (IfoodConta::regraPreco)
     * @return list<array{nome:string, produtos:list<array<string,mixed>>}>
     */
    public function painel(array $regraPreco = ['tipo' => 'igual', 'valor' => 0.0, 'arredondar' => 'nao']): array
    {
        $proprios = $this->precosProprios();
        $produtos = $this->produtos([]);
        $vinc = $this->vinculos->todos('item');
        $grupos = Complementos::carregar($this->db, $this->idRestaurante, array_keys($produtos));
        $meios = $this->meios(array_keys($produtos));
        $combos = Combo::carregar($this->db, $this->idRestaurante, array_keys($produtos));
        $categorias = [];
        foreach ($produtos as $id => $p) {
            $chave = $p['categoria'] ?? 'Sem categoria';
            $v = $vinc[$id] ?? null;
            $categorias[$chave]['nome'] = $chave;
            $categorias[$chave]['produtos'][] = [
                'id' => $id, 'nome' => $p['nome'], 'preco' => Numero::reais($p['preco']),
                'preco_ifood' => Numero::reais(number_format(PrecoIfood::item((float) $p['preco'], $regraPreco, $proprios[$id] ?? null), 2, '.', '')),
                'preco_regra' => number_format(PrecoIfood::item((float) $p['preco'], $regraPreco), 2, ',', ''),
                'faixa_pizza' => isset($meios[$id]) ? PizzaIfood::faixa($grupos[$id] ?? [], $regraPreco, (float) $p['preco']) : '',
                'preco_proprio' => isset($proprios[$id]) ? number_format($proprios[$id], 2, ',', '') : '',
                'imagem' => $p['imagem_path'],
                'por_unidade' => $p['unidade_venda'] === 'un',
                'meio' => isset($meios[$id]),
                'grupos' => array_map(static fn (array $g): string => $g['nome'] . ' (' . count($g['opcoes']) . ')', $grupos[$id] ?? []),
                'traducao' => TraducaoIfood::avaliar($p, isset($meios[$id]), $combos[$id] ?? null, $grupos[$id] ?? []),
                'situacao' => $v === null ? 'nao' : (string) $v['status'],
                'erro' => $v['ultimo_erro'] ?? null,
                'publicado_em' => $v['publicado_em'] ?? null,
            ];
        }
        return array_values($categorias);
    }

    /**
     * Publica (ou atualiza) os produtos escolhidos agora.
     * @param list<int> $ids
     * @return array{publicados:int, erros:list<string>}
     */
    public function publicar(IfoodConta $conta, array $ids): array
    {
        $saida = ['publicados' => 0, 'erros' => []];
        $produtos = $this->produtos($ids);
        if ($produtos === []) {
            return $saida;
        }
        $token = $conta->token();
        foreach ($produtos as $id => $p) {
            if ($p['unidade_venda'] !== 'un') {
                $saida['erros'][] = $p['nome'] . ': produto vendido por quilo ou litro ainda não pode ser publicado no iFood por aqui.';
                continue;
            }
            try {
                $this->publicarProduto($conta, $token, $p, true);
                $saida['publicados']++;
            } catch (IntegracaoErro $erro) {
                $this->vinculos->falhou('item', $id, $erro->getMessage());
                $saida['erros'][] = $p['nome'] . ': ' . $erro->getMessage();
                if ($erro->getCode() === 401 || $erro->getCode() === 429) {
                    break;
                }
            }
        }
        return $saida;
    }

    /**
     * Mantem o iFood igual ao cadastro daqui: reenvia o cadastro do que mudou e manda preco/pausa por PATCH.
     * @return array{enviados:int, erros:int, ultimo_erro:?string}
     */
    public function sincronizar(IfoodConta $conta): array
    {
        $resumo = ['enviados' => 0, 'erros' => 0, 'ultimo_erro' => null];
        $ids = $this->vinculos->itensParaConferir();
        if ($ids === []) {
            return $resumo;
        }
        $produtos = $this->produtos($ids);
        $token = null;
        foreach ($ids as $id) {
            try {
                $token ??= $conta->token();
                if (!isset($produtos[$id])) {
                    // Produto arquivado/excluido: o vinculo retido permite repetir a exclusao
                    // ate o iFood confirmar, sem ressuscitar o produto no catalogo.
                    $item = $this->vinculos->buscar('item', $id);
                    if ($item === null || (string) ($item['ifood_produto_id'] ?? '') === '') {
                        continue;
                    }
                    $conta->api()->excluirProduto($token, (string) $conta->loja(), (string) $item['ifood_produto_id']);
                    // Somente o item criado por nos deixa de ser vinculado; itens de outras origens
                    // que apontam para o mesmo produto continuam para serem pausados normalmente.
                    $this->db->prepare('UPDATE ifood_itens SET id_produto = NULL, vinculo = NULL, enviado_status = NULL, enviado_estoque = NULL,
                        status_ifood = ? WHERE id_restaurante = ? AND id_produto = ? AND ifood_item_id = ?')
                        ->execute(['UNAVAILABLE', $this->idRestaurante, $id, $item['ifood_id']]);
                    $this->vinculos->remover('item', $id);
                    $resumo['enviados']++;
                    continue;
                }
                $resumo['enviados'] += $this->publicarProduto($conta, $token, $produtos[$id], false);
            } catch (IntegracaoErro $erro) {
                $this->vinculos->falhou('item', $id, $erro->getMessage());
                $resumo['erros']++;
                $resumo['ultimo_erro'] = $erro->getMessage();
                if ($erro->getCode() === 401 || $erro->getCode() === 429 || $erro->getCode() === 0) {
                    break;
                }
            }
        }
        return $resumo;
    }

    /**
     * Envia um produto. $forcar = reenvia o cadastro mesmo sem mudanca (botao "Publicar").
     * @param array<string,mixed> $p
     * @return int chamadas feitas ao iFood (0 = nada mudou)
     */
    private function publicarProduto(IfoodConta $conta, string $token, array $p, bool $forcar): int
    {
        if ($this->meios([(int) $p['id']]) !== []) {
            return $this->publicarPizza($conta, $token, $p, $forcar);
        }
        $api = $conta->api();
        $loja = (string) $conta->loja();
        $id = (int) $p['id'];
        $chamadas = 0;
        $grupos = $p['unidade_venda'] === 'un' ? (Complementos::carregar($this->db, $this->idRestaurante, [$id])[$id] ?? []) : [];
        $grupos = array_values(array_filter($grupos, static fn (array $g): bool => $g['opcoes'] !== []));
        $disp = (new DisponibilidadeProdutos($this->db))->verificar($this->idRestaurante, [$id])[$id] ?? ['disponivel' => false];

        // Ids no iFood: criados aqui (UUID) e guardados antes do envio, para nunca duplicar o item.
        $item = $this->vinculos->buscar('item', $id);
        if ($item === null) {
            $this->vinculos->salvar('item', $id, ['ifood_id' => IfoodApi::uuid(), 'ifood_produto_id' => IfoodApi::uuid(), 'status' => 'pendente']);
            $item = (array) $this->vinculos->buscar('item', $id);
        }
        $vGrupos = $this->vinculos->todos('grupo');
        $vOpcoes = $this->vinculos->todos('complemento');
        foreach ($grupos as $g) {
            if (!isset($vGrupos[$g['id']])) {
                $this->vinculos->salvar('grupo', $g['id'], ['ifood_id' => IfoodApi::uuid(), 'status' => 'pendente']);
            }
            foreach ($g['opcoes'] as $o) {
                if (!isset($vOpcoes[$o['id']])) {
                    $this->vinculos->salvar('complemento', $o['id'], ['ifood_id' => IfoodApi::uuid(), 'ifood_produto_id' => IfoodApi::uuid(), 'status' => 'pendente']);
                }
            }
        }
        $vGrupos = $this->vinculos->todos('grupo');
        $vOpcoes = $this->vinculos->todos('complemento');

        $idCategoria = $this->categoria($conta, $token, $p);
        $regraPreco = $conta->regraPreco(); // preco no iFood: igual, + % ou + R$ (PrecoIfood)
        $precoAtual = PrecoIfood::item((float) $p['preco'], $regraPreco, $this->precosProprios()[$id] ?? null);
        $statusAtual = $disp['disponivel'] ? 'AVAILABLE' : 'UNAVAILABLE';
        $codigoItem = $p['codigo'] !== null && $p['codigo'] !== '' ? (string) $p['codigo'] : 'DZ-P' . $id;
        // Combo: inclusos na descricao e limites do combo em cada grupo (TraducaoIfood). Produto comum fica igual.
        $combo = Combo::carregar($this->db, $this->idRestaurante, [$id])[$id] ?? null;
        $descricao = TraducaoIfood::descricao((string) ($p['descricao'] ?? ''), $combo);
        $limites = TraducaoIfood::limites($grupos, $combo);
        // Grupo que ficou com maximo 0 (o combo nao permite mais escolhas) nao vai: o iFood nao aceita grupo sem escolha.
        $grupos = array_values(array_filter($grupos, static fn (array $g): bool => $limites[(int) $g['id']]['maximo'] > 0));

        $hash = sha1((string) json_encode([
            $p['nome'], $descricao, $p['imagem_path'], $idCategoria, $codigoItem,
            array_map(static fn (array $g): array => [$g['id'], $g['nome'], $limites[(int) $g['id']]['minimo'], $limites[(int) $g['id']]['maximo'],
                array_map(static fn (array $o): array => [$o['id'], $o['nome'], (string) ($o['descricao'] ?? ''), $o['imagem_path'], $o['codigo']], $g['opcoes'])], $grupos),
        ]));

        if ($forcar || $item['hash_cadastro'] !== $hash || $item['status'] !== 'publicado') {
            // Fotos: so envia de novo quando mudou aqui.
            $imagemItem = $this->imagem($api, $token, $loja, 'item', $id, $p['imagem_path'], $item);
            $chamadas += $imagemItem['enviou'] ? 1 : 0;
            $produtosIfood = [];
            $gruposIfood = [];
            $opcoesIfood = [];
            $refsGrupos = [];
            $precoPut = $item['enviado_preco'] !== null && $item['status'] === 'publicado' ? round((float) $item['enviado_preco'], 2) : $precoAtual;
            foreach ($grupos as $g) {
                $vg = $vGrupos[$g['id']];
                $idsOpcoes = [];
                foreach ($g['opcoes'] as $ordem => $o) {
                    $vo = $vOpcoes[$o['id']];
                    $img = $this->imagem($api, $token, $loja, 'complemento', $o['id'], $o['imagem_path'], $vo);
                    $chamadas += $img['enviou'] ? 1 : 0;
                    $publicada = $vo['status'] === 'publicado';
                    $produtosIfood[] = array_filter([
                        'id' => $vo['ifood_produto_id'], 'name' => $o['nome'], 'description' => (string) ($o['descricao'] ?? ''),
                        'externalCode' => $o['codigo'] ?? ('DZ-C' . $o['id']), 'imagePath' => $img['caminho'],
                    ], static fn ($v): bool => $v !== null);
                    $opcoesIfood[] = [
                        'id' => $vo['ifood_id'], 'productId' => $vo['ifood_produto_id'], 'index' => $ordem,
                        'status' => $publicada && $vo['enviado_status'] !== null ? $vo['enviado_status'] : ($o['vendavel'] ? 'AVAILABLE' : 'UNAVAILABLE'),
                        'price' => self::preco($publicada && $vo['enviado_preco'] !== null ? (float) $vo['enviado_preco'] : PrecoIfood::complemento((float) $o['preco'], $regraPreco)),
                        'externalCode' => $o['codigo'] ?? ('DZ-C' . $o['id']),
                    ];
                    $idsOpcoes[] = $vo['ifood_id'];
                }
                $gruposIfood[] = ['id' => $vg['ifood_id'], 'name' => $g['nome'], 'status' => 'AVAILABLE', 'externalCode' => 'DZ-G' . $g['id'],
                    'optionGroupType' => 'DEFAULT', 'optionIds' => $idsOpcoes];
                $refsGrupos[] = ['id' => $vg['ifood_id'], 'min' => $limites[(int) $g['id']]['minimo'], 'max' => $limites[(int) $g['id']]['maximo']];
            }
            array_unshift($produtosIfood, array_filter([
                'id' => $item['ifood_produto_id'], 'name' => $p['nome'], 'description' => $descricao,
                'externalCode' => $codigoItem, 'imagePath' => $imagemItem['caminho'], 'optionGroups' => $refsGrupos,
            ], static fn ($v): bool => $v !== null));
            $api->salvarItem($token, $loja, [
                'item' => [
                    'id' => $item['ifood_id'], 'type' => 'DEFAULT', 'categoryId' => $idCategoria, 'productId' => $item['ifood_produto_id'],
                    'status' => $item['status'] === 'publicado' && $item['enviado_status'] !== null ? $item['enviado_status'] : $statusAtual,
                    'price' => self::preco($precoPut), 'externalCode' => $codigoItem, 'index' => (int) ($p['ordem'] ?? 0),
                ],
                'products' => $produtosIfood,
                'optionGroups' => $gruposIfood,
                'options' => $opcoesIfood,
            ]);
            $chamadas++;
            $agora = date('Y-m-d H:i:s');
            $this->vinculos->salvar('item', $id, ['hash_cadastro' => $hash, 'status' => 'publicado', 'ultimo_erro' => null, 'tentativas' => 0, 'proxima_em' => null,
                'publicado_em' => $agora, 'enviado_preco' => number_format($precoPut, 2, '.', ''),
                'enviado_status' => $item['status'] === 'publicado' && $item['enviado_status'] !== null ? $item['enviado_status'] : $statusAtual]);
            foreach ($grupos as $g) {
                $this->vinculos->salvar('grupo', $g['id'], ['status' => 'publicado', 'publicado_em' => $agora, 'ultimo_erro' => null]);
                foreach ($g['opcoes'] as $i => $o) {
                    $vo = $vOpcoes[$o['id']];
                    $enviada = $opcoesIfood[array_search($vo['ifood_id'], array_column($opcoesIfood, 'id'), true)];
                    $this->vinculos->salvar('complemento', $o['id'], ['status' => 'publicado', 'publicado_em' => $agora, 'ultimo_erro' => null,
                        'enviado_preco' => number_format((float) $enviada['price']['value'], 2, '.', ''), 'enviado_status' => $enviada['status']]);
                }
            }
            $this->ligarAoEstoque($item, $p, $codigoItem, $precoAtual, $statusAtual);
            $item = (array) $this->vinculos->buscar('item', $id);
            $vOpcoes = $this->vinculos->todos('complemento');
        }

        // Preco do item: so por PATCH.
        if ($item['enviado_preco'] === null || round((float) $item['enviado_preco'], 2) !== $precoAtual) {
            $api->precoItem($token, $loja, (string) $item['ifood_id'], $precoAtual);
            $this->vinculos->salvar('item', $id, ['enviado_preco' => number_format($precoAtual, 2, '.', '')]);
            $chamadas++;
        }
        // Complementos: preco e pausa so por PATCH.
        foreach ($grupos as $g) {
            foreach ($g['opcoes'] as $o) {
                $vo = $vOpcoes[$o['id']] ?? null;
                if ($vo === null || $vo['status'] !== 'publicado') {
                    continue;
                }
                $preco = PrecoIfood::complemento((float) $o['preco'], $regraPreco);
                if ($vo['enviado_preco'] === null || round((float) $vo['enviado_preco'], 2) !== $preco) {
                    $api->precoComplemento($token, $loja, (string) $vo['ifood_id'], $preco);
                    $this->vinculos->salvar('complemento', $o['id'], ['enviado_preco' => number_format($preco, 2, '.', '')]);
                    $chamadas++;
                }
                $status = $o['vendavel'] ? 'AVAILABLE' : 'UNAVAILABLE';
                if ($vo['enviado_status'] !== $status) {
                    $api->statusComplemento($token, $loja, (string) $vo['ifood_id'], $status === 'AVAILABLE');
                    $this->vinculos->salvar('complemento', $o['id'], ['enviado_status' => $status]);
                    $chamadas++;
                }
            }
        }
        return $chamadas;
    }

    /**
     * Meio a Meio vira o item PIZZA do iFood (PizzaIfood). O cadastro vai sempre completo no PUT, com preco e pausa de cada
     * sabor e borda; so reenvia quando algo mudou (hash). Os ids dos sabores saem do id do item: reenviar nunca duplica.
     * @param array<string,mixed> $p
     * @return int chamadas feitas ao iFood (0 = nada mudou)
     */
    private function publicarPizza(IfoodConta $conta, string $token, array $p, bool $forcar): int
    {
        $api = $conta->api();
        $loja = (string) $conta->loja();
        $id = (int) $p['id'];
        $grupos = Complementos::carregar($this->db, $this->idRestaurante, [$id])[$id] ?? [];
        $avaliacao = PizzaIfood::avaliar($grupos);
        if ($avaliacao['situacao'] === 'nao') {
            throw new IntegracaoErro($avaliacao['motivos'][0], 422);
        }
        $disp = (new DisponibilidadeProdutos($this->db))->verificar($this->idRestaurante, [$id])[$id] ?? ['disponivel' => false];
        $status = $disp['disponivel'] ? 'AVAILABLE' : 'UNAVAILABLE';
        $item = $this->vinculos->buscar('item', $id);
        if ($item === null) {
            $this->vinculos->salvar('item', $id, ['ifood_id' => IfoodApi::uuid(), 'ifood_produto_id' => IfoodApi::uuid(), 'status' => 'pendente']);
            $item = (array) $this->vinculos->buscar('item', $id);
        }
        $codigo = $p['codigo'] !== null && $p['codigo'] !== '' ? (string) $p['codigo'] : 'DZ-P' . $id;
        $montar = static fn (?string $foto): array => PizzaIfood::montar($p, $grupos, $conta->regraPreco(), (string) $item['ifood_id'], (string) $item['ifood_produto_id'], $codigo, $foto);
        // A foto entra no hash pelo caminho daqui: o do iFood so existe depois do envio.
        $hash = sha1((string) json_encode($montar($p['imagem_path'])));
        if (!$forcar && $item['hash_cadastro'] === $hash && $item['status'] === 'publicado') {
            return 0;
        }
        $foto = $this->imagem($api, $token, $loja, 'item', $id, $p['imagem_path'], $item);
        $cadastro = PizzaIfood::ligarAosTamanhos($montar($foto['caminho']), $api->contextos($token, $loja));
        $enviar = static function (?string $categoria) use ($api, $token, $loja, $item, $status, $codigo, $p, $cadastro): void {
            $api->salvarItem($token, $loja, ['item' => array_filter([
                'id' => $item['ifood_id'], 'type' => 'PIZZA', 'categoryId' => $categoria, 'productId' => $item['ifood_produto_id'], 'status' => $status,
                'price' => self::preco(0.0), 'externalCode' => $codigo, 'index' => (int) ($p['ordem'] ?? 0),
            ], static fn ($v): bool => $v !== null)] + $cadastro);
        };
        // Pizza nova vai sem categoria (o iFood cria a dela). Atualizacao usa a categoria em que ela ja esta.
        $categoria = $api->categoriaDaPizza($token, $loja, (string) $item['ifood_id']);
        try {
            $enviar($categoria);
        } catch (IntegracaoErro $e) {
            if ($categoria === null || $e->getCode() !== 409) {
                throw $e;
            }
            $enviar(null); // o item tem o mesmo id: atualiza, nao duplica
        }
        $this->vinculos->salvar('item', $id, ['hash_cadastro' => $hash, 'status' => 'publicado', 'ultimo_erro' => null, 'tentativas' => 0, 'proxima_em' => null,
            'publicado_em' => date('Y-m-d H:i:s'), 'enviado_preco' => '0.00', 'enviado_status' => $status]);
        $this->ligarAoEstoque($item, $p, $codigo, 0.0, $status);
        return $foto['enviou'] ? 5 : 4;
    }

    /** Categoria do produto no iFood (cria na primeira vez). Produto sem categoria vai para "Outros". */
    private function categoria(IfoodConta $conta, string $token, array $p): string
    {
        $idCat = $p['id_categoria'] !== null ? (int) $p['id_categoria'] : 0;
        $v = $this->vinculos->buscar('categoria', $idCat);
        if ($v !== null && $v['ifood_id'] !== '') {
            return (string) $v['ifood_id'];
        }
        $loja = (string) $conta->loja();
        $catalogos = $conta->api()->catalogos($token, $loja);
        if ($catalogos === []) {
            throw new IntegracaoErro('A loja não tem cardápio no iFood. Crie o cardápio no Portal do Parceiro e tente de novo.');
        }
        $idIfood = $conta->api()->criarCategoria($token, $loja, $catalogos[0], $p['categoria'] ?? 'Outros', 'DZ-CAT' . $idCat, (int) ($p['categoria_ordem'] ?? 0));
        $this->vinculos->salvar('categoria', $idCat, ['ifood_id' => $idIfood, 'status' => 'publicado', 'publicado_em' => date('Y-m-d H:i:s')]);
        return $idIfood;
    }

    /**
     * Foto no iFood: reaproveita a ja enviada; envia de novo so quando a foto daqui mudou.
     * @param array<string,mixed> $vinculo
     * @return array{caminho:?string, enviou:bool}
     */
    private function imagem(IfoodApi $api, string $token, string $loja, string $tipo, int $idLocal, ?string $local, array $vinculo): array
    {
        if ($local === null || $local === '') {
            return ['caminho' => null, 'enviou' => false];
        }
        if ($vinculo['imagem_enviada'] === $local && (string) $vinculo['ifood_imagem'] !== '') {
            return ['caminho' => (string) $vinculo['ifood_imagem'], 'enviou' => false];
        }
        $jpeg = ImagemCardapio::jpeg($local);
        if ($jpeg === null) {
            return ['caminho' => null, 'enviou' => false]; // arquivo sumiu: publica sem foto
        }
        $caminho = $api->enviarImagem($token, $loja, $jpeg);
        $this->vinculos->salvar($tipo, $idLocal, ['ifood_imagem' => $caminho, 'imagem_enviada' => $local]);
        return ['caminho' => $caminho, 'enviou' => true];
    }

    /** O item publicado entra no "Cardapio do iFood" ligado ao produto: pedidos baixam o estoque e a disponibilidade segue o estoque. */
    private function ligarAoEstoque(array $item, array $p, string $codigo, float $preco, string $status): void
    {
        $catalogo = new IfoodCatalogo($this->db, $this->idRestaurante);
        $catalogo->guardar((string) $item['ifood_id'], (string) $p['nome'], $codigo, (string) $item['ifood_produto_id'], $p['categoria'] ?? null, $preco, $status);
        $q = $this->db->prepare('SELECT id, id_produto FROM ifood_itens WHERE id_restaurante = ? AND ifood_item_id = ?');
        $q->execute([$this->idRestaurante, (string) $item['ifood_id']]);
        $linha = $q->fetch(PDO::FETCH_ASSOC);
        if ($linha !== false && (int) ($linha['id_produto'] ?? 0) !== (int) $p['id']) {
            $catalogo->ligar((int) $linha['id'], (int) $p['id']);
        }
    }

    /**
     * Produtos ativos (todos ou os ids pedidos), com a categoria.
     * @param list<int> $ids
     * @return array<int, array<string,mixed>>
     */
    private function produtos(array $ids): array
    {
        $sql = 'SELECT p.id, p.nome, p.descricao, p.preco, p.codigo, p.imagem_path, p.unidade_venda, p.ordem, p.id_categoria, c.nome AS categoria, c.ordem AS categoria_ordem
            FROM produtos p LEFT JOIN categorias c ON c.id = p.id_categoria AND c.id_restaurante = p.id_restaurante
            WHERE p.id_restaurante = ? AND p.ativo = 1'
            // "So no restaurante" (ex.: cerveja de casco) nao vai para o iFood; se ja estava la, a sincronizacao tira.
            . (Esquema::tem($this->db, 'produto_opcoes') ? ' AND p.vende_delivery = 1' : '');
        $params = [$this->idRestaurante];
        if ($ids !== []) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $sql .= ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        $q = $this->db->prepare($sql . ' ORDER BY c.ordem IS NULL, c.ordem, c.nome, p.ordem, p.nome');
        $q->execute($params);
        $saida = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $saida[(int) $p['id']] = $p;
        }
        return $saida;
    }

    /** @return array<int,float> */
    private function precosProprios(): array
    {
        return $this->proprios ??= (new IfoodPrecoRepository($this->db, $this->idRestaurante))->todos();
    }

    /** Quais dos produtos sao Meio a Meio. @param list<int> $ids @return array<int,true> */
    private function meios(array $ids): array
    {
        if ($ids === [] || !\Cardapim\Modules\Catalog\MeioAMeio::ativo($this->db)) {
            return [];
        }
        return array_fill_keys(array_keys((new \Cardapim\Repositories\Estoque\MeioAMeioRepository($this->db))->configuracoes($this->idRestaurante, $ids)), true);
    }

    /** @return array{value:float, originalValue:float} */
    private static function preco(float $valor): array
    {
        return ['value' => round($valor, 2), 'originalValue' => round($valor, 2)];
    }
}
