<?php

declare(strict_types=1);

namespace Cardapim\Services\Agendamentos;

use Cardapim\Shared\Esquema;
use DateTimeImmutable;
use PDO;

final class Calendario
{
    public function __construct(private readonly PDO $db) {}

    public function dados(int $restaurante, mixed $vista, mixed $data, mixed $filtro = 'todos'): array
    {
        $filtro = in_array($filtro, ['todos', 'pagos', 'pendentes', 'cancelados'], true) ? $filtro : 'todos';
        $vista = in_array($vista, ['dia', 'semana', 'mes', 'ano'], true) ? $vista : 'mes';
        $dia = is_string($data) && preg_match('/\A20\d{2}-\d{2}-\d{2}\z/', $data) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data) : false;
        if (!$dia || $dia->format('Y-m-d') !== $data) $dia = new DateTimeImmutable('today');
        $inicio = match ($vista) {
            'dia' => $dia,
            'semana' => $dia->modify('-' . ((int) $dia->format('N') - 1) . ' days'),
            'mes' => $dia->modify('first day of this month'),
            'ano' => $dia->setDate((int) $dia->format('Y'), 1, 1),
        };
        $passo = match ($vista) { 'dia' => '1 day', 'semana' => '1 week', 'mes' => '1 month', 'ano' => '1 year' };
        $fim = $inicio->modify('+' . $passo);
        $agenda = [];
        $habilitado = Esquema::tem($this->db, 'agendamentos');
        if ($habilitado) {
            $nd = \Cardapim\Services\Pedidos\NumeroDoDia::sql($this->db, 'p');
            $q = $this->db->prepare("SELECT p.id, $nd AS numero, p.agendado_para, p.cliente_nome, p.tipo, p.status, p.pagamento_status, p.forma_pagamento, p.total
                FROM pedidos p WHERE p.id_restaurante = ? AND p.agendado_para >= ? AND p.agendado_para < ?
                AND p.agendamento_confirmado_em IS NOT NULL ORDER BY p.agendado_para, p.id");
            $q->execute([$restaurante, $inicio->format('Y-m-d'), $fim->format('Y-m-d')]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) $agenda[substr($p['agendado_para'], 0, 10)][] = $p;
        }
        return ['vista' => $vista, 'dia' => $dia, 'inicio' => $inicio, 'fim' => $fim, 'anterior' => $inicio->modify('-' . $passo), 'proximo' => $fim, 'agenda' => $agenda, 'filtro' => $filtro, 'habilitado' => $habilitado];
    }
}
