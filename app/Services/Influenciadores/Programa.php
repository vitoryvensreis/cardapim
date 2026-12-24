<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Core\AssetUrl;
use Cardapim\Core\Config;
use Cardapim\Core\Response;
use Cardapim\Modules\Integracoes\AsaasApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Configuracoes;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\AssinaturaCobranca;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Numero;
use PDO;

/**
 * Programa de influenciadores: regras gerais (adm), participacao de cada restaurante, simulacao e a trava do cupom.
 * Quem libera e o adm: para todos ou um por um. Fatura vencida alem da tolerancia para so o programa, nada mais.
 */
final class Programa
{
    private const CHAVE = 'influenciadores';
    private const CHAVE_TARIFAS = 'influenciadores_tarifas';
    public const PADRAO = ['ligado' => true, 'todas' => true, 'taxa' => '0.00', 'saque_minimo' => '50.00', 'vencimento_dia' => 10, 'tolerancia_dias' => 3,
        'desconto_max' => '50.00', 'comissao_max' => '50.00'];
    public const FORMAS = ['pix' => 'Pix', 'boleto' => 'Boleto'];
    public const INDISPONIVEL = 'Este cupom não está disponível no momento.';

    /** @var array<string,mixed>|null */
    private ?array $config = null;

    public function __construct(private readonly PDO $db, private readonly AsaasApi $asaas = new AsaasApi())
    {
    }

    /* ---------- Endereco do site dos parceiros ---------- */

    /** Endereco proprio (PARCEIROS_URL no .env). Sem ele, o site abre em /parceiros no endereco principal. */
    private static function urlPropria(): ?string
    {
        $url = rtrim(Config::get('PARCEIROS_URL'), '/');
        return preg_match('~\Ahttps?://[a-z0-9.-]+(:\d+)?\z~', $url) === 1 ? $url : null;
    }

    public static function noEnderecoProprio(): bool
    {
        $url = self::urlPropria();
        $host = strtolower((string) preg_replace('/:\d+\z/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $url !== null && $host !== '' && $host === strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /** Prefixo dos caminhos nesta requisicao: '' no endereco proprio, '/parceiros' no principal. */
    public static function base(): string
    {
        return self::noEnderecoProprio() ? '' : '/parceiros';
    }

    /** Com endereco proprio configurado, /parceiros/... no endereco principal leva para la. */
    public static function desvio(string $caminho): ?Response
    {
        if (preg_match('~\A/parceiros(/.*)?\z~', $caminho, $m) !== 1 || self::urlPropria() === null || self::noEnderecoProprio()) {
            return null;
        }
        return self::externo(self::url($m[1] ?? '/'));
    }

    /** Destino montado com a configuracao (nunca com dados da requisicao fora do caminho ja conferido). */
    public static function externo(string $url): Response
    {
        return new Response('', 302, ['Location' => preg_replace('/[^\x21-\x7E]/', '', $url), 'Cache-Control' => 'no-store']);
    }

    public static function url(string $caminho = ''): string
    {
        return (self::urlPropria() ?? AssetUrl::base() . '/parceiros') . $caminho;
    }

    /** Link do cardapio que ja aplica o cupom. */
    public static function linkCupom(string $slug, string $codigo): string
    {
        return AssetUrl::base() . '/' . rawurlencode($slug) . '?cupom=' . rawurlencode($codigo);
    }

    /* ---------- Regras gerais (adm) ---------- */

    /** @return array<string,mixed> */
    public function config(): array
    {
        return $this->config ??= [...self::PADRAO, ...array_intersect_key($this->ler(self::CHAVE), self::PADRAO)];
    }

    /** @param array<string,mixed> $d */
    public function salvarConfig(array $d, UsuarioLogado $autor): Resultado
    {
        $erros = [];
        $pct = static function (string $k, float $max) use ($d, &$erros): string {
            $v = self::percentual($d[$k] ?? '');
            if ($v === null || (float) $v > $max) {
                $erros[$k] = 'Digite de 0 a ' . (int) $max . '%.';
            }
            return $v ?? '0.00';
        };
        $int = static function (string $k, int $min, int $max) use ($d, &$erros): int {
            $v = trim((string) (is_scalar($d[$k] ?? null) ? $d[$k] : ''));
            if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) {
                $erros[$k] = "Digite de $min a $max.";
            }
            return (int) $v;
        };
        $minimo = Numero::dinheiroParaDecimal(is_string($d['saque_minimo'] ?? null) ? $d['saque_minimo'] : '');
        if ($minimo === null || Numero::centavos($minimo) < 100) {
            $erros['saque_minimo'] = 'Digite um valor a partir de R$ 1,00.';
        }
        $novo = [
            'ligado' => ($d['ligado'] ?? '') === '1', 'todas' => ($d['todas'] ?? '') === '1',
            'taxa' => $pct('taxa', 30), 'saque_minimo' => $minimo, 'vencimento_dia' => $int('vencimento_dia', 5, 28), 'tolerancia_dias' => $int('tolerancia_dias', 0, 30),
            'desconto_max' => $pct('desconto_max', 100), 'comissao_max' => $pct('comissao_max', 100),
        ];
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        $antes = $this->config();
        $this->gravar(self::CHAVE, $novo, 'Programa de influenciadores: regras gerais.');
        $this->config = null;
        Auditoria::registrar($autor, 'Influenciadores: regras alteradas', Auditoria::diferencas($antes, $novo, ['ligado' => 'Programa ligado', 'todas' => 'Liberado para todos',
            'taxa' => 'Taxa', 'saque_minimo' => 'Saque mínimo', 'vencimento_dia' => 'Vencimento', 'tolerancia_dias' => 'Tolerância', 'desconto_max' => 'Desconto máximo', 'comissao_max' => 'Comissão máxima']));
        return Resultado::sucesso('Regras salvas.');
    }

    /* ---------- Participacao do restaurante ---------- */

    /** @return array<string,mixed> linha do programa (com os valores padrao quando ainda nao existe) */
    public function programa(int $idRestaurante): array
    {
        $q = $this->db->prepare('SELECT * FROM influenciador_programas WHERE id_restaurante = ?');
        $q->execute([$idRestaurante]);
        $p = $q->fetch(PDO::FETCH_ASSOC) ?: ['id_restaurante' => $idRestaurante, 'liberacao' => 'padrao', 'ativo' => 0, 'desconto_tipo' => 'percentual', 'desconto_valor' => '10.00',
            'comissao_tipo' => 'percentual', 'comissao_valor' => '5.00', 'pedido_minimo' => '0.00', 'limite_usos' => null, 'um_por_cliente' => 0, 'teto_mensal' => null,
            'vale_online' => 1, 'vale_loja' => 1, 'forma_cobranca' => 'pix', 'termos_em' => null, 'termos_por' => null, 'termos_dados' => null];
        $p['liberado'] = $this->liberado((string) $p['liberacao']);
        $p['fatura_atrasada'] = $this->faturaAtrasada($idRestaurante);
        $p['funcionando'] = $p['liberado'] && (int) $p['ativo'] === 1 && $p['fatura_atrasada'] === null;
        return $p;
    }

    public function liberado(string $liberacao): bool
    {
        $c = $this->config();
        return $c['ligado'] === true && $liberacao !== 'bloqueado' && ($liberacao === 'liberado' || $c['todas'] === true);
    }

    /** Fatura em aberto alem da tolerancia, ou paga e depois estornada: para o programa ate acertar. @return array<string,mixed>|null */
    private function faturaAtrasada(int $idRestaurante): ?array
    {
        $q = $this->db->prepare("SELECT id, status, competencia, total, vencimento, link FROM influenciador_faturas
            WHERE id_restaurante = ? AND (status = 'estornada' OR (status = 'pendente' AND vencimento < ?)) ORDER BY status = 'estornada' DESC, vencimento LIMIT 1");
        $q->execute([$idRestaurante, date('Y-m-d', strtotime('-' . (int) $this->config()['tolerancia_dias'] . ' days'))]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Liga o programa (com aceite da simulacao) ou salva a oferta. @param array<string,mixed> $d */
    public function salvar(int $idRestaurante, array $d, UsuarioLogado $autor): Resultado
    {
        $p = $this->programa($idRestaurante);
        if (!$p['liberado']) {
            return Resultado::falha('O programa não está liberado para este restaurante.');
        }
        [$v, $erros] = $this->validarOferta($d);
        $forma = isset(self::FORMAS[$d['forma_cobranca'] ?? '']) ? (string) $d['forma_cobranca'] : null;
        if ($forma === null) {
            $erros['forma_cobranca'] = 'Escolha Pix ou boleto.';
        }
        $ativando = (int) $p['ativo'] !== 1;
        if ($ativando && ($d['termos'] ?? '') !== '1') {
            $erros['termos'] = 'Leia e aceite os termos para ligar o programa.';
        }
        if ($ativando) {
            $q = $this->db->prepare('SELECT cnpj FROM restaurantes WHERE id = ?');
            $q->execute([$idRestaurante]);
            if ((string) $q->fetchColumn() === '') {
                $erros['forma_cobranca'] = 'Cadastre o CNPJ do restaurante no Perfil. Ele é exigido para gerar a fatura.';
            }
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        $v['forma_cobranca'] = $forma;
        $v['ativo'] = 1;
        if ($ativando) {
            $v['termos_em'] = date('Y-m-d H:i:s');
            $v['termos_por'] = $autor->id;
            // O que estava na tela no aceite: a conta da simulacao feita de novo aqui, nunca a do navegador.
            $v['termos_dados'] = json_encode(['simulacao' => $this->simular($d, $v, (string) $forma), 'taxa' => $this->config()['taxa'],
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $this->gravarPrograma($idRestaurante, $v);
        Auditoria::registrar($autor, $ativando ? 'Influenciadores: programa ligado' : 'Influenciadores: oferta alterada', self::resumoOferta($v) . '. Fatura por ' . self::FORMAS[$forma] . '.');
        return Resultado::sucesso($ativando ? 'Programa ligado! Seu restaurante já aparece para os influenciadores.' : 'Oferta salva. Vale para as próximas parcerias.');
    }

    public function desligar(int $idRestaurante, UsuarioLogado $autor): Resultado
    {
        $this->db->prepare('UPDATE influenciador_programas SET ativo = 0 WHERE id_restaurante = ?')->execute([$idRestaurante]);
        Auditoria::registrar($autor, 'Influenciadores: programa desligado', 'Cupons dos influenciadores pararam de valer.');
        return Resultado::sucesso('Programa desligado. Os cupons dos influenciadores pararam de valer. Comissões já geradas continuam na próxima fatura.');
    }

    /** Adm: segue a regra geral, libera ou bloqueia este restaurante. */
    public function mudarLiberacao(int $idRestaurante, string $liberacao, UsuarioLogado $autor): Resultado
    {
        if (!in_array($liberacao, ['padrao', 'liberado', 'bloqueado'], true)) {
            return Resultado::falha('Escolha uma opção.');
        }
        $this->gravarPrograma($idRestaurante, ['liberacao' => $liberacao]);
        $texto = ['padrao' => 'segue a regra geral', 'liberado' => 'liberado', 'bloqueado' => 'bloqueado'][$liberacao];
        Auditoria::registrar($autor, 'Influenciadores: liberação alterada', 'Restaurante #' . $idRestaurante . ': ' . $texto . '.');
        return Resultado::sucesso('Restaurante: ' . $texto . '.');
    }

    /** @param array<string,mixed> $v colunas ja validadas */
    private function gravarPrograma(int $idRestaurante, array $v): void
    {
        $colunas = array_keys($v);
        $this->db->prepare('INSERT INTO influenciador_programas (id_restaurante, ' . implode(', ', $colunas) . ') VALUES (?' . str_repeat(', ?', count($v)) . ')
            ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", $colunas)))
            ->execute([$idRestaurante, ...array_values($v)]);
    }

    /** Restaurantes que o influenciador pode pedir. @return list<array<string,mixed>> */
    public function participantes(): array
    {
        $c = $this->config();
        if ($c['ligado'] !== true) {
            return [];
        }
        $lista = $this->db->query("SELECT p.*, r.nome, r.slug, r.logo_path, r.cidade, r.estado, r.bairro FROM influenciador_programas p JOIN restaurantes r ON r.id = p.id_restaurante
            WHERE p.ativo = 1 AND p.liberacao <> 'bloqueado' AND r.status_rest = 'ativo' ORDER BY r.nome LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($lista, fn (array $p): bool => $this->liberado((string) $p['liberacao']) && $this->faturaAtrasada((int) $p['id_restaurante']) === null));
    }

    /* ---------- Oferta: desconto, comissao e limites ---------- */

    /** @param array<string,mixed> $d @return array{0:array<string,mixed>,1:array<string,string>} */
    public function validarOferta(array $d): array
    {
        $c = $this->config();
        $t = static fn (string $k): string => is_string($d[$k] ?? null) ? trim($d[$k]) : '';
        $erros = [];
        $v = [];
        foreach (['desconto' => ['desconto_max', 'desconto'], 'comissao' => ['comissao_max', 'comissão']] as $k => [$max, $nome]) {
            $tipo = $t($k . '_tipo') === 'fixo' ? 'fixo' : 'percentual';
            $valor = $tipo === 'fixo' ? Numero::dinheiroParaDecimal($t($k . '_valor')) : self::percentual($t($k . '_valor'));
            if ($valor === null || Numero::centavos($valor) <= 0) {
                $erros[$k . '_valor'] = 'Digite o valor (ex.: ' . ($tipo === 'fixo' ? '5,00' : '10') . ').';
            } elseif ($tipo === 'percentual' && (float) $valor > (float) $c[$max]) {
                $erros[$k . '_valor'] = 'O máximo é ' . Desconto::rotulo('percentual', (string) $c[$max]) . ' de ' . $nome . '.';
            } elseif ($tipo === 'fixo' && Numero::centavos($valor) > 100000) {
                $erros[$k . '_valor'] = 'O máximo é R$ 1.000,00.';
            }
            $v[$k . '_tipo'] = $tipo;
            $v[$k . '_valor'] = $valor ?? '0.00';
        }
        foreach (['pedido_minimo' => '0.00', 'teto_mensal' => null] as $k => $vazio) {
            $valor = $t($k) === '' ? $vazio : Numero::dinheiroParaDecimal($t($k));
            if ($t($k) !== '' && $valor === null) {
                $erros[$k] = 'Digite um valor em reais ou deixe em branco.';
            }
            $v[$k] = $k === 'teto_mensal' && $valor !== null && Numero::centavos($valor) === 0 ? null : $valor;
        }
        $v['limite_usos'] = null;
        if ($t('limite_usos') !== '') {
            if (!ctype_digit($t('limite_usos')) || (int) $t('limite_usos') < 1 || (int) $t('limite_usos') > 100000) {
                $erros['limite_usos'] = 'Digite de 1 a 100.000 ou deixe em branco.';
            }
            $v['limite_usos'] = (int) $t('limite_usos');
        }
        foreach (['um_por_cliente', 'vale_online', 'vale_loja'] as $k) {
            $v[$k] = $t($k) === '1' ? 1 : 0;
        }
        if ($v['vale_online'] + $v['vale_loja'] === 0) {
            $erros['vale_online'] = 'Escolha onde o cupom vale: no link, na loja ou nos dois.';
        }
        // Desconto fixo maior que o pedido zeraria a venda: exige um pedido minimo que cubra o desconto.
        if ($v['desconto_tipo'] === 'fixo' && $erros === [] && Numero::centavos((string) $v['pedido_minimo']) <= Numero::centavos((string) $v['desconto_valor'])) {
            $erros['pedido_minimo'] = 'Com desconto em reais, o pedido mínimo precisa ser maior que o desconto.';
        }
        return [$v, $erros];
    }

    /** "10% para o cliente, 5% de comissao, pedidos a partir de..." @param array<string,mixed> $o */
    public static function resumoOferta(array $o): string
    {
        $partes = [Desconto::rotulo((string) $o['desconto_tipo'], (string) $o['desconto_valor']) . ' de desconto', Desconto::rotulo((string) $o['comissao_tipo'], (string) $o['comissao_valor']) . ' de comissão'];
        if (Numero::centavos((string) $o['pedido_minimo']) > 0) {
            $partes[] = 'pedidos a partir de ' . Numero::reais((string) $o['pedido_minimo']);
        }
        if ($o['limite_usos'] !== null) {
            $partes[] = 'até ' . (int) $o['limite_usos'] . ' usos';
        }
        if ((int) $o['um_por_cliente'] === 1) {
            $partes[] = '1 uso por cliente';
        }
        if ($o['teto_mensal'] !== null) {
            $partes[] = 'até ' . Numero::reais((string) $o['teto_mensal']) . ' de comissão por mês';
        }
        $partes[] = (int) $o['vale_online'] === 1 ? ((int) $o['vale_loja'] === 1 ? 'vale no link e na loja' : 'vale só no link') : 'vale só na loja';
        return implode(', ', $partes);
    }

    /**
     * Valor de cada campo do formulario de oferta: o que foi enviado (com erro) ou o que esta salvo.
     * @param array<string,mixed> $salvo @param array<string,mixed> $enviado @return callable(string):string
     */
    public static function valores(array $salvo, array $enviado): callable
    {
        return static function (string $k) use ($salvo, $enviado): string {
            if ($enviado !== []) {
                return is_string($enviado[$k] ?? null) ? mb_substr($enviado[$k], 0, 100) : '';
            }
            $x = (string) ($salvo[$k] ?? '');
            return match (true) {
                in_array($k, ['desconto_valor', 'comissao_valor'], true) => ($salvo[str_replace('_valor', '_tipo', $k)] ?? '') === 'fixo' ? Numero::dinheiroCampo($x) : rtrim(rtrim(str_replace('.', ',', $x), '0'), ','),
                in_array($k, ['pedido_minimo', 'teto_mensal'], true) => Numero::centavos($x) > 0 ? Numero::dinheiroCampo($x) : '',
                default => $x,
            };
        };
    }

    private static function percentual(mixed $texto): ?string
    {
        $t = str_replace(',', '.', str_replace(['%', ' '], '', is_scalar($texto) ? (string) $texto : ''));
        return preg_match('/\A\d{1,3}(\.\d{1,2})?\z/', $t) === 1 && (float) $t <= 100 ? number_format((float) $t, 2, '.', '') : null;
    }

    /* ---------- Simulacao e tarifa do Asaas ---------- */

    /**
     * Conta do mes para mostrar antes de ligar. @param array<string,mixed> $d ticket e vendas digitados @param array<string,mixed> $oferta
     * @return array<string,int|null> centavos
     */
    public function simular(array $d, array $oferta, string $forma): array
    {
        $ticket = Numero::centavos(Numero::dinheiroParaDecimal(is_string($d['sim_ticket'] ?? null) ? $d['sim_ticket'] : '') ?? '60.00');
        $vendas = max(0, min(10000, (int) (is_scalar($d['sim_vendas'] ?? null) ? $d['sim_vendas'] : 50)));
        $desconto = Desconto::calcular((string) $oferta['desconto_tipo'], (string) $oferta['desconto_valor'], $ticket);
        $comissao = Desconto::calcular((string) $oferta['comissao_tipo'], (string) $oferta['comissao_valor'], $ticket - $desconto) * $vendas;
        if ($oferta['teto_mensal'] !== null) {
            $comissao = min($comissao, Numero::centavos((string) $oferta['teto_mensal']));
        }
        $taxa = Desconto::calcular('percentual', (string) $this->config()['taxa'], ($ticket - $desconto) * $vendas);
        return ['ticket' => $ticket, 'vendas' => $vendas, 'vendido' => $ticket * $vendas, 'desconto' => $desconto * $vendas, 'comissao' => $comissao, 'taxa' => $taxa,
            'tarifa' => $this->tarifa($forma, $comissao + $taxa)];
    }

    /** Tarifa que o Asaas cobra da plataforma por cobranca, em centavos. null = ainda nao consultada. */
    public function tarifa(string $forma, int $centavos): ?int
    {
        $t = $this->tarifas()[$forma] ?? null;
        if (!is_array($t)) {
            return null;
        }
        $valor = (int) $t['fixo'] + (int) round($centavos * (float) $t['percentual'] / 100);
        return max((int) $t['minimo'], $t['maximo'] === null ? $valor : min($valor, (int) $t['maximo']));
    }

    /** Tarifas da conta Asaas da plataforma, consultadas no maximo a cada 12 horas. @return array<string,mixed> */
    public function tarifas(): array
    {
        $guardado = $this->ler(self::CHAVE_TARIFAS);
        if ((int) ($guardado['quando'] ?? 0) > time() - 43200) {
            return $guardado;
        }
        $conta = (new AssinaturaCobranca($this->db))->conta();
        if ($conta === null) {
            return $guardado;
        }
        try {
            $novo = [...$this->asaas->tarifas($conta['chave'], $conta['ambiente']), 'quando' => time()];
        } catch (IntegracaoErro $erro) {
            error_log('[Cardapim] Tarifas do Asaas nao consultadas: ' . $erro->getMessage());
            // Mantem a ultima conhecida e tenta de novo em 10 minutos (nao consulta a cada tela aberta).
            $novo = [...$guardado, 'quando' => time() - 43200 + 600];
        }
        $this->gravar(self::CHAVE_TARIFAS, $novo, 'Tarifas do Asaas usadas na fatura dos influenciadores.');
        return $novo;
    }

    /** Cartao do menu do gerente. null = programa nao liberado. @return array{ativo:bool, pedidos:int, alerta:?string}|null */
    public static function destaque(PDO $db, int $idRestaurante): ?array
    {
        if (!Esquema::tem($db, 'influenciadores')) {
            return null;
        }
        $p = (new self($db))->programa($idRestaurante);
        if (!$p['liberado']) {
            return null;
        }
        $ativo = (int) $p['ativo'] === 1;
        return ['ativo' => $ativo, 'pedidos' => $ativo ? (new Parcerias($db))->pedidosAbertos($idRestaurante) : 0, 'alerta' => $p['fatura_atrasada'] !== null ? ($p['fatura_atrasada']['status'] === 'estornada' ? 'Fatura estornada' : 'Fatura vencida') : null];
    }

    /* ---------- Trava do cupom na hora da venda ---------- */

    /**
     * Cupom de influenciador: confere programa, parceria, canal, teto do mes e uso proprio. null = pode usar (ou nao e de influenciador).
     * $naLoja = caixa ou garcom; senao, pedido pelo link.
     */
    public static function recusaCupom(PDO $db, int $idRestaurante, int $idCupom, bool $naLoja, ?int $idCliente, ?string $whatsapp): ?string
    {
        if (!Esquema::tem($db, 'influenciadores')) {
            return null;
        }
        $q = $db->prepare('SELECT p.*, i.status AS conta, i.whatsapp, i.cpf_hash FROM influenciador_parcerias p JOIN influenciadores i ON i.id = p.id_influenciador
            WHERE p.id_cupom = ? AND p.id_restaurante = ?');
        $q->execute([$idCupom, $idRestaurante]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if ($p === false) {
            return null;
        }
        $eu = new self($db);
        if ($p['status'] !== 'ativa' || $p['conta'] !== 'aprovado' || !$eu->programa($idRestaurante)['funcionando']) {
            return self::INDISPONIVEL;
        }
        if ((int) $p[$naLoja ? 'vale_loja' : 'vale_online'] !== 1) {
            return $naLoja ? 'Este cupom só vale nos pedidos pelo link.' : 'Este cupom só vale nos pedidos feitos na loja.';
        }
        if ($p['teto_mensal'] !== null && Comissoes::doMes($db, (int) $p['id'], date('Y-m')) >= Numero::centavos((string) $p['teto_mensal'])) {
            return self::INDISPONIVEL;
        }
        $cpf = '';
        if ($idCliente !== null) {
            $q = $db->prepare('SELECT whatsapp, cpf FROM clientes WHERE id = ?');
            $q->execute([$idCliente]);
            $cliente = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            $whatsapp = (string) ($cliente['whatsapp'] ?? '');
            $cpf = (string) ($cliente['cpf'] ?? '');
        }
        if ($whatsapp === $p['whatsapp'] || ($cpf !== '' && hash_equals((string) $p['cpf_hash'], Conta::hashCpf($cpf)))) {
            return 'O influenciador não pode usar o próprio cupom.';
        }
        return null;
    }

    /* ---------- configuracoes ---------- */

    /** @return array<string,mixed> */
    private function ler(string $chave): array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $q->execute([$chave]);
        $d = json_decode((string) $q->fetchColumn(), true);
        return is_array($d) ? $d : [];
    }

    /** @param array<string,mixed> $valor */
    private function gravar(string $chave, array $valor, string $descricao): void
    {
        $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)")
            ->execute([$chave, json_encode($valor, JSON_THROW_ON_ERROR), $descricao]);
        Configuracoes::esquecer();
    }
}
