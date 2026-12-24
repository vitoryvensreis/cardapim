<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Modules\Integracoes\IntegracaoErro;
use PDO;
use Throwable;

/**
 * Uma rodada da integracao para um restaurante (chamada pela rotina bin/ifood.php a cada 30 segundos):
 * recebe os avisos do iFood, trata, envia as acoes pendentes e a disponibilidade dos itens.
 */
final class RotinaIfood
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** Ate aqui, uma loja depois da outra, como sempre foi. Acima disso, divide em processos. */
    public const LOJAS_POR_PROCESSO = 10;
    public const MAX_PROCESSOS = 8;
    /** O iFood aceita 100 consultas de pausa por minuto por aplicativo: fica uma folga. */
    private const SITUACOES_POR_MINUTO = 80;

    /** Divide as lojas entre os processos. Uma lista so = nao precisa de outros processos. @param list<int> $lojas @return list<list<int>> */
    public static function dividir(array $lojas): array
    {
        if (count($lojas) <= self::LOJAS_POR_PROCESSO) {
            return [$lojas];
        }
        $partes = array_fill(0, min(self::MAX_PROCESSOS, (int) ceil(count($lojas) / self::LOJAS_POR_PROCESSO)), []);
        foreach ($lojas as $i => $id) {
            $partes[$i % count($partes)][] = $id;
        }
        return $partes;
    }

    /**
     * Consultar a situacao e as pausas desta loja nesta rodada? Ate 40 lojas: nas duas rodadas do minuto. Acima disso, reveza
     * para nunca passar do limite do iFood. Os PEDIDOS sao buscados em todas as rodadas, sempre.
     */
    public static function consultaSituacao(int $posicao, int $total, int $rodada): bool
    {
        $espera = max(1, (int) ceil($total * 2 / self::SITUACOES_POR_MINUTO)); // em rodadas de 30 segundos
        return ($posicao + $rodada) % $espera === 0;
    }

    /** @return array{restaurante:int, avisos:int, tratados:int, acoes:int, itens:int, erro:?string} */
    public function rodar(int $idRestaurante, bool $consultarSituacao = true): array
    {
        $conta = new IfoodConta($this->db, $idRestaurante);
        $resumo = ['restaurante' => $idRestaurante, 'avisos' => 0, 'tratados' => 0, 'acoes' => 0, 'itens' => 0, 'erro' => null];
        if (!$conta->conectada()) {
            return $resumo;
        }
        try {
            $token = $conta->token();
            // Pedidos primeiro: uma lentidão na consulta da loja nunca atrasa o pedido novo.
            $eventos = new EventosIfood($this->db, $conta);
            $resumo['avisos'] = $eventos->receber($token);
            $resumo['tratados'] = $eventos->tratarPendentes($token);
            // A rotina já roda a cada 30s. O painel consulta SOMENTE o snapshot no MySQL.
            // Uma falha do Merchant não interrompe a recepção/ack dos pedidos.
            // Com muitas lojas, a situacao e as pausas sao consultadas menos vezes (limite de chamadas do iFood).
            if ($consultarSituacao) {
                try {
                    $operacoes = $conta->api()->situacaoLoja($token, (string) $conta->loja());
                    // O cron e a interface usam exclusivamente o horario de Brasilia
                    // para normalizar interrupcoes sem offset (nunca altera datas de pedidos).
                    $pausas = $conta->api()->pausas($token, (string) $conta->loja(), FusoLojaIfood::PADRAO);
                    EstadoLoja::reconciliar($this->db, $idRestaurante, $operacoes, $pausas);
                } catch (IntegracaoErro $erroMerchant) {
                    error_log('[Cardapim] Estado iFood nao atualizado, mantendo ultimo estado conhecido: ' . $idRestaurante . ' ' . get_class($erroMerchant));
                } catch (Throwable $erroMerchant) {
                    error_log('[Cardapim] Falha ao reconciliar disponibilidade iFood: ' . $idRestaurante . ' ' . get_class($erroMerchant));
                }
            }
            $resumo['acoes'] = (new IfoodAcoes())->enviar($this->db, $conta);
            // Cardapio publicado por aqui: nome, foto e grupos pelo cadastro; preco e pausa de complemento por PATCH.
            if (IfoodPublicacao::disponivel($this->db)) {
                $pub = (new IfoodPublicacao($this->db, $idRestaurante))->sincronizar($conta);
                $resumo['itens'] += $pub['enviados'];
            }
            // Exclusoes devem pausar itens vinculados mesmo quando o gerente
            // desligou a sincronizacao automatica de estoque.
            $sinc = (new IfoodCatalogo($this->db, $idRestaurante))->sincronizar(
                $conta, false, !$conta->opcao('sincronizar_estoque'));
            $resumo['itens'] += $sinc['enviados'];
            $conta->registrarConsulta();
        } catch (IntegracaoErro $erro) {
            $resumo['erro'] = $erro->getMessage();
            $conta->registrarFalha($erro->getMessage());
        } catch (Throwable $erro) {
            $resumo['erro'] = get_class($erro);
            error_log('[Cardapim] Rotina do iFood falhou no restaurante ' . $idRestaurante . ': ' . get_class($erro) . ': ' . $erro->getMessage());
        }
        return $resumo;
    }
}
