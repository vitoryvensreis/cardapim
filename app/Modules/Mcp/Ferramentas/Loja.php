<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Modules\Restaurante\HorarioFuncionamento;
use Cardapim\Repositories\Gerencia\PerfilRepository;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Gerencia\PerfilService;
use Cardapim\Services\Gerencia\VisaoGeralService;

/** Visao geral, dados da loja e horarios. */
final class Loja extends Base
{
    private const DIAS = ['domingo', 'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado'];

    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('loja_resumo', 'Resumo da loja agora', 'Vendas de hoje e da semana, pedidos em andamento, mesas ocupadas, caixa, estoque em falta e contas vencendo. Bom ponto de partida.', [],
                static function (Contexto $c): array {
                    $p = (new VisaoGeralService($c->db, $c->loja, $c->usuario))->painel();
                    return [
                        'hoje' => ['vendas' => self::deCentavos($p['hoje']['vendas']), 'pedidos' => $p['hoje']['pedidos'], 'ticket_medio' => self::deCentavos($p['hoje']['ticket']), 'vendas_ontem' => self::deCentavos($p['hoje']['ontem'])],
                        'pedidos_em_andamento' => $p['filaTotal'], 'por_etapa' => $p['porStatus'],
                        'mesas' => ['total' => $p['mesas']['ativas'], 'ocupadas' => $p['mesas']['ocupadas'], 'valor_em_aberto' => self::deCentavos($p['mesas']['aberto'])],
                        'caixa_aberto' => $p['caixa'] !== null,
                        'semana' => array_map(static fn (array $d): array => ['dia' => $d['dia'], 'pedidos' => $d['pedidos'], 'vendas' => self::deCentavos($d['total'])], $p['semana']),
                        'mais_vendidos' => array_map(static fn (array $m): array => ['nome' => $m['nome'], 'vendidos' => $m['texto'], 'total' => self::deCentavos($m['total'])], $p['maisVendidos']),
                        'estoque' => ['em_falta' => count($p['estoque']['emFalta']), 'acabando' => count($p['estoque']['baixos']), 'produtos_indisponiveis' => $p['estoque']['indisponiveis']],
                        'contas' => ['vencidas' => $p['contas']['vencidas'], 'valor_vencido' => self::deCentavos($p['contas']['vencidas_valor']), 'vencem_na_semana' => $p['contas']['semana'], 'valor_da_semana' => self::deCentavos($p['contas']['semana_valor'])],
                    ];
                }),
            new Ferramenta('loja_dados', 'Dados e horários da loja', 'Nome, contato, endereço, horário de cada dia e datas em que o delivery estará fechado.', [],
                static function (Contexto $c): array {
                    $repo = new PerfilRepository($c->db);
                    $p = self::achar($repo->buscar($c->loja), 'Restaurante');
                    $sempre = (int) $p['sempre_aberto'] === 1;
                    $turnos = $repo->horarios($c->loja);
                    $fechamentos = $repo->fechamentos($c->loja);
                    return [
                        'dados' => self::campos($p, 'nome telefone email cep logradouro numero complemento bairro cidade estado ponto_referencia'),
                        'sempre_aberto' => $sempre,
                        'aberto_agora' => HorarioFuncionamento::abertoEm($sempre, $turnos, new \DateTimeImmutable('now'), $fechamentos),
                        'horarios' => array_map(static fn (array $t): array => ['dia' => self::DIAS[(int) $t['dia_semana']], 'abre' => $t['abre'], 'fecha' => $t['fecha']], $turnos),
                        'datas_fechadas' => $fechamentos,
                    ];
                }, contato: true),
            new Ferramenta('loja_horarios_salvar', 'Mudar horários', 'Troca o horário da semana INTEIRA: dias que não vierem na lista ficam fechados. Consulte loja_dados antes.', [
                'sempre_aberto' => self::sim('true = aberto 24 horas todos os dias.'),
                'turnos' => self::itens('Até dois turnos por dia. Fechar depois da meia-noite é permitido (abre 18:00, fecha 02:00).', self::objeto([
                    'dia' => self::opcao('Dia da semana.', self::DIAS, true), 'abre' => self::texto('HH:MM', true, 5), 'fecha' => self::texto('HH:MM', true, 5),
                ]), 14, false),
            ], static function (Contexto $c, array $a) {
                $r = (new PerfilService($c->db, $c->usuario, $c->loja))->salvarHorarios(self::formularioHorarios($a));
                if ($r->ok) {
                    try {
                        (new IfoodLojaService($c->db, $c->usuario, $c->loja))->acompanharPerfil(); // mesma regra da tela Perfil
                    } catch (\Throwable $erro) {
                        error_log('[Cardapim] MCP: horario no iFood: ' . get_class($erro));
                    }
                }
                return $r;
            }, true, static function (Contexto $c, array $a): array {
                $repo = new PerfilRepository($c->db);
                $p = self::achar($repo->buscar($c->loja), 'Restaurante');
                $form = self::formularioHorarios($a);
                [$novos, $erros] = $form['modo'] === 'sempre' ? [[], []] : HorarioFuncionamento::validar($form['dia']);
                if ($erros !== []) {
                    throw new \Cardapim\Modules\Mcp\ErroFerramenta(implode(' ', $erros));
                }
                return ['hoje' => HorarioFuncionamento::resumo((int) $p['sempre_aberto'] === 1, $repo->horarios($c->loja)), 'vai_ficar' => HorarioFuncionamento::resumo($form['modo'] === 'sempre', $novos)];
            }),
            new Ferramenta('loja_fechar_data', 'Fechar ou reabrir o delivery numa data', 'Fecha os pedidos pelo link próprio em uma data próxima (ex.: hoje, feriado) sem mexer no horário da semana. Não pausa o iFood.', [
                'data' => self::data('Hoje ou um dos próximos dias.', true), 'fechado' => self::sim('true fecha, false reabre.', true),
            ], static fn (Contexto $c, array $a) => (new PerfilService($c->db, $c->usuario, $c->loja))->definirFechamento($a['data'], $a['fechado'] ? '1' : '0'), true,
                static fn (Contexto $c, array $a): string => ($a['fechado'] ? 'Fechar' : 'Reabrir') . ' os pedidos pelo link próprio em ' . $a['data'] . '.'),
        ];
    }

    private static function formularioHorarios(array $a): array
    {
        if ($a['sempre_aberto'] ?? false) {
            return ['modo' => 'sempre', 'dia' => []];
        }
        $dias = [];
        foreach ($a['turnos'] ?? [] as $t) {
            $d = (int) array_search($t['dia'], self::DIAS, true);
            if (isset($dias[$d]['turno2'])) {
                throw new \Cardapim\Modules\Mcp\ErroFerramenta('Use no máximo dois turnos por dia (' . $t['dia'] . ').');
            }
            $dias[$d] = isset($dias[$d]) ? $dias[$d] + ['turno2' => '1', 'abre2' => $t['abre'], 'fecha2' => $t['fecha']] : ['aberto' => '1', 'abre1' => $t['abre'], 'fecha1' => $t['fecha']];
        }
        if ($dias === []) {
            throw new \Cardapim\Modules\Mcp\ErroFerramenta('Informe os turnos ou sempre_aberto.');
        }
        return ['modo' => 'horarios', 'dia' => $dias];
    }
}
