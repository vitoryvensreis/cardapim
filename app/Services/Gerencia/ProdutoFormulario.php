<?php

declare(strict_types=1);

namespace Cardapim\Services\Gerencia;

use Cardapim\Modules\Catalog\Combo;
use Cardapim\Modules\Catalog\MeioAMeio;
use Cardapim\Modules\Inventory\Quantidade;
use Cardapim\Modules\Inventory\QuantidadeVenda;
use Cardapim\Repositories\Estoque\ComboRepository;
use Cardapim\Repositories\Estoque\ComplementoRepository;
use Cardapim\Repositories\Estoque\InsumoRepository;
use Cardapim\Repositories\Estoque\MeioAMeioRepository;
use Cardapim\Repositories\Estoque\ProdutoRepository;
use Cardapim\Services\Agendamentos\RegrasAgendamento;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Numero;
use PDO;

/**
 * Produto salvo -> valores do formulario, e gravacao completa (produto, combo e Meio a Meio).
 * Usado pela tela do produto e pelo Assistente de IA: mudar um campo nunca apaga os outros.
 */
final class ProdutoFormulario
{
    public function __construct(private readonly PDO $db, private readonly int $idRestaurante)
    {
    }

    /** @return array<string,mixed>|null */
    public function valores(int $id): ?array
    {
        $repo = new ProdutoRepository($this->db);
        $produto = $repo->buscar($this->idRestaurante, $id);
        if ($produto === null) {
            return null;
        }
        $ficha = $repo->ficha($this->idRestaurante, $id);
        $proprio = (new InsumoRepository($this->db))->doProduto($this->idRestaurante, $id);
        $campoQtd = static fn (string $d, string $u): string => $u === 'un' ? (string) intdiv(Quantidade::paraMilesimos($d), 1000) : Numero::decimalCampo($d);
        $extraProprio = $proprio === null ? [] : [
            'estoque_quantidade' => $campoQtd($proprio['estoque_atual'], $proprio['unidade']),
            'estoque_quantidade_antes' => $campoQtd($proprio['estoque_atual'], $proprio['unidade']),
            'estoque_minimo_produto' => (float) $proprio['estoque_minimo'] > 0 ? $campoQtd($proprio['estoque_minimo'], $proprio['unidade']) : '',
            'estoque_custo' => $proprio['custo_unitario'] !== null ? Numero::dinheiroCampo($proprio['custo_unitario']) : '',
        ];
        if ($proprio !== null) {
            $ficha = []; // a ficha automatica (1 unidade) nao aparece: o estoque e mostrado nos campos acima
        }
        return $extraProprio + RegrasAgendamento::paraFormulario($produto) + [
            'nome' => (string) $produto['nome'],
            'categoria' => $produto['id_categoria'] === null ? '' : (string) $produto['id_categoria'],
            'preco' => Numero::dinheiroCampo((string) $produto['preco']),
            'codigo' => (string) ($produto['codigo'] ?? ''),
            'descricao' => (string) ($produto['descricao'] ?? ''),
            'controle' => (int) $produto['controla_estoque'] !== 1 ? 'livre' : ($proprio !== null ? 'proprio' : 'estoque'),
            'disponivel' => (int) $produto['disponivel'] === 1 ? '1' : '',
            'ficha_insumo' => array_map(static fn (array $i): string => (string) $i['id_insumo'], $ficha),
            'ficha_quantidade' => array_map(static fn (array $i): string => $i['quantidade'] === null ? '' : Numero::decimalCampo($i['quantidade']), $ficha),
            'ficha_controla' => array_map(static fn (array $i): string => (string) ($i['linha_controla_estoque'] ?? 1), $ficha),
            'unidade_venda' => (string) ($produto['unidade_venda'] ?? 'un'),
            'venda_minima' => $produto['venda_minima'] !== null ? QuantidadeVenda::campo(QuantidadeVenda::doBanco($produto['venda_minima'])) : '',
            'porcoes' => array_map(static fn (string $p): string => QuantidadeVenda::campo(QuantidadeVenda::doBanco($p)), $repo->porcoes($this->idRestaurante, $id)),
        ] + $this->grupos($id);
    }

    /** @return array<string,mixed> */
    public function grupos(int $idProduto): array
    {
        if (!Esquema::tem($this->db, 'complementos')) {
            return [];
        }
        $ids = (new ComplementoRepository($this->db))->idsGruposDoProduto($this->idRestaurante, $idProduto);
        $ordem = [];
        foreach ($ids as $pos => $idGrupo) {
            $ordem[$idGrupo] = (string) ($pos + 1);
        }
        return ['grupos' => array_map('strval', $ids), 'ordem_grupo' => $ordem];
    }

    /** Confere combo e Meio a Meio ANTES de gravar o produto: com erro, nada e gravado. @param array<string,mixed> $entrada */
    public function gravar(UsuarioLogado $autor, ?int $id, array $entrada): Resultado
    {
        $combo = (new ComboCadastro($this->db, $this->idRestaurante))->ler($entrada, $id);
        $meio = (new MeioAMeioCadastro($this->db, $this->idRestaurante))->ler($entrada, $id);
        if ($combo['erros'] !== [] || $meio['erros'] !== []) {
            return Resultado::falha('Confira os dados do produto.', $combo['erros'] + $meio['erros']);
        }
        $r = (new ProdutoService($this->db, $autor, $this->idRestaurante))->salvar($id, $entrada);
        $idProduto = $id ?? $r->id;
        if ($r->ok && $idProduto !== null) {
            $this->salvarCombo($idProduto, $combo);
            $this->salvarMeio($idProduto, $meio);
        }
        return $r;
    }

    public function salvarMeio(int $idProduto, array $meio): void
    {
        if ($meio['enviado'] && MeioAMeio::ativo($this->db)) {
            $this->transacao(fn () => (new MeioAMeioRepository($this->db))->salvar($this->idRestaurante, $idProduto, $meio['ativo'] ? $meio['config'] : null));
        }
    }

    public function salvarCombo(int $idProduto, array $c): void
    {
        if ($c['enviado'] && Combo::ativo($this->db)) {
            $this->transacao(fn () => (new ComboRepository($this->db))->salvar($this->idRestaurante, $idProduto, $c['ativo'], $c['maximo'], $c['fixos'], $c['opcoes'], $c['grupos']));
        }
    }

    private function transacao(\Closure $acao): void
    {
        $this->db->beginTransaction();
        try {
            $acao();
            $this->db->commit();
        } catch (\Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
    }
}
