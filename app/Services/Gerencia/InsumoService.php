<?php

declare(strict_types=1);

namespace Cardapim\Services\Gerencia;

use Cardapim\Modules\Inventory\ControleInsumo;
use Cardapim\Modules\Inventory\DisponibilidadeProdutos;
use Cardapim\Realtime\TempoReal;
use Cardapim\Services\Ifood\IfoodCatalogo;
use Cardapim\Modules\Inventory\Quantidade;
use Cardapim\Shared\Esquema;
use Cardapim\Modules\Inventory\UnidadeMedida;
use Cardapim\Repositories\Estoque\InsumoRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Shared\Numero;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/** Cadastro, edicao, reposicao e exclusao de insumos, com validacao e auditoria. */
final class InsumoService
{
    private const ROTULOS = [
        'nome' => 'Nome', 'unidade' => 'Unidade', 'estoque_atual' => 'Estoque', 'estoque_minimo' => 'Mínimo',
        'custo_unitario' => 'Custo', 'ativo' => 'Ativo', 'controla_estoque' => 'Controla quantidade',
    ];

    private readonly InsumoRepository $insumos;

    public function __construct(private readonly PDO $db, private readonly UsuarioLogado $autor, private readonly int $idRestaurante)
    {
        $this->insumos = new InsumoRepository($db);
    }

    /** @param array<string,mixed> $entrada dados do formulario */
    public function salvar(?int $id, array $entrada): Resultado
    {
        $travar = $id !== null && ControleInsumo::liberado($this->db);
        $propria = $travar && !$this->db->inTransaction();
        if ($propria) {
            $this->db->beginTransaction();
        }
        try {
            $r = $this->salvarInterno($id, $entrada, $travar);
            if ($propria) {
                $r->ok ? $this->db->commit() : $this->db->rollBack();
            }
            return $r;
        } catch (Throwable $erro) {
            if ($propria && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
    }

    private function salvarInterno(?int $id, array $entrada, bool $travar): Resultado
    {
        $antes = null;
        if ($id !== null) {
            $antes = $this->insumos->buscar($this->idRestaurante, $id, $travar);
            if ($antes === null) {
                return Resultado::falha('Insumo não encontrado. Ele pode ter sido excluído.');
            }
            if (($dono = $this->insumos->produtoDono($this->idRestaurante, $id)) !== null) {
                return Resultado::falha('Este estoque é do produto "' . $dono['nome'] . '". Altere pela tela do produto.');
            }
        }
        $liberado = ControleInsumo::liberado($this->db);
        [$dados, $erros] = $this->validar($entrada, $id, $antes);
        if ($liberado && $antes !== null) {
            // A edicao comum nao pode sobrescrever uma pausa feita em outra tela.
            unset($dados['ativo']);
        }
        if ($antes !== null && !isset($erros['unidade']) && $dados['unidade'] !== $antes['unidade']) {
            $produtos = $this->insumos->produtosQueUsam($this->idRestaurante, (int) $id);
            if ($produtos !== []) {
                $erros['unidade'] = 'Não dá para trocar a unidade: este insumo está na ficha de ' . self::lista($produtos) . '. Tire ele das fichas primeiro.';
            }
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }

        try {
            if ($antes === null) {
                $novoId = $this->insumos->criar($this->idRestaurante, $dados);
                $unidade = UnidadeMedida::from($dados['unidade']);
                Auditoria::registrar($this->autor, 'Insumo cadastrado', sprintf(
                    '%s (%s): estoque %s, mínimo %s.',
                    $dados['nome'],
                    $unidade->sigla(),
                    $unidade->formatar(Quantidade::paraMilesimos($dados['estoque_atual'])),
                    $unidade->formatar(Quantidade::paraMilesimos($dados['estoque_minimo'])),
                ));
                return Resultado::sucesso('Insumo "' . $dados['nome'] . '" cadastrado.', $novoId);
            }
            $this->insumos->atualizar($this->idRestaurante, (int) $id, $dados);
            Auditoria::registrar($this->autor, 'Insumo editado', $antes['nome'] . ' - ' . Auditoria::diferencas(
                [...$antes, 'ativo' => (int) $antes['ativo'] === 1, 'controla_estoque' => (int) ($antes['controla_estoque'] ?? 1) === 1],
                [...$dados, 'ativo' => (int) ($dados['ativo'] ?? $antes['ativo']) === 1, 'controla_estoque' => (int) ($dados['controla_estoque'] ?? $antes['controla_estoque'] ?? 1) === 1], self::ROTULOS));
            return Resultado::sucesso('Insumo "' . $dados['nome'] . '" atualizado.', $id);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                return Resultado::falha('Confira os campos destacados.', ['nome' => 'Já existe um insumo com este nome.']);
            }
            throw $exception;
        }
    }

    /** A pausa e independente da quantidade e nao altera pedidos anteriores. */
    public function definirPausa(int $id, bool $pausado): Resultado
    {
        if (!ControleInsumo::liberado($this->db)) {
            return Resultado::falha('Esta função ainda não está disponível.');
        }
        $this->db->beginTransaction();
        try {
            // Serializa as mudancas de pausa do mesmo restaurante, inclusive a propagacao derivada.
            $r = $this->db->prepare('SELECT id FROM restaurantes WHERE id = ?' . self::paraAtualizar($this->db));
            $r->execute([$this->idRestaurante]);
            if ($r->fetchColumn() === false) {
                $this->db->rollBack();
                return Resultado::falha('Restaurante não encontrado.');
            }
            $trava = $this->db->prepare('SELECT id, nome, ativo FROM insumos WHERE id = ? AND id_restaurante = ? AND excluido_em IS NULL' . self::paraAtualizar($this->db));
            $trava->execute([$id, $this->idRestaurante]);
            $insumo = $trava->fetch(PDO::FETCH_ASSOC);
            if ($insumo === false || $this->insumos->produtoDono($this->idRestaurante, $id) !== null) {
                $this->db->rollBack();
                return Resultado::falha('Insumo não encontrado ou indisponível para esta ação.');
            }
            $ativo = $pausado ? 0 : 1;
            if ((int) $insumo['ativo'] === $ativo) {
                $this->db->commit();
                return Resultado::sucesso($pausado ? 'O insumo já está pausado.' : 'O insumo já está ativo.', $id);
            }
            $disp = new DisponibilidadeProdutos($this->db);
            $antes = $disp->verificar($this->idRestaurante);
            if (!$this->insumos->definirAtivo($this->idRestaurante, $id, $ativo)) {
                $this->db->rollBack();
                return Resultado::falha('O insumo foi alterado. Atualize a lista.');
            }
            $depois = $disp->verificar($this->idRestaurante);
            $mudaram = [];
            $afetados = [];
            foreach ($depois as $produto => $d) {
                if (($antes[$produto]['disponivel'] ?? false) !== $d['disponivel']) {
                    $mudaram[] = (int) $produto;
                }
                if (($antes[$produto] ?? null) !== $d) {
                    $afetados[] = (int) $produto;
                }
            }
            // Fichas diretamente ligadas tambem devem ser reconciliadas quando ha outro bloqueio.
            $q = $this->db->prepare('SELECT DISTINCT id_produto FROM produto_insumos WHERE id_restaurante = ? AND id_insumo = ?');
            $q->execute([$this->idRestaurante, $id]);
            $afetados = array_values(array_unique([...$afetados, ...array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))]));
            $pendentes = (new IfoodCatalogo($this->db, $this->idRestaurante))->marcarPausaInsumo($afetados);
            TempoReal::registrar($this->db, $this->idRestaurante, 'estoque', 'estoque.alterado', [
                'area' => 'insumo', 'acao' => $pausado ? 'pausado' : 'retomado', 'id' => $id,
            ]);
            $this->db->commit();
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
        Auditoria::registrar($this->autor, $pausado ? 'Insumo pausado' : 'Insumo retomado', (string) $insumo['nome']);
        $mensagem = $insumo['nome'] . ($pausado ? ' pausado.' : ' retomado.');
        $mensagem .= ' ' . count($mudaram) . ' produto(s) tiveram a disponibilidade atualizada.';
        if ($pendentes > 0) {
            $mensagem .= ' A atualização do iFood será processada automaticamente.';
        }
        return Resultado::sucesso($mensagem, $id);
    }

    /** Soma a quantidade que chegou ao estoque atual (entrada rapida). */
    public function repor(int $id, string $quantidadeTexto): Resultado
    {
        try {
            $entrada = Quantidade::paraMilesimos($quantidadeTexto === '' ? '0' : $quantidadeTexto);
        } catch (InvalidArgumentException) {
            return Resultado::falha('Digite a quantidade que chegou, com até 3 casas decimais. Exemplo: 2,5');
        }
        if ($entrada <= 0) {
            return Resultado::falha('Digite uma quantidade maior que zero.');
        }

        $this->db->beginTransaction();
        try {
            $flag = Esquema::tem($this->db, 'insumo_sem_controle') ? 'controla_estoque' : '1 AS controla_estoque';
            $trava = $this->db->prepare('SELECT id, nome, unidade, estoque_atual, ' . $flag . ' FROM insumos WHERE id = ? AND id_restaurante = ? AND excluido_em IS NULL' . self::paraAtualizar($this->db));
            $trava->execute([$id, $this->idRestaurante]);
            $insumo = $trava->fetch(PDO::FETCH_ASSOC);
            if ($insumo === false) {
                $this->db->rollBack();
                return Resultado::falha('Insumo não encontrado. Ele pode ter sido excluído.');
            }
            if ((int) $insumo['controla_estoque'] !== 1) {
                $this->db->rollBack();
                return Resultado::falha('Este insumo não controla quantidade.');
            }
            $antes = Quantidade::paraMilesimos((string) $insumo['estoque_atual']);
            $depois = $antes + $entrada;
            if ($depois > 99_999_999_999_999) {
                $this->db->rollBack();
                return Resultado::falha('Quantidade grande demais. Confira o número digitado.');
            }
            $this->insumos->definirEstoque($this->idRestaurante, $id, Quantidade::paraDecimal($depois));
            $this->db->commit();
        } catch (\Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        $unidade = UnidadeMedida::from((string) $insumo['unidade']);
        Auditoria::registrar($this->autor, 'Estoque reposto', sprintf(
            '%s: +%s (de %s para %s).',
            $insumo['nome'],
            $unidade->formatar($entrada),
            $unidade->formatar($antes),
            $unidade->formatar($depois),
        ));
        return Resultado::sucesso(sprintf('Pronto! %s agora tem %s.', $insumo['nome'], $unidade->formatar($depois)), $id);
    }

    public function excluir(int $id): Resultado
    {
        $insumo = $this->insumos->buscar($this->idRestaurante, $id);
        if ($insumo === null) {
            return Resultado::falha('Insumo não encontrado. Ele pode já ter sido excluído.');
        }
        if (($dono = $this->insumos->produtoDono($this->idRestaurante, $id)) !== null) {
            return Resultado::falha('Este estoque é do produto "' . $dono['nome'] . '". Para parar de contar, mude o produto para outra opção de estoque.');
        }
        // Keep historical recipes and movements intact. Deactivating the ingredient also
        // marks any active recipes that still depend on it as unavailable for sale.
        $produtos = $this->insumos->produtosAtivosQueUsam($this->idRestaurante, $id);
        $complementos = \Cardapim\Shared\Esquema::tem($this->db, 'complementos')
            ? (new \Cardapim\Repositories\Estoque\ComplementoRepository($this->db))->queUsamInsumo($this->idRestaurante, $id) : [];
        $this->db->beginTransaction();
        try {
            $this->insumos->arquivar($this->idRestaurante, $id, (string) $insumo['nome']);
            $this->db->commit();
        } catch (PDOException $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception->getCode() === '23000') {
                return Resultado::falha('Não foi possível arquivar o insumo. Confira se já existe outro com o mesmo nome.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
        Auditoria::registrar($this->autor, 'Insumo excluído', sprintf('%s (arquivado; estoque %s %s; produtos ativos afetados: %s; complementos afetados: %s).',
            $insumo['nome'], Numero::decimalCampo((string) $insumo['estoque_atual']), $insumo['unidade'], self::lista($produtos), self::lista($complementos)));
        return Resultado::sucesso('Insumo "' . $insumo['nome'] . '" removido da lista. O histórico foi mantido.'
            . ($produtos !== [] || $complementos !== [] ? ' Produtos e complementos que ainda usam esse insumo ficam indisponíveis até corrigir suas fichas técnicas.' : ''));
    }

    /**
     * @param array<string,mixed> $e
     * @return array{0:array{nome:string,unidade:string,estoque_atual:string,estoque_minimo:string,custo_unitario:?string,ativo:int}, 1:array<string,string>}
     */
    private function validar(array $e, ?int $id, ?array $antes = null): array
    {
        $erros = [];
        $nome = self::texto($e['nome'] ?? '');
        if (mb_strlen($nome) < 2 || mb_strlen($nome) > 120) {
            $erros['nome'] = 'Digite um nome entre 2 e 120 letras.';
        } elseif ($this->insumos->nomeEmUso($this->idRestaurante, $nome, $id)) {
            $erros['nome'] = 'Já existe um insumo com este nome.';
        }

        $unidade = UnidadeMedida::tryFrom((string) ($e['unidade'] ?? ''));
        if ($unidade === null) {
            $erros['unidade'] = 'Escolha como você conta este insumo.';
        }

        $liberado = ControleInsumo::liberado($this->db);
        $modo = $e['controla_estoque'] ?? (string) ($antes['controla_estoque'] ?? 1);
        if (!in_array($modo, ['0', '1'], true) || (!$liberado && array_key_exists('controla_estoque', $e))) {
            $erros['controla_estoque'] = 'Escolha uma opção válida de controle.';
        }
        $controla = $liberado ? $modo !== '0' : (int) ($antes['controla_estoque'] ?? 1) === 1;
        if (!$controla && $antes !== null && (int) ($antes['controla_estoque'] ?? 1) === 1
            && (Quantidade::paraMilesimos((string) $antes['estoque_atual']) > 0 || Quantidade::paraMilesimos((string) $antes['estoque_minimo']) > 0)
            && ($e['confirmar_zerar'] ?? '') !== '1') {
            $erros['controla_estoque'] = 'Confirme que o saldo e o mínimo serão zerados.';
        }
        if ($controla && $antes !== null && (int) ($antes['controla_estoque'] ?? 1) === 0
            && trim((string) ($e['estoque_atual'] ?? '')) === '') {
            $erros['estoque_atual'] = 'Informe o saldo atual, mesmo se for zero.';
        }
        $quantidades = [];
        foreach (['estoque_atual' => 'quanto tem agora', 'estoque_minimo' => 'o estoque mínimo'] as $campo => $rotulo) {
            $valor = $controla ? trim((string) ($e[$campo] ?? '')) : '0';
            try {
                $milesimos = Quantidade::paraMilesimos($valor === '' ? '0' : $valor);
                if ($milesimos < 0 || $milesimos > 99_999_999_999_999) {
                    throw new InvalidArgumentException();
                }
                if ($unidade === UnidadeMedida::Unidade && $milesimos % 1000 !== 0) {
                    $erros[$campo] = 'Insumo contado por unidade não aceita casas decimais.';
                }
                $quantidades[$campo] = Quantidade::paraDecimal($milesimos);
            } catch (InvalidArgumentException) {
                $erros[$campo] = 'Digite ' . $rotulo . ' com até 3 casas decimais. Exemplo: 2,5';
                $quantidades[$campo] = '0.000';
            }
        }

        $custoTexto = trim((string) ($e['custo_unitario'] ?? ''));
        $custo = $custoTexto === '' ? null : Numero::custoParaDecimal($custoTexto);
        if ($custoTexto !== '' && $custo === null) {
            $erros['custo_unitario'] = 'Digite o custo em reais. Exemplo: 1,50';
        }

        return [[
            'nome' => $nome,
            'unidade' => $unidade?->value ?? '',
            'estoque_atual' => $quantidades['estoque_atual'],
            'estoque_minimo' => $quantidades['estoque_minimo'],
            'custo_unitario' => $custo,
            'ativo' => $liberado ? (int) ($antes['ativo'] ?? 1) : (($e['ativo'] ?? '') === '1' ? 1 : 0),
            'controla_estoque' => $controla ? 1 : 0,
        ], $erros];
    }

    public static function texto(mixed $valor): string
    {
        return is_string($valor) ? trim((string) preg_replace('/\s+/u', ' ', $valor)) : '';
    }

    /** @param list<string> $nomes */
    public static function lista(array $nomes): string
    {
        $mostrar = array_slice($nomes, 0, 3);
        $resto = count($nomes) - count($mostrar);
        return implode(', ', $mostrar) . ($resto > 0 ? ' e mais ' . $resto : '');
    }

    /** SELECT ... FOR UPDATE no MySQL; o SQLite (testes locais) trava o banco inteiro na transacao. */
    public static function paraAtualizar(PDO $db): string
    {
        return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }
}
