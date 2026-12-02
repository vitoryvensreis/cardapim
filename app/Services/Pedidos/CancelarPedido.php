<?php

declare(strict_types=1);

namespace Cardapim\Services\Pedidos;

use Cardapim\Modules\Inventory\BaixaEstoque;
use Cardapim\Realtime\TempoReal;
use Cardapim\Repositories\PedidoRepository;
use PDO;
use Throwable;

/** Cancela o pedido e devolve ao estoque o que foi baixado. Tudo na mesma transacao; repetir nao devolve duas vezes. */
final class CancelarPedido
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function cancelar(int $idRestaurante, int $idPedido, string $motivo, ?int $idUser = null, ?int $idCliente = null, bool $somentePixExpirado = false): bool
    {
        $this->db->beginTransaction();
        try {
            $agora = date('Y-m-d H:i:s');
            $filtroPix = $somentePixExpirado
                ? " AND status IN ('aguardando_pagamento', 'agendado') AND pagamento_status = 'pendente'
                    AND forma_pagamento IN ('pix_online', 'pix_comprovante') AND pix_expira_em <= ?"
                : '';
            $q = $this->db->prepare("UPDATE pedidos SET status = 'cancelado', cancelado_em = ?, motivo_cancelamento = ?,
                pagamento_status = CASE WHEN pagamento_status = 'pendente' THEN 'cancelado' ELSE pagamento_status END, atualizado_em = ?
                WHERE id = ? AND id_restaurante = ? AND status NOT IN ('cancelado', 'concluido')" . $filtroPix);
            $parametros = [$agora, mb_substr($motivo, 0, 200), $agora, $idPedido, $idRestaurante];
            if ($somentePixExpirado) {
                $parametros[] = $agora;
            }
            $q->execute($parametros);
            if ($q->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            $pedido = (new PedidoRepository($this->db))->buscar($idRestaurante, $idPedido) ?? [];
            $consumo = json_decode((string) ($pedido['consumo_estoque'] ?? ''), true);
            if (is_array($consumo) && $consumo !== []) {
                (new BaixaEstoque($this->db))->devolver($idRestaurante, array_map('strval', $consumo));
                $this->db->prepare('UPDATE pedidos SET consumo_estoque = NULL WHERE id = ? AND id_restaurante = ?')->execute([$idPedido, $idRestaurante]);
            }
            // Comanda (mesa/balcao): cada item guarda o proprio consumo. Devolve o dos itens ainda nao cancelados.
            $itens = $this->db->prepare('SELECT id, consumo_estoque FROM pedido_itens WHERE id_pedido = ? AND id_restaurante = ? AND consumo_estoque IS NOT NULL AND cancelado_em IS NULL');
            $itens->execute([$idPedido, $idRestaurante]);
            foreach ($itens->fetchAll(\PDO::FETCH_ASSOC) as $item) {
                $doItem = json_decode((string) $item['consumo_estoque'], true);
                if (is_array($doItem) && $doItem !== []) {
                    (new BaixaEstoque($this->db))->devolver($idRestaurante, array_map('strval', $doItem));
                }
                $this->db->prepare('UPDATE pedido_itens SET consumo_estoque = NULL WHERE id = ? AND id_restaurante = ?')->execute([(int) $item['id'], $idRestaurante]);
            }
            (new PedidoRepository($this->db))->registrarEvento($idRestaurante, $idPedido, 'cancelado', $motivo, $idUser, $idCliente);
            AvisosWhatsApp::enfileirar($this->db, $idRestaurante, $idPedido, 'cancelado');
            TempoReal::registrar($this->db, $idRestaurante, 'pedidos', 'pedido.cancelado', ['id' => $idPedido, 'numero' => \Cardapim\Services\Pedidos\NumeroDoDia::de($pedido)]);
            $this->db->commit();
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $erro;
        }
        // Aviso de cancelamento nas impressoras de producao que ja receberam os itens (nunca impede o cancelamento).
        \Cardapim\Services\Impressao\FilaImpressao::cancelamentoDoSistema($this->db, $idRestaurante, $idPedido, $motivo);
        return true;
    }
}
