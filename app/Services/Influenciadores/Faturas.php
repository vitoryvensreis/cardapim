<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Modules\Integracoes\AsaasApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Email\Mailer;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Plataforma\AssinaturaCobranca;
use Cardapim\Shared\Numero;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

/**
 * Fatura mensal do restaurante: soma as comissoes do mes, cobra pelo Asaas da plataforma e libera o saldo quando e paga.
 * Fechamento e idempotente: 1 fatura por restaurante e mes no banco, e antes de criar no Asaas procura pela referencia.
 * O valor pago nunca vem do aviso: a cobranca e consultada direto no Asaas.
 */
final class Faturas
{
    /** O Asaas nao aceita cobranca menor que R$ 5,00: o valor soma no mes seguinte. */
    public const MINIMO = 500;
    public const STATUS = ['aberta' => 'Gerando', 'pendente' => 'A pagar', 'paga' => 'Paga', 'estornada' => 'Estornada', 'cancelada' => 'Cancelada'];
    private const PAGOS = ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'];
    private const ESTORNOS = ['REFUNDED', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL', 'REFUND_REQUESTED'];

    private readonly Programa $programa;

    public function __construct(private readonly PDO $db, private readonly AsaasApi $api = new AsaasApi(), private readonly ?DateTimeImmutable $agora = null)
    {
        $this->programa = new Programa($db, $api);
    }

    /* ---------- Fechamento ---------- */

    /** Fecha os meses anteriores que ainda nao viraram fatura. @return int faturas criadas */
    public function fechar(): int
    {
        $mesAtual = $this->hoje()->format('Y-m');
        $q = $this->db->prepare('SELECT DISTINCT id_restaurante FROM influenciador_lancamentos WHERE id_fatura IS NULL AND competencia < ?');
        $q->execute([$mesAtual]);
        $criadas = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $criadas += $this->fecharRestaurante((int) $id) ? 1 : 0;
        }
        return $criadas;
    }

    private function fecharRestaurante(int $id): bool
    {
        $mes = $this->hoje()->modify('first day of last month')->format('Y-m');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('SELECT id FROM restaurantes WHERE id = ? FOR UPDATE')->execute([$id]);
            $q = $this->db->prepare('SELECT id, valor, taxa_plataforma FROM influenciador_lancamentos WHERE id_restaurante = ? AND id_fatura IS NULL AND competencia <= ? FOR UPDATE');
            $q->execute([$id, $mes]);
            $linhas = $q->fetchAll(PDO::FETCH_ASSOC);
            $comissoes = array_sum(array_map(static fn (array $l): int => Numero::centavos((string) $l['valor']), $linhas));
            $taxas = array_sum(array_map(static fn (array $l): int => Numero::centavos((string) $l['taxa_plataforma']), $linhas));
            if ($linhas === [] || $comissoes + $taxas < self::MINIMO) {
                $this->db->rollBack();
                return false; // valor baixo ou negativo: fica para o proximo mes
            }
            $q = $this->db->prepare('INSERT INTO influenciador_faturas (id_restaurante, competencia, comissoes, taxa_plataforma, total, forma, vencimento) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $q->execute([$id, $mes, Desconto::dec($comissoes), Desconto::dec($taxas), Desconto::dec($comissoes + $taxas), (string) $this->programa->programa($id)['forma_cobranca'], $this->vencimento()]);
            $fatura = (int) $this->db->lastInsertId();
            $u = $this->db->prepare('UPDATE influenciador_lancamentos SET id_fatura = ? WHERE id = ? AND id_fatura IS NULL');
            foreach ($linhas as $l) {
                $u->execute([$fatura, $l['id']]);
            }
            $this->db->commit();
            return true;
        } catch (Throwable $erro) {
            $this->db->rollBack();
            if ($erro instanceof PDOException && $erro->getCode() === '23000') {
                return false; // o mes ja tem fatura (ou foi cancelada): o restante entra na proxima
            }
            throw $erro;
        }
    }

    /** Dia configurado deste mes, com pelo menos 5 dias para pagar. */
    private function vencimento(): string
    {
        $dia = $this->hoje()->format('Y-m-') . sprintf('%02d', (int) $this->programa->config()['vencimento_dia']);
        return max($dia, $this->hoje()->modify('+5 days')->format('Y-m-d'));
    }

    /* ---------- Cobranca no Asaas ---------- */

    /** Cria no Asaas as faturas que ainda nao tem cobranca. Falhou, tenta de novo depois de 30 minutos. @return int */
    public function emitir(): int
    {
        $q = $this->db->prepare("SELECT id FROM influenciador_faturas WHERE status = 'aberta' AND (tentado_em IS NULL OR tentado_em < ?) ORDER BY id LIMIT 50");
        $q->execute([date('Y-m-d H:i:s', time() - 1800)]);
        $feitas = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $feitas += $this->emitirUma((int) $id) ? 1 : 0;
        }
        return $feitas;
    }

    private function emitirUma(int $id): bool
    {
        // So uma rotina por vez emite esta fatura.
        $u = $this->db->prepare("UPDATE influenciador_faturas SET tentado_em = ? WHERE id = ? AND status = 'aberta' AND (tentado_em IS NULL OR tentado_em < ?)");
        $u->execute([date('Y-m-d H:i:s'), $id, date('Y-m-d H:i:s', time() - 1800)]);
        if ($u->rowCount() !== 1) {
            return false;
        }
        $f = $this->buscar($id);
        try {
            $conta = (new AssinaturaCobranca($this->db))->conta() ?? throw new IntegracaoErro('O Asaas da plataforma não está conectado.');
            $base = Numero::centavos((string) $f['comissoes']) + Numero::centavos((string) $f['taxa_plataforma']);
            $tarifa = $this->programa->tarifa((string) $f['forma'], $base) ?? throw new IntegracaoErro('As tarifas do Asaas ainda não foram consultadas.');
            $referencia = 'influenciadores:' . $id;
            $total = Desconto::dec($base + $tarifa);
            $venc = max((string) $f['vencimento'], $this->hoje()->format('Y-m-d'));
            // Resposta perdida na tentativa anterior: a cobranca pode ja existir.
            $c = $this->api->cobrancaPorReferencia($conta['chave'], $conta['ambiente'], $referencia);
            if ($c === null || $c['status'] === 'DELETED') {
                $c = $this->api->criarCobranca($conta['chave'], $conta['ambiente'], $this->cliente((int) $f['id_restaurante'], $conta), $f['forma'] === 'boleto' ? 'BOLETO' : 'PIX', $total, $venc,
                    marca() . ' Parceiros: comissões dos influenciadores de ' . self::mes((string) $f['competencia']) . ' (' . $f['restaurante'] . ')', $referencia);
            }
            // Vale o que esta no Asaas: se a cobranca ja existia com outra tarifa, a diferenca fica registrada como tarifa.
            $cobrado = Numero::centavos((string) $c['valor']);
            $this->db->prepare("UPDATE influenciador_faturas SET status = 'pendente', ambiente = ?, asaas_id = ?, link = ?, tarifa = ?, total = ?, vencimento = ?, erro = NULL WHERE id = ? AND status = 'aberta'")
                ->execute([$conta['ambiente'], $c['id'], $c['link_fatura'], Desconto::dec(max(0, $cobrado - $base)), Desconto::dec($cobrado), $c['vencimento'], $id]);
        } catch (IntegracaoErro $erro) {
            $this->db->prepare('UPDATE influenciador_faturas SET erro = ? WHERE id = ?')->execute([mb_substr($erro->getMessage(), 0, 250), $id]);
            return false;
        }
        $f = $this->buscar($id);
        $this->avisar($f, 'Fatura dos influenciadores de ' . self::mes((string) $f['competencia']), 'Sua fatura é de ' . Numero::reais((string) $f['total']) . ' e vence em ' . date('d/m/Y', (int) strtotime((string) $f['vencimento'])) . '.');
        $this->conferirNoAsaas($id);
        return true;
    }

    /** Cliente do restaurante no Asaas da plataforma: o mesmo das assinaturas. @param array{chave:string,ambiente:string} $conta */
    private function cliente(int $idRestaurante, array $conta): string
    {
        $q = $this->db->prepare('SELECT nome, cnpj, email FROM restaurantes WHERE id = ?');
        $q->execute([$idRestaurante]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (empty($r['cnpj'])) {
            throw new IntegracaoErro('O restaurante não tem CNPJ cadastrado.');
        }
        $q = $this->db->prepare('SELECT asaas_cliente_id FROM assinaturas WHERE id_restaurante = ? AND ambiente = ? AND asaas_cliente_id IS NOT NULL ORDER BY id DESC LIMIT 1');
        $q->execute([$idRestaurante, $conta['ambiente']]);
        $id = $q->fetchColumn();
        $ref = 'restaurante:' . $idRestaurante;
        return $id !== false ? (string) $id : ($this->api->localizarClienteAssinante($conta['chave'], $conta['ambiente'], $ref, (string) $r['cnpj'])
            ?? $this->api->criarClienteAssinante($conta['chave'], $conta['ambiente'], (string) $r['nome'], (string) $r['cnpj'], (string) $r['email'], '', $ref, false));
    }

    /** Aviso do Asaas: so diz qual fatura olhar. */
    public function processarAviso(string $referencia): void
    {
        if (preg_match('/\Ainfluenciadores:(\d{1,18})\z/', $referencia, $m) === 1) {
            $this->conferirNoAsaas((int) $m[1]);
        }
    }

    /** Consulta a cobranca e aplica: paga libera o saldo; estorno tira de novo. */
    public function conferirNoAsaas(int $id): void
    {
        $f = $this->buscar($id);
        $conta = (new AssinaturaCobranca($this->db))->conta();
        if ($f === null || $f['asaas_id'] === null || $conta === null || $conta['ambiente'] !== $f['ambiente'] || !in_array($f['status'], ['pendente', 'paga', 'estornada'], true)) {
            return;
        }
        $c = $this->api->cobranca($conta['chave'], $conta['ambiente'], (string) $f['asaas_id']);
        if (in_array($c['status'], self::PAGOS, true) && $f['status'] !== 'paga') {
            if (Numero::centavos($c['valor']) < Numero::centavos((string) $f['total'])) {
                error_log('[Cardapim] Fatura de influenciadores ' . $id . ' com valor diferente no Asaas.');
                $this->db->prepare('UPDATE influenciador_faturas SET erro = ? WHERE id = ?')->execute(['O valor no Asaas (' . Numero::reais($c['valor']) . ') é menor que o da fatura. Confira.', $id]);
                return;
            }
            $this->marcarPaga($f, null, null);
        } elseif (in_array($c['status'], self::ESTORNOS, true) && $f['status'] === 'paga') {
            $this->db->prepare("UPDATE influenciador_faturas SET status = 'estornada', erro = 'Pagamento estornado ou contestado no Asaas.' WHERE id = ? AND status = 'paga'")->execute([$id]);
        }
    }

    /** Confere no Asaas as faturas em aberto (o aviso pode falhar): no maximo a cada hora. */
    public function sincronizar(): void
    {
        $q = $this->db->prepare("SELECT id FROM influenciador_faturas WHERE status IN ('pendente','estornada') AND asaas_id IS NOT NULL AND (tentado_em IS NULL OR tentado_em < ?) ORDER BY tentado_em LIMIT 40");
        $q->execute([date('Y-m-d H:i:s', time() - 3600)]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->db->prepare('UPDATE influenciador_faturas SET tentado_em = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
            try {
                $this->conferirNoAsaas((int) $id);
            } catch (IntegracaoErro $erro) {
                error_log('[Cardapim] Fatura de influenciadores ' . $id . ' nao conferida: ' . $erro->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $f */
    private function marcarPaga(array $f, ?int $por, ?string $observacao): bool
    {
        $u = $this->db->prepare("UPDATE influenciador_faturas SET status = 'paga', paga_em = ?, paga_por = ?, observacao = COALESCE(?, observacao), erro = NULL WHERE id = ? AND status IN ('aberta','pendente','estornada')");
        $u->execute([date('Y-m-d H:i:s'), $por, $observacao, $f['id']]);
        if ($u->rowCount() !== 1) {
            return false;
        }
        $this->avisar($f, 'Pagamento confirmado', 'Recebemos a fatura dos influenciadores de ' . self::mes((string) $f['competencia']) . '. Obrigado!');
        return true;
    }

    /** Lembretes por e-mail: 3 dias antes, no dia e quando o programa para. */
    public function lembrar(): void
    {
        $hoje = $this->hoje()->format('Y-m-d');
        $tolerancia = (int) $this->programa->config()['tolerancia_dias'];
        foreach ($this->db->query("SELECT f.*, r.nome AS restaurante, r.slug, r.email FROM influenciador_faturas f JOIN restaurantes r ON r.id = f.id_restaurante WHERE f.status = 'pendente' AND f.aviso < 3 LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $venc = new DateTimeImmutable((string) $f['vencimento']);
            $etapa = $hoje > $venc->modify("+$tolerancia days")->format('Y-m-d') ? 3 : ($hoje >= $f['vencimento'] ? 2 : ($hoje >= $venc->modify('-3 days')->format('Y-m-d') ? 1 : 0));
            if ($etapa <= (int) $f['aviso']) {
                continue;
            }
            $this->db->prepare('UPDATE influenciador_faturas SET aviso = ? WHERE id = ?')->execute([$etapa, $f['id']]);
            $valor = Numero::reais((string) $f['total']);
            [$assunto, $texto] = [1 => ['Sua fatura dos influenciadores vence em breve', "A fatura de $valor vence em " . $venc->format('d/m/Y') . '.'], 2 => ['Sua fatura dos influenciadores venceu', "A fatura de $valor venceu em " . $venc->format('d/m/Y') . ". Pague para os cupons continuarem valendo."],
                3 => ['Programa de influenciadores pausado', "A fatura de $valor não foi paga, então os cupons dos influenciadores pararam. O resto do sistema continua normal. Pagou, volta sozinho."]][$etapa];
            $this->avisar($f, $assunto, $texto);
        }
    }

    /** @param array<string,mixed> $f */
    private function avisar(array $f, string $assunto, string $texto): void
    {
        if (!empty($f['email'])) {
            Mailer::agendar((string) $f['email'], $assunto . ' · ' . $f['restaurante'], $texto . "\n\nVeja em Gerência > Influenciadores." . (!empty($f['link']) && $f['status'] === 'pendente' ? "\nPagar: " . $f['link'] : '') . "\n");
        }
    }

    /* ---------- Adm ---------- */

    public function prorrogar(int $id, string $data, UsuarioLogado $autor): Resultado
    {
        $f = $this->buscar($id);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $data) ?: null;
        if ($f === null || !in_array($f['status'], ['aberta', 'pendente'], true)) {
            return Resultado::falha('Só dá para prorrogar fatura em aberto.');
        }
        if ($d === null || $d->format('Y-m-d') < $this->hoje()->format('Y-m-d') || $d > $this->hoje()->modify('+90 days')) {
            return Resultado::falha('Escolha uma data de hoje até 90 dias.');
        }
        if ($f['asaas_id'] !== null) {
            $conta = (new AssinaturaCobranca($this->db))->conta();
            if ($conta === null || $conta['ambiente'] !== $f['ambiente']) {
                return Resultado::falha('O Asaas da plataforma não está conectado. Nada mudou.');
            }
            try {
                $this->api->mudarVencimento($conta['chave'], $conta['ambiente'], (string) $f['asaas_id'], $data);
            } catch (IntegracaoErro $erro) {
                return Resultado::falha($erro->getMessage() . ' Nada mudou.');
            }
        }
        $this->db->prepare('UPDATE influenciador_faturas SET vencimento = ?, aviso = 0 WHERE id = ?')->execute([$data, $id]);
        Auditoria::registrar($autor, 'Influenciadores: fatura prorrogada', '#' . $id . ' (' . $f['restaurante'] . '): ' . $f['vencimento'] . ' -> ' . $data . '.');
        return Resultado::sucesso('Vencimento mudado para ' . $d->format('d/m/Y') . '.');
    }

    /** Recebeu por fora do Asaas: libera o saldo e cancela a cobranca. */
    public function pagaPorFora(int $id, string $observacao, UsuarioLogado $autor): Resultado
    {
        $f = $this->buscar($id);
        $observacao = mb_substr(trim($observacao), 0, 200);
        if ($f === null || !in_array($f['status'], ['aberta', 'pendente', 'estornada'], true)) {
            return Resultado::falha('Esta fatura não está em aberto.');
        }
        if (mb_strlen($observacao) < 5) {
            return Resultado::falha('Conte como o pagamento foi recebido.');
        }
        $erro = $f['status'] === 'pendente' ? $this->cancelarNoAsaas($f) : null;
        if ($erro !== null) {
            return Resultado::falha($erro);
        }
        $this->marcarPaga($f, $autor->id, $observacao);
        Auditoria::registrar($autor, 'Influenciadores: fatura paga por fora', '#' . $id . ' (' . $f['restaurante'] . '), ' . Numero::reais((string) $f['total']) . '. ' . $observacao . '.');
        return Resultado::sucesso('Fatura marcada como paga. O saldo dos influenciadores foi liberado.');
    }

    /** Cancela a cobranca. As comissoes voltam a ficar em aberto e entram na proxima fatura. */
    public function cancelar(int $id, string $motivo, UsuarioLogado $autor): Resultado
    {
        $f = $this->buscar($id);
        $motivo = mb_substr(trim($motivo), 0, 200);
        if ($f === null || !in_array($f['status'], ['aberta', 'pendente'], true)) {
            return Resultado::falha('Só dá para cancelar fatura em aberto.');
        }
        if (mb_strlen($motivo) < 5) {
            return Resultado::falha('Conte o motivo do cancelamento.');
        }
        $erro = $this->cancelarNoAsaas($f);
        if ($erro !== null) {
            return Resultado::falha($erro);
        }
        $this->db->beginTransaction();
        try {
            $u = $this->db->prepare("UPDATE influenciador_faturas SET status = 'cancelada', observacao = ? WHERE id = ? AND status IN ('aberta','pendente')");
            $u->execute([$motivo, $id]);
            if ($u->rowCount() === 1) {
                $this->db->prepare('UPDATE influenciador_lancamentos SET id_fatura = NULL WHERE id_fatura = ?')->execute([$id]);
            }
            $this->db->commit();
        } catch (Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
        Auditoria::registrar($autor, 'Influenciadores: fatura cancelada', '#' . $id . ' (' . $f['restaurante'] . '), ' . Numero::reais((string) $f['total']) . '. Motivo: ' . $motivo . '.');
        return Resultado::sucesso('Fatura cancelada. As comissões entram na próxima fatura do restaurante.');
    }

    /** Refaz a cobranca (erro no Asaas ou fatura cancelada do mes). */
    public function gerarDeNovo(int $id, UsuarioLogado $autor): Resultado
    {
        $f = $this->buscar($id);
        if ($f === null || $f['status'] !== 'aberta') {
            return Resultado::falha('Só dá para gerar de novo uma fatura que não foi criada no Asaas.');
        }
        $this->db->prepare('UPDATE influenciador_faturas SET tentado_em = NULL WHERE id = ?')->execute([$id]);
        $ok = $this->emitirUma($id);
        Auditoria::registrar($autor, 'Influenciadores: fatura gerada de novo', '#' . $id . ' (' . $f['restaurante'] . '): ' . ($ok ? 'criada' : 'falhou') . '.');
        return $ok ? Resultado::sucesso('Fatura criada no Asaas.') : Resultado::falha('Não deu para criar: ' . ($this->buscar($id)['erro'] ?? 'tente de novo.'));
    }

    /** @param array<string,mixed> $f @return string|null erro */
    private function cancelarNoAsaas(array $f): ?string
    {
        if ($f['asaas_id'] === null) {
            return null;
        }
        $conta = (new AssinaturaCobranca($this->db))->conta();
        if ($conta === null || $conta['ambiente'] !== $f['ambiente']) {
            return 'O Asaas da plataforma não está conectado. Nada mudou.';
        }
        try {
            // Pode ter sido paga agora mesmo: nunca cancela uma cobranca recebida.
            if (in_array($this->api->cobranca($conta['chave'], $conta['ambiente'], (string) $f['asaas_id'])['status'], self::PAGOS, true)) {
                $this->conferirNoAsaas((int) $f['id']);
                return 'Esta fatura acabou de ser paga no Asaas. Atualize a página.';
            }
            $this->api->cancelarCobranca($conta['chave'], $conta['ambiente'], (string) $f['asaas_id']);
        } catch (IntegracaoErro $erro) {
            return $erro->getMessage() . ' Nada mudou.';
        }
        return null;
    }

    /* ---------- Consultas ---------- */

    /** @return array<string,mixed>|null */
    public function buscar(int $id): ?array
    {
        return $this->listar('f.id = ?', [$id])[0] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function doRestaurante(int $idRestaurante): array
    {
        return $this->listar('f.id_restaurante = ?', [$idRestaurante]);
    }

    /** @return list<array<string,mixed>> */
    public function todas(): array
    {
        return $this->listar('1 = 1', []);
    }

    /** @param list<mixed> $p @return list<array<string,mixed>> */
    private function listar(string $onde, array $p): array
    {
        $q = $this->db->prepare("SELECT f.*, r.nome AS restaurante, r.slug, r.email FROM influenciador_faturas f JOIN restaurantes r ON r.id = f.id_restaurante WHERE $onde ORDER BY f.competencia DESC, f.id DESC LIMIT 500");
        $q->execute($p);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** "2026-12" -> "dezembro de 2026" */
    public static function mes(string $competencia): string
    {
        $nomes = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        return $nomes[max(1, min(12, (int) substr($competencia, 5, 2))) - 1] . ' de ' . substr($competencia, 0, 4);
    }

    private function hoje(): DateTimeImmutable
    {
        return $this->agora ?? new DateTimeImmutable();
    }
}
