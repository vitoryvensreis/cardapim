<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Repositories\PlanoRepository;
use Cardapim\Repositories\Plataforma\PromocaoRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Numero;
use DateTimeImmutable;
use PDO;

/**
 * Promocoes das assinaturas (/painel/promocoes): cupons que o restaurante usa no cadastro (/cadastro?promo=CODIGO).
 * Beneficios (podem ser combinados):
 * - Dias gratis: substituem os dias gratis padrao (Integracoes > Asaas). A 1a fatura vence no fim do periodo.
 * - Desconto em % (ate 90%) ou em R$ nas N primeiras faturas (1 a 24). A assinatura no Asaas fica com o valor
 *   cheio e o sistema ajusta o valor de cada uma das N primeiras faturas quando o Asaas as cria
 *   (AssinaturaCobranca). Nenhuma fatura fica abaixo de R$ 5,00 (minimo do Asaas).
 * Quem usa o cupom guarda uma copia do beneficio na assinatura: editar a promocao vale so para os proximos cadastros.
 * Cada empresa usa no maximo um cupom: o CNPJ ja e unico em restaurantes.
 */
final class PromocaoService
{
    public const DESCONTO_MINIMO_FATURA = '5.00';
    public const PERCENTUAL_MAXIMO = 90;
    public const FATURAS_MAXIMO = 24;
    public const DIAS_MAXIMO = 365;

    private readonly PromocaoRepository $promocoes;

    public function __construct(private readonly PDO $db, private readonly ?UsuarioLogado $autor = null, private readonly ?DateTimeImmutable $hoje = null)
    {
        $this->promocoes = new PromocaoRepository($db);
    }

    /* ---------- Regras puras (testadas em tests/unit/promocoes.php) ---------- */

    /** " natal 2026! " -> "NATAL2026" (so letras sem acento e numeros). */
    public static function normalizarCodigo(string $texto): string
    {
        return substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($texto)) ?? '', 0, 30);
    }

    /** Codigo sugerido a partir do nome ("Natal 2026" -> "NATAL2026"), sem acentos. */
    public static function sugerirCodigo(string $nome): string
    {
        $semAcento = strtr($nome, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c',
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'É' => 'E', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'Ç' => 'C']);
        return self::normalizarCodigo($semAcento);
    }

    /**
     * Valor da fatura com o desconto da promocao. Nunca abaixo de R$ 5,00 (minimo do Asaas) nem acima do valor cheio.
     * Trabalha em centavos para nao perder precisao.
     */
    public static function valorComDesconto(string $valor, string $tipo, string $desconto): string
    {
        $cheio = Numero::centavos($valor);
        $minimo = Numero::centavos(self::DESCONTO_MINIMO_FATURA);
        $novo = match ($tipo) {
            'percentual' => $cheio - (int) round($cheio * min((float) $desconto, self::PERCENTUAL_MAXIMO) / 100),
            'valor' => $cheio - Numero::centavos($desconto),
            default => $cheio,
        };
        $novo = min($cheio, max($novo, $minimo));
        return sprintf('%d.%02d', intdiv($novo, 100), $novo % 100);
    }

    /** Beneficio em uma frase: "7 dias grátis + 50% de desconto nas 3 primeiras cobranças". @param array<string,mixed> $p */
    public static function beneficio(array $p): string
    {
        $partes = [];
        $dias = (int) $p['dias_gratis'];
        if ($dias > 0) {
            $partes[] = $dias === 1 ? '1 dia grátis' : $dias . ' dias grátis';
        }
        $tipo = (string) ($p['desconto_tipo'] ?? 'nenhum');
        if ($tipo !== 'nenhum') {
            $n = (int) $p['desconto_faturas'];
            $quanto = $tipo === 'percentual'
                ? rtrim(rtrim(number_format((float) $p['desconto_valor'], 2, ',', ''), '0'), ',') . '% de desconto'
                : Numero::reais((string) $p['desconto_valor']) . ' de desconto';
            $partes[] = $quanto . ($n === 1 ? ' na 1ª cobrança' : ' nas ' . $n . ' primeiras cobranças');
        }
        return implode(' + ', $partes);
    }

    /**
     * Situacao para mostrar na lista (calculada, nao gravada).
     * @param array<string,mixed> $p
     * @return array{chave:string, rotulo:string}
     */
    public static function situacao(array $p, string $hoje): array
    {
        if ((int) $p['ativo'] !== 1) {
            return ['chave' => 'pausada', 'rotulo' => 'Pausada'];
        }
        if ($p['valida_ate'] !== null && (string) $p['valida_ate'] < $hoje) {
            return ['chave' => 'expirada', 'rotulo' => 'Expirada'];
        }
        if ($p['limite_usos'] !== null && (int) $p['usos'] >= (int) $p['limite_usos']) {
            return ['chave' => 'esgotada', 'rotulo' => 'Esgotada'];
        }
        return ['chave' => 'ativa', 'rotulo' => $p['valida_ate'] !== null ? 'Ativa até ' . date('d/m/Y', (int) strtotime((string) $p['valida_ate'])) : 'Ativa'];
    }

    /* ---------- Cupom no cadastro ---------- */

    /**
     * Confere se o cupom vale para o plano escolhido. Mensagens prontas para o restaurante.
     * @param array<string,mixed>|null $plano null = plano ainda nao escolhido (so confere o cupom)
     * @return array{ok:bool, promocao?:array<string,mixed>, erro?:string}
     */
    public function validarCupom(string $codigo, ?array $plano): array
    {
        $codigo = self::normalizarCodigo($codigo);
        $p = $codigo !== '' ? $this->promocoes->buscarPorCodigo($codigo) : null;
        return $p === null ? ['ok' => false, 'erro' => 'Cupom inválido ou expirado. Confira o código ou continue sem cupom.'] : $this->conferir($p, $plano);
    }

    /**
     * Mesma conferencia com a promocao travada (FOR UPDATE), dentro da transacao do cadastro, e ja conta o uso.
     * O limite de usos nao estoura com dois cadastros ao mesmo tempo.
     * @param array<string,mixed> $plano
     * @return array{ok:bool, promocao?:array<string,mixed>, erro?:string}
     */
    public function reservarUso(int $idPromocao, array $plano): array
    {
        $p = $this->promocoes->buscar($idPromocao, true);
        if ($p === null) {
            return ['ok' => false, 'erro' => 'Cupom inválido ou expirado. Confira o código ou continue sem cupom.'];
        }
        $r = $this->conferir($p, $plano);
        if ($r['ok']) {
            $this->promocoes->somarUso($idPromocao);
        }
        return $r;
    }

    /**
     * @param array<string,mixed> $p
     * @param array<string,mixed>|null $plano
     * @return array{ok:bool, promocao?:array<string,mixed>, erro?:string}
     */
    private function conferir(array $p, ?array $plano): array
    {
        $situacao = self::situacao($p, $this->hoje()->format('Y-m-d'))['chave'];
        if ($situacao !== 'ativa') {
            return ['ok' => false, 'erro' => $situacao === 'esgotada'
                ? 'Este cupom já foi usado o máximo de vezes. Continue sem cupom ou peça outro.'
                : 'Cupom inválido ou expirado. Confira o código ou continue sem cupom.'];
        }
        $planos = $this->promocoes->planos((int) $p['id']);
        $p['planos'] = $planos;
        if ($plano !== null) {
            if ((float) $plano['valor'] <= 0) {
                return ['ok' => false, 'erro' => 'Este plano já é grátis, então não precisa de cupom.'];
            }
            if ($planos !== [] && !in_array((int) $plano['id'], $planos, true)) {
                return ['ok' => false, 'erro' => 'Este cupom não vale para o plano escolhido. Ele vale para: ' . $this->nomesPlanos($planos) . '.'];
            }
        }
        return ['ok' => true, 'promocao' => $p];
    }

    /* ---------- Painel ---------- */

    /** @param array<string,mixed> $d dados do formulario */
    public function salvar(?int $id, array $d): Resultado
    {
        $atual = $id !== null ? $this->promocoes->buscar($id) : null;
        if ($id !== null && $atual === null) {
            return Resultado::falha('Promoção não encontrada.');
        }
        $t = static fn (string $c): string => trim(is_string($d[$c] ?? null) ? $d[$c] : '');
        $erros = [];

        $nome = $t('nome');
        if (mb_strlen($nome) < 2 || mb_strlen($nome) > 80) {
            $erros['nome'] = 'Dê um nome de 2 a 80 letras (ex.: Natal 2026).';
        }
        $codigo = self::normalizarCodigo($t('codigo') !== '' ? $t('codigo') : self::sugerirCodigo($nome));
        if (strlen($codigo) < 3) {
            $erros['codigo'] = 'O código precisa de 3 a 30 letras ou números, sem espaço (ex.: NATAL2026).';
        } elseif ($this->promocoes->codigoEmUso($codigo, $id)) {
            $erros['codigo'] = 'Já existe uma promoção com este código. Escolha outro.';
        }

        $diasTexto = $t('dias_gratis') === 'outro' ? $t('dias_outro') : $t('dias_gratis');
        $dias = $diasTexto === '' ? 0 : filter_var($diasTexto, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::DIAS_MAXIMO]]);
        if ($dias === false) {
            $erros['dias_gratis'] = 'Digite de 0 a ' . self::DIAS_MAXIMO . ' dias.';
            $dias = 0;
        }

        $tipo = $t('desconto_tipo') ?: 'nenhum';
        $desconto = '0.00';
        $faturas = 0;
        if (!in_array($tipo, ['nenhum', 'percentual', 'valor'], true)) {
            $tipo = 'nenhum';
        }
        if ($tipo !== 'nenhum') {
            $valor = $tipo === 'percentual'
                ? Numero::dinheiroParaDecimal($t('desconto_percentual'))
                : Numero::dinheiroParaDecimal($t('desconto_reais'));
            if ($tipo === 'percentual' && ($valor === null || (float) $valor <= 0 || (float) $valor > self::PERCENTUAL_MAXIMO)) {
                $erros['desconto_percentual'] = 'Digite um desconto de 1% a ' . self::PERCENTUAL_MAXIMO . '%.';
            } elseif ($tipo === 'valor' && ($valor === null || (float) $valor <= 0)) {
                $erros['desconto_reais'] = 'Digite o valor do desconto, como 30,00.';
            } else {
                $desconto = (string) $valor;
            }
            $f = filter_var($t('desconto_faturas'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::FATURAS_MAXIMO]]);
            if ($f === false) {
                $erros['desconto_faturas'] = 'Diga em quantas cobranças vale o desconto (de 1 a ' . self::FATURAS_MAXIMO . ').';
            } else {
                $faturas = $f;
            }
        }
        if ($dias === 0 && $tipo === 'nenhum' && !isset($erros['dias_gratis'])) {
            $erros['dias_gratis'] = 'Escolha pelo menos um benefício: dias grátis ou desconto.';
        }

        $planosPagos = array_filter((new PlanoRepository($this->db))->listarTodos(), static fn (array $p): bool => (float) $p['valor'] > 0);
        $idsPagos = array_map(static fn (array $p): int => (int) $p['id'], $planosPagos);
        $planos = [];
        if ($t('planos_modo') === 'escolher') {
            $marcados = is_array($d['planos'] ?? null) ? $d['planos'] : [];
            $planos = array_values(array_unique(array_filter(array_map('intval', $marcados), static fn (int $p): bool => in_array($p, $idsPagos, true))));
            if ($planos === []) {
                $erros['planos'] = 'Marque pelo menos um plano ou escolha "Todos os planos pagos".';
            }
        }
        // Desconto fixo nao pode deixar a cobranca de nenhum plano abaixo do minimo do Asaas.
        if ($tipo === 'valor' && !isset($erros['desconto_reais'])) {
            foreach ($planosPagos as $p) {
                if (($planos === [] || in_array((int) $p['id'], $planos, true))
                    && Numero::centavos((string) $p['valor']) - Numero::centavos($desconto) < Numero::centavos(self::DESCONTO_MINIMO_FATURA)) {
                    $erros['desconto_reais'] = 'Esse desconto deixaria a cobrança do plano ' . $p['nome'] . ' ' . mb_strtolower(PlanoService::PERIODOS[$p['periodo']][0] ?? '') . ' (' . Numero::reais((string) $p['valor'])
                        . ') abaixo de R$ 5,00, o mínimo do Asaas. Diminua o desconto ou escolha os planos.';
                    break;
                }
            }
        }

        $validaAte = $t('valida_ate');
        if ($validaAte === '') {
            $validaAte = null;
        } elseif (($data = DateTimeImmutable::createFromFormat('!Y-m-d', $validaAte)) === false || $data->format('Y-m-d') !== $validaAte) {
            $erros['valida_ate'] = 'Escolha uma data válida ou deixe em branco.';
            $validaAte = null;
        } elseif ($validaAte < $this->hoje()->format('Y-m-d') && $validaAte !== ($atual['valida_ate'] ?? null)) {
            $erros['valida_ate'] = 'A data de fim não pode ser no passado.';
        }
        $limiteTexto = $t('limite_usos');
        $limite = null;
        if ($limiteTexto !== '') {
            $limite = filter_var($limiteTexto, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
            if ($limite === false) {
                $erros['limite_usos'] = 'Digite quantos restaurantes podem usar (1 ou mais) ou deixe em branco.';
                $limite = null;
            }
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }

        $dados = [
            'nome' => $nome,
            'codigo' => $codigo,
            'dias_gratis' => $dias,
            'desconto_tipo' => $tipo,
            'desconto_valor' => $desconto,
            'desconto_faturas' => $faturas,
            'valida_ate' => $validaAte,
            'limite_usos' => $limite,
            'ativo' => !empty($d['ativo']) ? 1 : 0,
        ];
        $resumo = sprintf('%s (%s): %s · %s · %s%s', $nome, $codigo, self::beneficio($dados),
            $planos === [] ? 'todos os planos pagos' : 'planos: ' . $this->nomesPlanos($planos),
            $limite === null ? 'sem limite de usos' : 'até ' . $limite . ' usos',
            $validaAte === null ? '' : ' · até ' . date('d/m/Y', (int) strtotime($validaAte)));
        if ($atual === null) {
            $id = $this->promocoes->criar($dados, $planos, (int) $this->autor?->id);
            $this->registrar('Promoção criada', $resumo);
            return Resultado::sucesso('Promoção criada. Copie o link e envie para os restaurantes.', $id);
        }
        $this->promocoes->atualizar($id, $dados, $planos);
        $this->registrar('Promoção alterada', $resumo);
        return Resultado::sucesso((int) $atual['usos'] > 0
            ? 'Promoção salva. Vale para os próximos cadastros; quem já usou mantém o que foi combinado.'
            : 'Promoção salva.', $id);
    }

    public function alternar(int $id): Resultado
    {
        $p = $this->promocoes->buscar($id);
        if ($p === null) {
            return Resultado::falha('Promoção não encontrada.');
        }
        $ativo = (int) $p['ativo'] !== 1;
        $this->promocoes->mudarAtivo($id, $ativo);
        $this->registrar($ativo ? 'Promoção retomada' : 'Promoção pausada', $p['nome'] . ' (' . $p['codigo'] . ')');
        return Resultado::sucesso($ativo ? 'Promoção retomada: o cupom volta a valer.' : 'Promoção pausada: o cupom deixa de valer para novos cadastros.');
    }

    public function excluir(int $id): Resultado
    {
        $p = $this->promocoes->buscar($id);
        if ($p === null) {
            return Resultado::falha('Promoção não encontrada.');
        }
        if ($this->promocoes->foiUsada($id)) {
            return Resultado::falha('Esta promoção já foi usada e fica no histórico. Pause para o cupom deixar de valer.');
        }
        $this->promocoes->excluir($id);
        $this->registrar('Promoção excluída', $p['nome'] . ' (' . $p['codigo'] . ')');
        return Resultado::sucesso('Promoção excluída.');
    }

    /** @param list<int> $ids */
    private function nomesPlanos(array $ids): string
    {
        $nomes = [];
        $planos = new PlanoRepository($this->db);
        foreach ($ids as $id) {
            $p = $planos->buscar($id);
            if ($p !== null) {
                $nomes[] = $p['nome'] . ' ' . mb_strtolower(PlanoService::PERIODOS[$p['periodo']][0] ?? '');
            }
        }
        return implode(', ', $nomes);
    }

    private function registrar(string $titulo, string $descricao): void
    {
        if ($this->autor !== null) {
            Auditoria::registrar($this->autor, $titulo, $descricao);
        }
    }

    private function hoje(): DateTimeImmutable
    {
        return $this->hoje ?? new DateTimeImmutable('today');
    }
}
