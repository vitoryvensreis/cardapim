<?php

declare(strict_types=1);

namespace Cardapim\Services\Pedidos;

use Cardapim\Repositories\Gerencia\EntregaPagamentoRepository;
use Cardapim\Repositories\Gerencia\TaxaPagamentoRepository;
use Cardapim\Services\Cardapio\CardapioPublico;
use Cardapim\Shared\Numero;
use PDO;

/** O que a tela "Finalizar pedido" precisa saber do restaurante (sem segredos). */
final class CheckoutPublico
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string,mixed> */
    public function config(int $idRestaurante): array
    {
        $c = (new EntregaPagamentoRepository($this->db))->config($idRestaurante);
        $info = (new CardapioPublico($this->db))->informacoes($idRestaurante);
        $pixOnline = $c['pag_pix_online'] === 1 && (new PixPedido($this->db))->disponivel($idRestaurante);
        // Um Pix por vez: Asaas OU chave do restaurante (com comprovante). Qualquer um substitui o Pix na entrega.
        $pixChave = !$pixOnline && (new EntregaPagamentoRepository($this->db))->pixChave($idRestaurante)['ligado'];
        $formas = [];
        if ($pixOnline) {
            $formas[] = 'pix_online';
        }
        if ($pixChave) {
            $formas[] = 'pix_comprovante';
        }
        foreach (['pix_entrega' => 'pag_pix_entrega', 'debito' => 'pag_debito', 'credito' => 'pag_credito', 'dinheiro' => 'pag_dinheiro'] as $forma => $campo) {
            // Pix com QR Code ligado substitui o Pix na entrega (o cliente nao ve os dois Pix).
            if ($c[$campo] === 1 && !($forma === 'pix_entrega' && ($pixOnline || $pixChave))) {
                $formas[] = $forma;
            }
        }
        // Taxa de cada forma oferecida (o JS so mostra; CriarPedido confere).
        $taxas = [];
        foreach ((new TaxaPagamentoRepository($this->db))->regras($idRestaurante) as $forma => $regra) {
            if (in_array($forma, $formas, true)) {
                $taxas[$forma] = TaxaPagamento::paraCheckout($regra) + ['rotulo' => TaxaPagamento::rotulo($forma, $regra)];
            }
        }
        $modos = [];
        if ($c['aceita_entrega'] === 1) {
            $modos['entrega'] = self::tempo($c['entrega_minutos_min'], $c['entrega_minutos_max']);
        }
        if ($c['aceita_retirada'] === 1) {
            $modos['retirada'] = $c['retirada_minutos'] !== null ? 'Pronto em ' . $c['retirada_minutos'] . ' min' : '';
        }
        return [
            'modos' => $modos,
            'formas' => $formas,
            'taxas' => $taxas,
            'aberto' => !$info['horario_informado'] || $info['aberto'],
            'endereco_restaurante' => trim($info['endereco'] . ($info['bairro_cidade'] !== '' ? ' · ' . $info['bairro_cidade'] : '')),
            'telefone' => $info['telefone'],
            'pix_prazo_minutos' => PixPedido::PRAZO_MINUTOS,
            'recebe_pedidos' => $modos !== [] && $formas !== [],
        ];
    }

    private static function tempo(?int $min, ?int $max): string
    {
        if ($min === null) {
            return '';
        }
        return $max !== null && $max !== $min ? $min . '–' . $max . ' min' : $min . ' min';
    }

    /**
     * Pedido para a tela do cliente (sem dados internos). $linkComprovante: WhatsApp do restaurante (Pix pela chave).
     * @param array<string,mixed> $p @param list<array<string,mixed>> $itens @param list<array<string,mixed>> $eventos @return array<string,mixed>
     */
    public static function pedidoParaCliente(array $p, array $itens, array $eventos, string $slug, ?string $linkComprovante = null): array
    {
        $tipo = (string) $p['tipo'];
        $endereco = $tipo === 'entrega' ? trim(implode(', ', array_filter([
            (string) $p['entrega_logradouro'], (string) $p['entrega_numero'], (string) ($p['entrega_complemento'] ?? ''),
        ]))) . ' · ' . trim(implode(' · ', array_filter([(string) $p['entrega_bairro'], (string) $p['entrega_cidade']]))) : '';
        $alcancados = array_column($eventos, 'criado_em', 'status');
        // Pedido que voltou de etapa: so contam as etapas ate a atual (o evento antigo de "pronto" continua no historico).
        $ordemEtapas = StatusPedido::etapas($tipo);
        if (!empty($p['agendado_para'])) {
            array_splice($ordemEtapas, 1, 0, ['agendado']);
        }
        $etapaAtual = array_search((string) $p['status'], $ordemEtapas, true);
        return [
            'id' => (int) $p['id'],
            'numero' => \Cardapim\Services\Pedidos\NumeroDoDia::de($p),
            'slug' => $slug,
            'tipo' => $tipo,
            'status' => (string) $p['status'],
            'agendado_para' => $p['agendado_para'] ?? null,
            'status_rotulo' => StatusPedido::rotulo((string) $p['status'], $tipo),
            'etapas' => array_map(static fn (string $s): array => [
                'status' => $s,
                'rotulo' => StatusPedido::rotulo($s, $tipo),
                'em' => isset($alcancados[$s]) && ($etapaAtual === false || array_search($s, $ordemEtapas, true) <= $etapaAtual)
                    ? substr((string) $alcancados[$s], 11, 5) : null,
            ], $ordemEtapas),
            'forma_pagamento' => StatusPedido::forma((string) $p['forma_pagamento'], $tipo),
            'forma' => (string) $p['forma_pagamento'],
            'pagamento_status' => (string) $p['pagamento_status'],
            'troco_para_centavos' => $p['troco_para'] !== null ? Numero::centavos((string) $p['troco_para']) : null,
            'subtotal_centavos' => Numero::centavos((string) $p['subtotal']),
            'taxa_centavos' => Numero::centavos((string) $p['taxa_entrega']),
            'desconto_centavos' => Numero::centavos((string) ($p['desconto'] ?? '0')),
            'taxa_pagamento_centavos' => Numero::centavos((string) ($p['taxa_pagamento'] ?? '0')),
            'taxa_pagamento_rotulo' => (string) ($p['taxa_pagamento_rotulo'] ?? '') !== '' ? (string) $p['taxa_pagamento_rotulo'] : 'Taxa da forma de pagamento',
            'desconto_rotulo' => ($p['desconto_origem'] ?? null) === 'cupom' ? 'Cupom ' . (string) $p['cupom_codigo'] : (($p['desconto_origem'] ?? null) === 'fidelidade' ? 'Desconto fidelidade' : 'Desconto'),
            'total_centavos' => Numero::centavos((string) $p['total']),
            'observacao' => (string) ($p['observacao'] ?? ''),
            'endereco' => $endereco,
            'referencia' => (string) ($p['entrega_referencia'] ?? ''),
            'previsao' => self::tempo($p['previsao_minutos_min'] !== null ? (int) $p['previsao_minutos_min'] : null, $p['previsao_minutos_max'] !== null ? (int) $p['previsao_minutos_max'] : null),
            'criado_em' => substr((string) $p['criado_em'], 11, 5),
            'criado_data' => substr((string) $p['criado_em'], 0, 10),
            'cancelado_motivo' => $p['status'] === 'cancelado' ? (string) ($p['motivo_cancelamento'] ?? '') : '',
            // Pix pela chave: o QR fica na tela ate o restaurante confirmar o Pix (o pedido ja esta com ele, sem prazo).
            'pix' => ($p['status'] === 'aguardando_pagamento' || ($p['status'] === 'agendado' && $p['forma_pagamento'] === 'pix_online' && $p['pagamento_status'] === 'pendente') || PixChavePedido::esperandoConfirmacao($p)) && !empty($p['pix_copia_cola']) ? [
                'copia_cola' => (string) $p['pix_copia_cola'],
                'expira_em_segundos' => !empty($p['pix_expira_em']) ? max(0, strtotime((string) $p['pix_expira_em']) - time()) : null,
                // app = Asaas (confirma sozinho); chave = Pix pela chave do restaurante (cliente envia o comprovante).
                'modo' => $p['forma_pagamento'] === 'pix_comprovante' ? 'chave' : 'app',
            ] : null,
            'comprovante' => $p['forma_pagamento'] === 'pix_comprovante' && !in_array($p['status'], ['cancelado'], true) && (empty($p['agendado_para']) || !empty($p['agendamento_confirmado_em'])) ? [
                'enviado' => !empty($p['comprovante_enviado_em']),
                'conferido' => $p['pagamento_status'] === 'pago',
                'whatsapp' => $linkComprovante,
            ] : null,
            'itens' => array_map(static fn (array $i): array => [
                'nome' => (string) $i['nome'],
                'quantidade' => \Cardapim\Modules\Inventory\QuantidadeVenda::contaItens(\Cardapim\Modules\Inventory\QuantidadeVenda::doBanco($i['quantidade']), (string) ($i['unidade'] ?? 'un')),
                // "2x" ou "846 g": a tela mostra este texto antes do nome.
                'quantidade_texto' => \Cardapim\Modules\Inventory\QuantidadeVenda::textoDoBanco($i['quantidade'], (string) ($i['unidade'] ?? 'un')),
                'observacao' => (string) ($i['observacao'] ?? ''),
                'complementos' => (string) ($i['complementos_texto'] ?? ''),
                'total_centavos' => Numero::centavos((string) $i['total']),
            ], $itens),
            'final' => in_array($p['status'], ['concluido', 'cancelado'], true),
        ];
    }
}
