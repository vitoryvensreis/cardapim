<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Catalog\MeioAMeio;
use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Estoque\CategoriaRepository;
use Cardapim\Repositories\Estoque\ComboRepository;
use Cardapim\Repositories\Estoque\ComplementoRepository;
use Cardapim\Repositories\Estoque\MeioAMeioRepository;
use Cardapim\Repositories\Estoque\ProdutoRepository;
use Cardapim\Services\Gerencia\CategoriaService;
use Cardapim\Services\Gerencia\ComplementoService;
use Cardapim\Services\Gerencia\ProdutoFormulario;
use Cardapim\Services\Gerencia\ProdutoService;
use Cardapim\Shared\Numero;

/** Cardapio: produtos (inclusive combos e pizzas), categorias e complementos. */
final class Cardapio extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        $produto = self::objeto([
            'id' => self::id('Produto existente. Sem id, cadastra um novo.', false),
            'nome' => self::texto('Nome.', false, 150), 'preco' => self::reais('Preço de venda.'),
            'categoria' => self::texto('Nome da categoria. Se não existir, é criada.', false, 80),
            'descricao' => self::texto('Descrição para o cliente.', false, 500), 'codigo' => self::texto('Código interno.', false, 40),
            'disponivel' => self::sim('À venda (padrão true no cadastro).'),
            'vende_por' => self::opcao('Como vende (padrão un).', ['un', 'kg', 'l']),
            'estoque' => self::opcao('livre = não controla (padrão no cadastro); contar = conta as unidades do próprio produto; ficha = baixa os insumos da ficha.', ['livre', 'contar', 'ficha']),
            'estoque_tem' => self::numero('Com "contar": quantas unidades tem agora.', 0, 999999), 'estoque_minimo' => self::numero('Com "contar": avisar quando chegar aqui.', 0, 999999),
            'ficha' => self::itens('Com "ficha": insumos gastos em 1 unidade.', self::objeto(['id_insumo' => self::id('Insumo.'), 'quantidade' => self::numero('Quanto gasta.', 0.001, 9999, true)]), 50, false),
            'complementos' => self::itens('Ids dos grupos de complementos, na ordem. Substitui os atuais.', ['type' => 'integer', 'minimum' => 1], 20, false),
            'combo_itens' => self::itens('Transforma em combo com estes itens inclusos.', self::objeto(['id_produto' => self::id('Produto incluso.'), 'quantidade' => self::inteiro('Unidades.', 1, 30, true)]), 20, false),
            'pizza' => ['type' => 'object', 'description' => 'Transforma em Meio a Meio (pizza com sabores). Informe os sabores ou a categoria deles.', 'properties' => [
                'sabores' => self::itens('Ids dos produtos que são sabores.', ['type' => 'integer', 'minimum' => 1], 200, false), 'categoria_dos_sabores' => self::texto('Nome da categoria com os sabores.', false, 80),
                'minimo' => self::inteiro('Mínimo de sabores.', 1, 4, true), 'maximo' => self::inteiro('Máximo de sabores.', 1, 4, true),
                'regra_preco' => self::opcao('fracionado = média; maior = sabor mais caro; personalizado = preço do próprio produto.', array_keys(MeioAMeio::REGRAS), true),
            ]],
        ]);
        return [
            new Ferramenta('cardapio_consultar', 'Ver cardápio', 'Produtos com preço, categoria, situação e saldo. Filtre por nome ou categoria.', [
                'busca' => self::texto('Parte do nome.', false, 80), 'categoria' => self::texto('Nome da categoria.', false, 80),
                'situacao' => self::opcao('Padrão: todos.', ['todos', 'a_venda', 'pausados']), 'pagina' => self::inteiro('Página (100 por página).', 1, 1000),
            ], static function (Contexto $c, array $a): array {
                $lista = array_values(array_filter((new ProdutoRepository($c->db))->listar($c->loja), static fn (array $p): bool => self::contem((string) $p['nome'], $a['busca'] ?? null)
                    && (!isset($a['categoria']) || self::contem((string) $p['categoria'], $a['categoria']))
                    && match ($a['situacao'] ?? 'todos') { 'a_venda' => (int) $p['disponivel'] === 1, 'pausados' => (int) $p['disponivel'] !== 1, default => true }));
                $pagina = $a['pagina'] ?? 1;
                return ['total' => count($lista), 'pagina' => $pagina, 'produtos' => array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'nome' => $p['nome'], 'preco' => self::valor($p['preco']), 'vende_por' => $p['unidade_venda'],
                    'categoria' => $p['categoria'], 'codigo' => $p['codigo'], 'a_venda' => (int) $p['disponivel'] === 1, 'tem_foto' => $p['imagem_path'] !== null, 'saldo' => $p['saldo_proprio'] !== null ? (float) $p['saldo_proprio'] : null],
                    array_slice($lista, ($pagina - 1) * 100, 100))];
            }),
            new Ferramenta('cardapio_produto_ver', 'Ver um produto', 'Tudo do produto: descrição, ficha técnica, complementos, itens do combo e sabores da pizza.', ['id' => self::id('Produto.')],
                static function (Contexto $c, array $a): array {
                    $repo = new ProdutoRepository($c->db);
                    $p = self::achar($repo->buscar($c->loja, $a['id']), 'Produto');
                    $combo = \Cardapim\Modules\Catalog\Combo::ativo($c->db) ? (new ComboRepository($c->db))->configuracao($c->loja, $a['id']) : ['ativo' => false];
                    $meio = MeioAMeio::ativo($c->db) ? ((new MeioAMeioRepository($c->db))->configuracoes($c->loja, [$a['id']])[$a['id']] ?? null) : null;
                    return ['id' => (int) $p['id'], 'nome' => $p['nome'], 'descricao' => $p['descricao'], 'preco' => self::valor($p['preco']), 'vende_por' => $p['unidade_venda'], 'categoria' => $p['categoria'], 'codigo' => $p['codigo'],
                        'a_venda' => (int) $p['disponivel'] === 1, 'tem_foto' => $p['imagem_path'] !== null, 'controla_estoque' => (int) $p['controla_estoque'] === 1,
                        'ficha' => array_map(static fn (array $i): array => self::campos($i, 'id_insumo nome unidade quantidade'), $repo->ficha($c->loja, $a['id'])),
                        'complementos' => (new ProdutoFormulario($c->db, $c->loja))->grupos($a['id'])['grupos'] ?? [],
                        'combo' => $combo['ativo'] ? $combo : null, 'pizza' => $meio, 'escolhas' => self::escolhas($c, $a['id'])];
                }),
            new Ferramenta('cardapio_categorias', 'Ver categorias', 'Categorias do cardápio e quantos produtos cada uma tem.', [],
                static fn (Contexto $c): array => ['categorias' => (new CategoriaRepository($c->db))->listar($c->loja)]),
            new Ferramenta('cardapio_complementos', 'Ver complementos', 'Grupos de complementos (adicionais, bordas...) com opções e preços.', [],
                static fn (Contexto $c): array => ['grupos' => array_map(static fn (array $g): array => self::campos($g, 'id nome minimo maximo repetir produtos') + ['opcoes' => array_map(static fn (array $o): array => ['id' => $o['id'], 'nome' => $o['nome'], 'preco' => self::valor($o['preco']), 'disponivel' => $o['disponivel']], $g['opcoes'])],
                    (new ComplementoRepository($c->db))->grupos($c->loja))]),
            new Ferramenta('cardapio_produtos_salvar', 'Cadastrar ou editar produtos', 'Cadastra ou edita de 1 a 50 produtos. Na edição, muda só os campos enviados. Antes de cadastrar vários, confira cardapio_consultar para não repetir. Foto só pelo painel.',
                ['produtos' => self::itens('Produtos.', $produto, 50)],
                static function (Contexto $c, array $a): array {
                    $f = new ProdutoFormulario($c->db, $c->loja);
                    $saida = [];
                    foreach ($a['produtos'] as $p) {
                        try {
                            $r = self::avisar($c, $f->gravar($c->usuario, $p['id'] ?? null, self::formulario($c, $p)), 'produto', isset($p['id']) ? 'editado' : 'criado', $p['id'] ?? null);
                            $saida[] = ['id' => $p['id'] ?? $r->id, 'nome' => $p['nome'] ?? null, 'ok' => $r->ok, 'mensagem' => trim($r->mensagem . ' ' . implode(' ', $r->erros))];
                        } catch (ErroFerramenta $erro) {
                            $saida[] = ['id' => $p['id'] ?? null, 'nome' => $p['nome'] ?? null, 'ok' => false, 'mensagem' => $erro->getMessage()];
                        }
                    }
                    return self::placar($saida);
                }, true, static function (Contexto $c, array $a): ?array {
                    $repo = new ProdutoRepository($c->db);
                    $linhas = [];
                    $sensivel = count($a['produtos']) > 1;
                    foreach ($a['produtos'] as $p) {
                        if (!isset($p['id'])) {
                            if (!isset($p['nome'], $p['preco'])) {
                                throw new ErroFerramenta('Produto novo precisa de nome e preço.');
                            }
                            $linhas[] = 'Cadastrar ' . $p['nome'] . ' por ' . self::brl($p['preco']) . (isset($p['categoria']) ? ' em ' . $p['categoria'] : '');
                            continue;
                        }
                        $antes = self::achar($repo->buscar($c->loja, $p['id']), 'Produto ' . $p['id']);
                        $partes = isset($p['preco']) ? ['preço de ' . self::brl($antes['preco']) . ' para ' . self::brl($p['preco'])] : [];
                        $outros = array_diff(array_keys($p), ['id', 'preco']);
                        $sensivel = $sensivel || isset($p['preco']) || isset($p['estoque']) || isset($p['estoque_tem']);
                        $linhas[] = 'Editar ' . $antes['nome'] . ': ' . implode('; ', [...$partes, ...array_map(static fn (string $k): string => $k . ' = ' . (is_scalar($p[$k]) ? (is_bool($p[$k]) ? ($p[$k] ? 'sim' : 'não') : mb_strimwidth((string) $p[$k], 0, 80, '...')) : json_encode($p[$k], JSON_UNESCAPED_UNICODE)), $outros)]);
                    }
                    return $sensivel ? $linhas : null;
                }),
            new Ferramenta('cardapio_precos_reajustar', 'Reajustar preços', 'Aumenta ou baixa em % ou em reais os preços de uma categoria, de produtos escolhidos ou de todo o cardápio.', [
                'percentual' => self::numero('Ex.: 5 aumenta 5%; -10 baixa 10%.', -90, 500), 'reais' => self::numero('Ex.: 2 soma R$ 2; -1.5 tira R$ 1,50.', -10000, 10000),
                'categoria' => self::texto('Só os produtos desta categoria.', false, 80), 'ids' => self::itens('Só estes produtos.', ['type' => 'integer', 'minimum' => 1], 200, false),
                'todos' => self::sim('true = todo o cardápio (exigido quando não há categoria nem ids).'),
                'terminar_em' => self::opcao('Arredonda para cima até terminar assim.', ['00', '50', '90', '99']),
            ], static function (Contexto $c, array $a): array {
                $f = new ProdutoFormulario($c->db, $c->loja);
                $saida = [];
                foreach (self::reajuste($c, $a) as $p) {
                    $valores = $f->valores($p['id']);
                    $r = $valores === null ? \Cardapim\Services\Gerencia\Resultado::falha('Produto não encontrado.') : self::avisar($c, $f->gravar($c->usuario, $p['id'], ['preco' => self::campoReais($p['novo'])] + $valores), 'produto', 'editado', $p['id']);
                    $saida[] = ['id' => $p['id'], 'nome' => $p['nome'], 'ok' => $r->ok, 'preco_antes' => $p['antes'], 'preco_novo' => $p['novo'], 'mensagem' => trim($r->mensagem . ' ' . implode(' ', $r->erros))];
                }
                return self::placar($saida) + ['para_desfazer' => 'Use cardapio_produtos_salvar com os valores de preco_antes.'];
            }, true, static fn (Contexto $c, array $a): array => array_map(static fn (array $p): string => $p['nome'] . ': de ' . self::brl($p['antes']) . ' para ' . self::brl($p['novo']), self::reajuste($c, $a))),
            new Ferramenta('cardapio_produto_situacao', 'Pausar ou voltar a vender', 'Pausa ou volta a vender produtos, no cardápio online, no caixa e no iFood.', [
                'ids' => self::itens('Produtos.', ['type' => 'integer', 'minimum' => 1], 100), 'a_venda' => self::sim('true vende, false pausa.', true),
            ], static function (Contexto $c, array $a): array {
                $s = new ProdutoService($c->db, $c->usuario, $c->loja);
                $repo = new ProdutoRepository($c->db);
                $saida = [];
                foreach (array_unique($a['ids']) as $id) {
                    $p = $repo->buscar($c->loja, $id);
                    // O servico alterna: so chama quando a situacao e diferente, para repetir a chamada nao desfazer.
                    $r = $p !== null && ((int) $p['disponivel'] === 1) === $a['a_venda'] ? \Cardapim\Services\Gerencia\Resultado::sucesso('"' . $p['nome'] . '" já estava assim.') : self::avisar($c, $s->alternarDisponivel($id), 'produto', 'situacao', $id);
                    $saida[] = ['id' => $id, 'ok' => $r->ok, 'mensagem' => $r->mensagem];
                }
                return self::placar($saida);
            }, true, static function (Contexto $c, array $a): ?string {
                $ids = array_values(array_unique($a['ids']));
                $repo = new ProdutoRepository($c->db);
                $nomes = array_map(static fn (int $id): string => (string) self::achar($repo->buscar($c->loja, $id), 'Produto ' . $id)['nome'], $ids);
                return count($ids) > 1 ? ($a['a_venda'] ? 'Voltar a vender: ' : 'Pausar: ') . implode(', ', $nomes) . '.' : null;
            }),
            new Ferramenta('cardapio_produto_excluir', 'Excluir produto', 'Exclui um produto do cardápio. Os pedidos antigos continuam no histórico. Para tirar de venda por um tempo, prefira pausar.', ['id' => self::id('Produto.')],
                static fn (Contexto $c, array $a) => self::avisar($c, (new ProdutoService($c->db, $c->usuario, $c->loja))->excluir($a['id']), 'produto', 'excluido', $a['id']),
                true, static fn (Contexto $c, array $a): string => 'Excluir o produto ' . self::achar((new ProdutoRepository($c->db))->buscar($c->loja, $a['id']), 'Produto')['nome'] . '. Não dá para desfazer.', destroi: true),
            new Ferramenta('cardapio_categoria_salvar', 'Criar ou renomear categoria', 'Sem id cria; com id renomeia.', ['id' => self::id('Categoria.', false), 'nome' => self::texto('Nome.', true, 80)],
                static fn (Contexto $c, array $a) => self::avisar($c, (new CategoriaService($c->db, $c->usuario, $c->loja))->salvar($a['id'] ?? null, $a['nome']), 'categoria', isset($a['id']) ? 'editada' : 'criada', $a['id'] ?? null), true),
            new Ferramenta('cardapio_categoria_excluir', 'Excluir categoria', 'Exclui a categoria; os produtos ficam sem categoria.', ['id' => self::id('Categoria.')],
                static fn (Contexto $c, array $a) => self::avisar($c, (new CategoriaService($c->db, $c->usuario, $c->loja))->excluir($a['id']), 'categoria', 'excluida', $a['id']),
                true, static fn (Contexto $c, array $a): string => 'Excluir a categoria ' . self::achar((new CategoriaRepository($c->db))->buscar($c->loja, $a['id']), 'Categoria')['nome'] . '. Os produtos dela ficam sem categoria.', destroi: true),
            new Ferramenta('cardapio_complemento_salvar', 'Criar ou editar grupo de complementos', 'Com id, a lista de opções SUBSTITUI a atual: envie todas, com o id das que já existem. Depois ligue o grupo ao produto em cardapio_produtos_salvar.', [
                'id' => self::id('Grupo existente.', false), 'nome' => self::texto('Nome. Ex.: Bordas.', true, 80), 'minimo' => self::inteiro('Mínimo de escolhas (0 = opcional).', 0, 30, true), 'maximo' => self::inteiro('Máximo de escolhas.', 1, 30, true),
                'repetir' => self::sim('O cliente pode escolher a mesma opção mais de uma vez.'),
                'opcoes' => self::itens('Opções.', self::objeto(['id' => self::id('Opção existente.', false), 'nome' => self::texto('Nome.', true, 80), 'preco' => self::reais('Preço (0 = grátis).', true), 'descricao' => self::texto('Descrição.', false, 200), 'disponivel' => self::sim('Padrão true.')]), 50),
            ], static function (Contexto $c, array $a) {
                return self::avisar($c, (new ComplementoService($c->db, $c->usuario, $c->loja))->salvar($a['id'] ?? null, self::grupo($c, $a)), 'complemento', isset($a['id']) ? 'editado' : 'criado', $a['id'] ?? null);
            }, true, static function (Contexto $c, array $a): ?array {
                if (!isset($a['id'])) {
                    return null;
                }
                $g = self::achar((new ComplementoRepository($c->db))->grupo($c->loja, $a['id']), 'Grupo');
                $ficam = array_column($a['opcoes'], 'id');
                return ['grupo' => $g['nome'], 'opcoes_que_ficam' => array_map(static fn (array $o): string => $o['nome'] . ' ' . self::brl($o['preco']), $a['opcoes']),
                    'opcoes_que_saem' => array_values(array_map(static fn (array $o): string => (string) $o['nome'], array_filter($g['opcoes'], static fn (array $o): bool => !in_array((int) $o['id'], $ficam, true))))];
            }),
            new Ferramenta('cardapio_complemento_situacao', 'Pausar ou voltar opção de complemento', 'Pausa ou volta uma opção (ex.: acabou o bacon).', ['id_opcao' => self::id('Opção.'), 'disponivel' => self::sim('true volta, false pausa.', true)],
                static function (Contexto $c, array $a) {
                    $o = self::achar((new ComplementoRepository($c->db))->opcao($c->loja, $a['id_opcao']), 'Opção');
                    return (bool) $o['disponivel'] === $a['disponivel'] ? \Cardapim\Services\Gerencia\Resultado::sucesso('Já estava assim.') : self::avisar($c, (new ComplementoService($c->db, $c->usuario, $c->loja))->alternarOpcao($a['id_opcao']), 'complemento', 'situacao', $a['id_opcao']);
                }, true),
            new Ferramenta('cardapio_complemento_excluir', 'Excluir grupo de complementos', 'Exclui o grupo e tira ele dos produtos.', ['id' => self::id('Grupo.')],
                static fn (Contexto $c, array $a) => self::avisar($c, (new ComplementoService($c->db, $c->usuario, $c->loja))->excluirGrupo($a['id']), 'complemento', 'excluido', $a['id']),
                true, static fn (Contexto $c, array $a): string => 'Excluir o grupo ' . self::achar((new ComplementoRepository($c->db))->grupo($c->loja, $a['id']), 'Grupo')['nome'] . ' e tirar dos produtos.', destroi: true),
        ];
    }

    /** @param list<array{ok:bool}> $itens */
    public static function placar(array $itens): array
    {
        $certos = count(array_filter($itens, static fn (array $i): bool => $i['ok']));
        if ($certos === 0 && $itens !== []) {
            throw new ErroFerramenta('Nada foi alterado. ' . implode(' | ', array_map(static fn (array $i): string => (string) ($i['nome'] ?? $i['id'] ?? '') . ': ' . $i['mensagem'], array_slice($itens, 0, 10))));
        }
        return ['ok' => $certos === count($itens), 'mensagem' => count($itens) === 1 ? $itens[0]['mensagem'] : $certos . ' de ' . count($itens) . ' concluído(s).', 'itens' => $itens];
    }

    /** @return list<array{id:int,nome:string,antes:float,novo:float}> */
    private static function reajuste(Contexto $c, array $a): array
    {
        if (isset($a['percentual']) === isset($a['reais'])) {
            throw new ErroFerramenta('Informe percentual ou reais (só um dos dois).');
        }
        $ids = $a['ids'] ?? [];
        if ($ids === [] && !isset($a['categoria']) && !($a['todos'] ?? false)) {
            throw new ErroFerramenta('Diga a categoria, os ids ou todos = true.');
        }
        $saida = [];
        foreach ((new ProdutoRepository($c->db))->listar($c->loja) as $p) {
            if (($ids !== [] && !in_array((int) $p['id'], $ids, true)) || (isset($a['categoria']) && mb_strtolower(trim((string) $p['categoria'])) !== mb_strtolower($a['categoria']))) {
                continue;
            }
            $antes = Numero::centavos((string) $p['preco']);
            $novo = isset($a['percentual']) ? (int) round($antes * (100 + $a['percentual']) / 100) : $antes + (int) round($a['reais'] * 100);
            if (isset($a['terminar_em'])) {
                $fim = (int) $a['terminar_em'];
                $novo = $novo - $novo % 100 + $fim + ($novo % 100 > $fim ? 100 : 0);
            }
            if ($novo <= 0) {
                throw new ErroFerramenta($p['nome'] . ' ficaria sem preço. Nada foi alterado.');
            }
            if ($novo !== $antes) {
                $saida[] = ['id' => (int) $p['id'], 'nome' => (string) $p['nome'], 'antes' => $antes / 100, 'novo' => $novo / 100];
            }
        }
        if ($saida === [] || count($saida) > 200) {
            throw new ErroFerramenta($saida === [] ? 'Nenhum produto muda de preço com esses dados.' : 'São ' . count($saida) . ' produtos. Faça por categoria (até 200 por vez).');
        }
        return $saida;
    }

    private static function formulario(Contexto $c, array $p): array
    {
        $f = isset($p['id']) ? self::achar((new ProdutoFormulario($c->db, $c->loja))->valores($p['id']), 'Produto') : ['nome' => '', 'preco' => '', 'categoria' => '', 'controle' => 'livre', 'disponivel' => '1', 'unidade_venda' => 'un', 'grupos' => [], 'ordem_grupo' => []];
        foreach (['nome', 'descricao', 'codigo'] as $k) {
            if (isset($p[$k])) {
                $f[$k] = $p[$k];
            }
        }
        if (isset($p['preco'])) {
            $f['preco'] = self::campoReais($p['preco']);
        }
        if (isset($p['disponivel'])) {
            $f['disponivel'] = self::marcado($p['disponivel']);
        }
        if (isset($p['vende_por'])) {
            $f['unidade_venda'] = $p['vende_por'];
        }
        if (isset($p['categoria'])) {
            $id = self::categoria($c, $p['categoria']);
            $f['categoria'] = $p['categoria'] === '' ? '' : ($id !== null ? (string) $id : ProdutoService::CATEGORIA_NOVA);
            $f['nova_categoria'] = $p['categoria'];
        }
        if (isset($p['estoque'])) {
            $f['controle'] = ['livre' => 'livre', 'contar' => 'proprio', 'ficha' => 'estoque'][$p['estoque']];
        }
        if ((isset($p['estoque_tem']) || isset($p['estoque_minimo'])) && $f['controle'] !== 'proprio') {
            throw new ErroFerramenta('Este produto não conta unidades. Envie também estoque = "contar".');
        }
        if (isset($p['estoque_tem'])) {
            $f['estoque_quantidade'] = self::campoQtd($p['estoque_tem']);
        }
        if (isset($p['estoque_minimo'])) {
            $f['estoque_minimo_produto'] = self::campoQtd($p['estoque_minimo']);
        }
        if (isset($p['ficha'])) {
            $f['ficha_insumo'] = array_map(static fn (array $i): string => (string) $i['id_insumo'], $p['ficha']);
            $f['ficha_quantidade'] = array_map(static fn (array $i): string => self::campoQtd($i['quantidade']), $p['ficha']);
            $f['ficha_controla'] = array_fill(0, count($p['ficha']), '1');
        }
        if (isset($p['complementos'])) {
            $f['grupos'] = array_map('strval', $p['complementos']);
            $f['ordem_grupo'] = array_combine($p['complementos'], array_map('strval', range(1, max(1, count($p['complementos'])))) ?: []) ?: [];
        }
        if (isset($p['combo_itens'])) {
            if (isset($p['id']) && (new ComboRepository($c->db))->configuracao($c->loja, $p['id'])['grupos'] !== []) {
                throw new ErroFerramenta('Este combo tem escolhas do cliente. Edite os itens dele no painel, para não perder as escolhas.');
            }
            $f = ['combo_enviado' => '1', 'combo_ativo' => $p['combo_itens'] === [] ? '' : '1', 'combo_fixo_produto' => array_map(static fn (array $i): string => (string) $i['id_produto'], $p['combo_itens']),
                'combo_fixo_qtd' => array_map(static fn (array $i): string => (string) $i['quantidade'], $p['combo_itens'])] + $f;
        }
        if (isset($p['pizza'])) {
            $z = $p['pizza'];
            $cat = isset($z['categoria_dos_sabores']) ? self::categoria($c, $z['categoria_dos_sabores']) : null;
            $f = ['meio_enviado' => '1', 'meio_ativo' => '1', 'meio_minimo' => (string) $z['minimo'], 'meio_maximo' => (string) $z['maximo'], 'meio_regra' => $z['regra_preco'],
                'meio_origem' => isset($z['categoria_dos_sabores']) ? 'categoria' : 'produtos', 'meio_categoria' => (string) ($cat ?? ''), 'meio_sabores' => array_map('strval', $z['sabores'] ?? [])] + $f;
        }
        return $f;
    }

    private static function categoria(Contexto $c, string $nome): ?int
    {
        foreach ((new CategoriaRepository($c->db))->listar($c->loja) as $cat) {
            if (mb_strtolower(trim((string) $cat['nome'])) === mb_strtolower(trim($nome))) {
                return (int) $cat['id'];
            }
        }
        return null;
    }

    /** Grupos com os ids que comanda_lancar aceita (complementos, sabores da pizza e escolhas do combo). */
    private static function escolhas(Contexto $c, int $id): array
    {
        $combo = \Cardapim\Modules\Catalog\Combo::carregar($c->db, $c->loja, [$id])[$id] ?? null;
        $grupos = $combo !== null ? ($combo['grupos'] ?? []) : (\Cardapim\Modules\Catalog\Complementos::carregar($c->db, $c->loja, [$id])[$id] ?? []);
        return array_values(array_map(static fn (array $g): array => self::campos($g, 'nome minimo maximo repetir') + ['opcoes' => array_values(array_map(static fn (array $o): array => self::campos($o, 'id nome preco disponivel'), $g['opcoes'] ?? []))], $grupos));
    }

    /** Mantem ficha, codigo e limite das opcoes que ja existem. */
    private static function grupo(Contexto $c, array $a): array
    {
        $atuais = [];
        if (isset($a['id'])) {
            foreach (self::achar((new ComplementoRepository($c->db))->grupo($c->loja, $a['id']), 'Grupo')['opcoes'] as $o) {
                $atuais[(int) $o['id']] = $o;
            }
        }
        return ['nome' => $a['nome'], 'minimo' => (string) $a['minimo'], 'maximo' => (string) $a['maximo'], 'repetir' => self::marcado($a['repetir'] ?? false),
            'opcoes' => array_map(static function (array $o) use ($atuais): array {
                if (isset($o['id']) && !isset($atuais[$o['id']])) {
                    throw new ErroFerramenta('A opção ' . $o['id'] . ' não é deste grupo.');
                }
                $x = $atuais[$o['id'] ?? 0] ?? [];
                $ficha = $x['ficha'][0] ?? null;
                return ['id' => isset($o['id']) ? (string) $o['id'] : '', 'nome' => $o['nome'], 'preco' => self::campoReais($o['preco']), 'codigo' => (string) ($x['codigo'] ?? ''), 'descricao' => $o['descricao'] ?? (string) ($x['descricao'] ?? ''),
                    'disponivel' => self::marcado($o['disponivel'] ?? (bool) ($x['disponivel'] ?? true)), 'qtd_max' => (string) ($x['qtd_max'] ?? ''), 'insumo' => $ficha !== null ? (string) $ficha['id_insumo'] : '',
                    'quantidade' => isset($ficha['quantidade']) ? Numero::decimalCampo($ficha['quantidade']) : '', 'controla_estoque' => (string) ($ficha['linha_controla_estoque'] ?? 1)];
            }, $a['opcoes'])];
    }
}
