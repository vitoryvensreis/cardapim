<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp\Ferramentas;

use Cardapim\Modules\Mcp\Contexto;
use Cardapim\Modules\Mcp\ErroFerramenta;
use Cardapim\Modules\Mcp\Ferramenta;
use Cardapim\Repositories\Estoque\ProdutoRepository;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Gerencia\Integracoes\IfoodService;
use Cardapim\Services\Ifood\IfoodCatalogo;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\IfoodPublicacao;
use Cardapim\Services\Ifood\PrecoIfood;

/** iFood: situacao da loja, cardapio publicado, precos e pausas. Conectar e desconectar a conta fica no painel. */
final class Ifood extends Base
{
    /** @return list<Ferramenta> */
    public static function lista(): array
    {
        return [
            new Ferramenta('ifood_situacao', 'Ver loja no iFood', 'Se a loja está aberta no iFood, pausas, horários, regra de preço e opções da integração.', [], static function (Contexto $c): array {
                $conta = self::conta($c);
                $p = self::loja($c)->painel();
                return ['loja' => $p['detalhes']['name'] ?? $p['loja'], 'situacao' => $p['situacao'], 'pausas' => $p['pausas'], 'horarios' => $p['horarios'], 'segue_horario_do_perfil' => !$p['horario_proprio'],
                    'preco' => PrecoIfood::texto($conta->regraPreco()), 'aceita_pedidos_sozinho' => $conta->opcao('aceitar_automatico'), 'sincroniza_estoque' => $conta->opcao('sincronizar_estoque'), 'avisos' => array_values($p['erros'])];
            }),
            new Ferramenta('ifood_cardapio', 'Ver cardápio no iFood', 'Produtos com a situação no iFood (publicado, com erro, fora), preço lá, e os itens do iFood ligados ou sem ligação.', ['busca' => self::texto('Parte do nome.', false, 80)], static function (Contexto $c, array $a): array {
                self::conta($c);
                $produtos = [];
                foreach ((new IfoodPublicacao($c->db, $c->loja))->painel() as $cat) {
                    foreach ($cat['produtos'] as $p) {
                        if (self::contem((string) $p['nome'], $a['busca'] ?? null)) {
                            $produtos[] = ['categoria' => $cat['nome']] + self::campos($p, 'id nome preco preco_ifood preco_proprio situacao erro publicado_em') + ['pode_publicar' => $p['traducao']['situacao'] ?? null, 'motivos' => $p['traducao']['motivos'] ?? []];
                        }
                    }
                }
                $itens = array_filter((new IfoodCatalogo($c->db, $c->loja))->itens(), static fn (array $i): bool => self::contem((string) $i['nome'], $a['busca'] ?? null));
                return ['produtos' => array_slice($produtos, 0, 300), 'itens_do_ifood' => array_map(static fn (array $i): array => self::campos($i, 'id nome categoria preco status_ifood id_produto produto_nome ultimo_erro'), array_slice(array_values($itens), 0, 300))];
            }),
            new Ferramenta('ifood_publicar', 'Publicar produtos no iFood', 'Envia produtos do cardápio para o iFood (cria ou atualiza). O envio termina em até alguns minutos; confira depois em ifood_cardapio.', ['ids' => self::itens('Produtos.', ['type' => 'integer', 'minimum' => 1], 100)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    self::nomes($c, $a['ids']);
                    return self::servico($c)->publicarCardapio(array_map('strval', $a['ids']));
                }, true, static fn (Contexto $c, array $a): string => 'Publicar no iFood: ' . implode(', ', self::nomes($c, $a['ids'])) . '.'),
            new Ferramenta('ifood_ligar_itens', 'Ligar item do iFood ao produto', 'Liga itens criados direto no iFood aos produtos da loja, para baixar o estoque certo.', ['ligacoes' => self::itens('Ligações.', self::objeto(['id_item' => self::id('Item (ifood_cardapio).'), 'id_produto' => self::inteiro('Produto; 0 desliga.', 0, 999999999, true)]), 100)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    return self::servico($c)->salvarLigacoes(array_column(array_map(static fn (array $l): array => ['i' => (string) $l['id_item'], 'p' => $l['id_produto'] > 0 ? (string) $l['id_produto'] : ''], $a['ligacoes']), 'p', 'i'));
                }, true, static function (Contexto $c, array $a): array {
                    $itens = array_column((new IfoodCatalogo($c->db, $c->loja))->itens(), 'nome', 'id');
                    return array_map(static fn (array $l): string => ($itens[$l['id_item']] ?? throw new ErroFerramenta('Item ' . $l['id_item'] . ' não encontrado.')) . ' -> ' . ($l['id_produto'] > 0 ? self::nomes($c, [$l['id_produto']])[0] : 'sem ligação'), $a['ligacoes']);
                }),
            new Ferramenta('ifood_precos', 'Preço próprio no iFood', 'Define um preço só do iFood para produtos escolhidos. preco 0 volta a seguir a regra geral.', ['precos' => self::itens('Preços.', self::objeto(['id_produto' => self::id('Produto.'), 'preco' => self::reais('Preço no iFood.', true)]), 100)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    $precos = [];
                    foreach ($a['precos'] as $p) {
                        $precos[$p['id_produto']] = $p['preco'] > 0 ? self::campoReais($p['preco']) : '';
                    }
                    return self::servico($c)->salvarPrecosProdutos($precos);
                }, true, static fn (Contexto $c, array $a): array => array_map(static fn (array $p): string => self::nomes($c, [$p['id_produto']])[0] . ': ' . ($p['preco'] > 0 ? self::brl($p['preco']) : 'seguir a regra geral'), $a['precos'])),
            new Ferramenta('ifood_regra_preco', 'Regra geral de preço no iFood', 'Aumento aplicado a todos os produtos no iFood, para cobrir a comissão.', ['tipo' => self::opcao('igual ao cardápio, percentual a mais ou valor em reais a mais.', PrecoIfood::TIPOS, true), 'valor' => self::numero('% ou reais.', 0, 100), 'terminar_em' => self::opcao('Arredondar.', PrecoIfood::ARREDONDAR)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    return self::servico($c)->salvarRegraPreco($a['tipo'], self::campoReais($a['valor'] ?? 0), $a['terminar_em'] ?? 'nao');
                }, true, static fn (Contexto $c, array $a): string => 'Preço no iFood hoje: ' . PrecoIfood::texto(self::conta($c)->regraPreco()) . '. Vai ficar: ' . PrecoIfood::texto(PrecoIfood::regra(['tipo' => $a['tipo'], 'valor' => $a['valor'] ?? 0, 'arredondar' => $a['terminar_em'] ?? 'nao'])) . '. Vale para todos os produtos publicados.'),
            new Ferramenta('ifood_pausar', 'Pausar a loja no iFood', 'Para de receber pedidos do iFood por um tempo. O link próprio continua aberto.', ['por' => self::opcao('Por quanto tempo.', array_keys(IfoodLojaService::PAUSAS_RAPIDAS), true)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    return self::loja($c)->pausaRapida($a['por']);
                }, true, static fn (Contexto $c, array $a): string => 'Pausar o iFood: ' . IfoodLojaService::PAUSAS_RAPIDAS[$a['por']] . '.'),
            new Ferramenta('ifood_retomar', 'Tirar pausa do iFood', 'Remove uma pausa (id em ifood_situacao) e volta a receber pedidos no horário normal.', ['id_pausa' => self::texto('Id da pausa.', true, 80)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    return self::loja($c)->removerPausa($a['id_pausa']);
                }, true),
            new Ferramenta('ifood_sincronizar', 'Sincronizar com o iFood', 'cardapio = busca os itens que estão no iFood; estoque = envia agora o que está pausado ou em falta; publicados = reenvia o que mudou.', ['o_que' => self::opcao('O que sincronizar.', ['cardapio', 'estoque', 'publicados'], true)],
                static function (Contexto $c, array $a) {
                    self::conta($c);
                    $s = self::servico($c);
                    return match ($a['o_que']) { 'cardapio' => $s->buscarCardapio(), 'estoque' => $s->sincronizarAgora(), 'publicados' => $s->sincronizarPublicacao() };
                }, true),
        ];
    }

    private static function conta(Contexto $c): IfoodConta
    {
        $conta = new IfoodConta($c->db, $c->loja);
        return $conta->conectada() ? $conta : throw new ErroFerramenta('O iFood não está conectado. O gerente conecta em Integrações > iFood, no painel.');
    }

    private static function servico(Contexto $c): IfoodService
    {
        return new IfoodService($c->db, $c->usuario, $c->loja);
    }

    private static function loja(Contexto $c): IfoodLojaService
    {
        return new IfoodLojaService($c->db, $c->usuario, $c->loja);
    }

    /** @param list<int> $ids @return list<string> */
    private static function nomes(Contexto $c, array $ids): array
    {
        $repo = new ProdutoRepository($c->db);
        return array_map(static fn (int $id): string => (string) self::achar($repo->buscar($c->loja, $id), 'Produto ' . $id)['nome'], $ids);
    }
}
