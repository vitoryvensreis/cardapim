<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Descontos\Cupons;
use Cardapim\Services\Email\Mailer;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Numero;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use PDOException;
use Throwable;

/**
 * Parceria = restaurante + influenciador + cupom + valores. Caminho: pedido -> (proposta) -> ativa -> pausada/encerrada.
 * Reduzir a comissao so vale depois do "aceito" do influenciador (proposta); ate la o cupom fica pausado.
 */
final class Parcerias
{
    public const STATUS = ['pedido' => 'Esperando o restaurante', 'proposta' => 'Esperando o influenciador', 'ativa' => 'Ativa', 'pausada' => 'Pausada', 'encerrada' => 'Encerrada', 'recusada' => 'Recusada'];
    private const OFERTA = ['desconto_tipo', 'desconto_valor', 'comissao_tipo', 'comissao_valor', 'pedido_minimo', 'limite_usos', 'um_por_cliente', 'teto_mensal', 'vale_online', 'vale_loja'];

    public function __construct(private readonly PDO $db)
    {
    }

    /* ---------- Influenciador ---------- */

    /** @param array<string,mixed> $conta */
    public function pedir(array $conta, int $idRestaurante, string $codigo): Resultado
    {
        if ($conta['status'] !== 'aprovado') {
            return Resultado::falha('Seu cadastro ainda não foi aprovado.');
        }
        $programa = new Programa($this->db);
        $p = $programa->programa($idRestaurante);
        if (!$p['funcionando']) {
            return Resultado::falha('Este restaurante não está participando agora.');
        }
        $codigo = Cupons::normalizar($codigo);
        $q = $this->db->prepare('SELECT id, status, id_cupom FROM influenciador_parcerias WHERE id_restaurante = ? AND id_influenciador = ?');
        $q->execute([$idRestaurante, $conta['id']]);
        $atual = $q->fetch(PDO::FETCH_ASSOC);
        $erro = $this->erroCodigo($idRestaurante, $codigo, isset($atual['id_cupom']) ? (int) $atual['id_cupom'] : null);
        if ($erro !== null) {
            return Resultado::falha($erro, ['codigo' => $erro]);
        }
        if ($atual !== false && !in_array($atual['status'], ['encerrada', 'recusada'], true)) {
            return Resultado::falha('Você já tem uma parceria com este restaurante.');
        }
        $v = array_intersect_key($p, array_flip(self::OFERTA)) + ['codigo' => $codigo, 'status' => 'pedido', 'motivo' => null, 'pausada_adm' => 0, 'alerta' => $this->alertaEquipe($conta, $idRestaurante)];
        try {
            if ($atual !== false) {
                $this->gravar((int) $atual['id'], $v);
                $id = (int) $atual['id'];
            } else {
                $colunas = ['id_restaurante', 'id_influenciador', ...array_keys($v)];
                $this->db->prepare('INSERT INTO influenciador_parcerias (' . implode(', ', $colunas) . ') VALUES (' . implode(', ', array_fill(0, count($colunas), '?')) . ')')
                    ->execute([$idRestaurante, $conta['id'], ...array_values($v)]);
                $id = (int) $this->db->lastInsertId();
            }
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '23000') {
                throw $erro;
            }
            return Resultado::falha('Você já tem uma parceria com este restaurante.');
        }
        $q = $this->db->prepare('SELECT email, nome FROM restaurantes WHERE id = ?');
        $q->execute([$idRestaurante]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!empty($r['email'])) {
            Mailer::agendar((string) $r['email'], 'Um influenciador quer divulgar o ' . $r['nome'], $conta['nome'] . ' (' . $conta['rede'] . ") quer divulgar seu restaurante e pediu o cupom $codigo.\n\nAbra Gerência > Influenciadores para aprovar.\n");
        }
        return Resultado::sucesso('Pedido enviado. O restaurante vai analisar.', $id);
    }

    /** Resposta do influenciador a uma proposta com valores diferentes. */
    public function responderProposta(int $idInfluenciador, int $id, bool $aceita): Resultado
    {
        $p = $this->buscar($id);
        if ($p === null || (int) $p['id_influenciador'] !== $idInfluenciador || $p['status'] !== 'proposta') {
            return Resultado::falha('Esta proposta não está mais disponível.');
        }
        if (!$aceita) {
            $this->mudarStatus($p, 'encerrada', 'Influenciador não aceitou os valores.');
            return Resultado::sucesso('Proposta recusada.');
        }
        $this->ativar($p);
        return Resultado::sucesso('Parceria ativa! Seu cupom ' . $p['codigo'] . ' já está valendo.');
    }

    public function sair(int $idInfluenciador, int $id): Resultado
    {
        $p = $this->buscar($id);
        if ($p === null || (int) $p['id_influenciador'] !== $idInfluenciador || in_array($p['status'], ['encerrada', 'recusada'], true)) {
            return Resultado::falha('Parceria não encontrada.');
        }
        $this->mudarStatus($p, 'encerrada', 'Encerrada pelo influenciador.');
        return Resultado::sucesso('Parceria encerrada. O cupom parou de valer e suas comissões continuam no extrato.');
    }

    /** @return list<array<string,mixed>> */
    public function doInfluenciador(int $idInfluenciador): array
    {
        return $this->lista('p.id_influenciador = ?', [$idInfluenciador]);
    }

    /* ---------- Restaurante (e adm, com $idRestaurante null) ---------- */

    /** Aprova o pedido ou muda os valores de uma parceria. @param array<string,mixed> $d */
    public function salvar(?int $idRestaurante, int $id, array $d, UsuarioLogado $autor): Resultado
    {
        $p = $this->buscar($id, $idRestaurante);
        if ($p === null || in_array($p['status'], ['encerrada', 'recusada'], true)) {
            return Resultado::falha('Parceria não encontrada ou já encerrada.');
        }
        if ($idRestaurante !== null && (int) $p['pausada_adm'] === 1) {
            return Resultado::falha('Esta parceria foi pausada pela administração. Fale com o suporte.');
        }
        $programa = new Programa($this->db);
        if ($idRestaurante !== null && !$programa->programa($idRestaurante)['funcionando']) {
            return Resultado::falha('O programa está parado neste restaurante. Resolva a pendência antes de mexer nas parcerias.');
        }
        [$v, $erros] = $programa->validarOferta($d);
        $codigo = Cupons::normalizar(is_string($d['codigo'] ?? null) ? $d['codigo'] : '');
        $erro = $this->erroCodigo((int) $p['id_restaurante'], $codigo, $p['id_cupom'] !== null ? (int) $p['id_cupom'] : null);
        if ($erro !== null) {
            $erros['codigo'] = $erro;
        }
        if ($p['id_cupom'] !== null && $codigo !== $p['codigo']) {
            $erros['codigo'] = 'O código não muda depois de divulgado. Encerre e comece outra parceria.';
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        // Proposta ainda sem resposta: salvar de novo continua sendo proposta, nunca ativa sem o aceite.
        $menor = $p['status'] === 'proposta' || $v['comissao_tipo'] !== $p['comissao_tipo'] || Numero::centavos((string) $v['comissao_valor']) < Numero::centavos((string) $p['comissao_valor'])
            || ($v['teto_mensal'] !== null && ($p['teto_mensal'] === null || Numero::centavos((string) $v['teto_mensal']) < Numero::centavos((string) $p['teto_mensal'])));
        $this->gravar($id, ['codigo' => $codigo] + $v);
        $novo = $this->buscar($id) ?? $p;
        Auditoria::registrar($autor, $p['status'] === 'pedido' ? 'Parceria aprovada' : 'Parceria alterada', $p['influenciador'] . ' (' . $codigo . '): ' . Programa::resumoOferta($v) . '.');
        if ($menor) {
            $this->mudarStatus($novo, 'proposta', null);
            $this->avisarInfluenciador($p, 'Você recebeu uma proposta', 'O restaurante ' . $p['restaurante'] . ' propôs: ' . Programa::resumoOferta($v) . '. Entre para aceitar ou recusar.');
            return Resultado::sucesso('Proposta enviada. O cupom vale assim que o influenciador aceitar os novos valores.', $id);
        }
        if ($p['status'] === 'pausada') {
            $this->sincronizarCupom($novo);
            $this->registrarValores($novo);
            return Resultado::sucesso('Valores salvos. A parceria continua pausada.', $id);
        }
        $this->ativar($novo);
        if ($p['status'] !== 'ativa') {
            $this->avisarInfluenciador($p, 'Parceria aprovada!', 'O restaurante ' . $p['restaurante'] . ' aprovou sua parceria. Seu cupom ' . $codigo . ' já está valendo.');
        }
        return Resultado::sucesso($p['status'] === 'ativa' ? 'Valores salvos. Valem para as próximas vendas.' : 'Parceria aprovada. O cupom ' . $codigo . ' já está valendo.', $id);
    }

    /** recusar | pausar | retomar | encerrar */
    public function acao(?int $idRestaurante, int $id, string $acao, string $motivo, UsuarioLogado $autor): Resultado
    {
        $p = $this->buscar($id, $idRestaurante);
        $de = ['recusar' => ['pedido'], 'pausar' => ['ativa'], 'retomar' => ['pausada'], 'encerrar' => ['ativa', 'pausada', 'proposta']][$acao] ?? [];
        if ($p === null || !in_array($p['status'], $de, true)) {
            return Resultado::falha('Esta parceria mudou. Confira a situação e tente de novo.');
        }
        if ($acao === 'retomar' && $idRestaurante !== null && (int) $p['pausada_adm'] === 1) {
            return Resultado::falha('Esta parceria foi pausada pela administração. Fale com o suporte.');
        }
        $motivo = mb_substr(trim($motivo), 0, 200);
        if ($acao === 'retomar') {
            $this->ativar($p);
        } else {
            $this->mudarStatus($p, ['recusar' => 'recusada', 'pausar' => 'pausada', 'encerrar' => 'encerrada'][$acao], $motivo !== '' ? $motivo : null, $idRestaurante === null ? 1 : 0);
        }
        $feito = ['recusar' => 'recusada', 'pausar' => 'pausada', 'retomar' => 'ativa de novo', 'encerrar' => 'encerrada'][$acao];
        Auditoria::registrar($autor, 'Parceria ' . $feito, $p['influenciador'] . ' (' . $p['codigo'] . ')' . ($motivo !== '' ? '. Motivo: ' . $motivo : '') . '.');
        $this->avisarInfluenciador($p, 'Sua parceria com ' . $p['restaurante'], 'Sua parceria com ' . $p['restaurante'] . ' (cupom ' . $p['codigo'] . ') está ' . $feito . '.' . ($motivo !== '' ? ' Motivo: ' . $motivo : ''));
        return Resultado::sucesso('Parceria ' . $feito . '.');
    }

    /** @return list<array<string,mixed>> */
    public function doRestaurante(int $idRestaurante): array
    {
        return $this->lista('p.id_restaurante = ?', [$idRestaurante]);
    }

    /** @return list<array<string,mixed>> */
    public function todas(): array
    {
        return $this->lista('1 = 1', []);
    }

    public function pedidosAbertos(int $idRestaurante): int
    {
        $q = $this->db->prepare("SELECT COUNT(*) FROM influenciador_parcerias WHERE id_restaurante = ? AND status = 'pedido'");
        $q->execute([$idRestaurante]);
        return (int) $q->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $id, ?int $idRestaurante = null): ?array
    {
        return $this->lista('p.id = ?' . ($idRestaurante !== null ? ' AND p.id_restaurante = ?' : ''), $idRestaurante !== null ? [$id, $idRestaurante] : [$id])[0] ?? null;
    }

    /** @param list<mixed> $p @return list<array<string,mixed>> */
    private function lista(string $onde, array $p): array
    {
        $q = $this->db->prepare("SELECT p.*, r.nome AS restaurante, r.slug, r.logo_path, r.cidade AS restaurante_cidade, i.nome AS influenciador, i.rede, i.email, i.status AS conta,
                (SELECT COUNT(*) FROM influenciador_lancamentos l WHERE l.id_parceria = p.id AND l.tipo = 'comissao') AS vendas,
                (SELECT COALESCE(SUM(l.venda), 0) FROM influenciador_lancamentos l WHERE l.id_parceria = p.id AND l.tipo = 'comissao') AS vendido,
                (SELECT COALESCE(SUM(l.valor), 0) FROM influenciador_lancamentos l WHERE l.id_parceria = p.id) AS comissao,
                (SELECT COUNT(*) FROM pedidos x WHERE x.id_cupom = p.id_cupom AND x.id_restaurante = p.id_restaurante AND x.status = 'cancelado') AS cancelados
            FROM influenciador_parcerias p JOIN restaurantes r ON r.id = p.id_restaurante JOIN influenciadores i ON i.id = p.id_influenciador
            WHERE $onde ORDER BY FIELD(p.status, 'pedido', 'proposta', 'ativa', 'pausada', 'encerrada', 'recusada'), p.id DESC LIMIT 500");
        $q->execute($p);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ---------- Internos ---------- */

    /** @param array<string,mixed> $p */
    private function ativar(array $p): void
    {
        $this->db->beginTransaction();
        try {
            $p['status'] = 'ativa';
            $p['id_cupom'] = $this->sincronizarCupom($p);
            $this->gravar((int) $p['id'], ['status' => 'ativa', 'id_cupom' => $p['id_cupom'], 'motivo' => null, 'pausada_adm' => 0]);
            $this->registrarValores($p);
            $this->db->commit();
        } catch (Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
    }

    /** O cupom do restaurante com os valores da parceria: e ele que o cardapio, o caixa e o garcom usam. @param array<string,mixed> $p */
    private function sincronizarCupom(array $p): int
    {
        $v = [$p['codigo'], $p['desconto_tipo'], $p['desconto_valor'], $p['pedido_minimo'], $p['limite_usos'], (int) $p['um_por_cliente'], $p['status'] === 'ativa' ? 1 : 0];
        if ($p['id_cupom'] !== null) {
            $this->db->prepare('UPDATE cupons SET codigo = ?, tipo = ?, valor = ?, pedido_minimo = ?, limite_usos = ?, um_por_cliente = ?, ativo = ? WHERE id = ? AND id_restaurante = ?')->execute([...$v, $p['id_cupom'], $p['id_restaurante']]);
            return (int) $p['id_cupom'];
        }
        $this->db->prepare('INSERT INTO cupons (codigo, tipo, valor, pedido_minimo, limite_usos, um_por_cliente, ativo, id_restaurante) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$v, $p['id_restaurante']]);
        return (int) $this->db->lastInsertId();
    }

    /** Guarda a comissao que vale a partir de agora (so se mudou). @param array<string,mixed> $p */
    private function registrarValores(array $p): void
    {
        $q = $this->db->prepare('SELECT comissao_tipo, comissao_valor FROM influenciador_valores WHERE id_parceria = ? ORDER BY vale_de DESC, id DESC LIMIT 1');
        $q->execute([$p['id']]);
        $ultimo = $q->fetch(PDO::FETCH_ASSOC);
        if ($ultimo === false || $ultimo['comissao_tipo'] !== $p['comissao_tipo'] || Numero::centavos((string) $ultimo['comissao_valor']) !== Numero::centavos((string) $p['comissao_valor'])) {
            $this->db->prepare('INSERT INTO influenciador_valores (id_restaurante, id_parceria, comissao_tipo, comissao_valor, vale_de) VALUES (?, ?, ?, ?, ?)')
                ->execute([$p['id_restaurante'], $p['id'], $p['comissao_tipo'], $p['comissao_valor'], date('Y-m-d H:i:s')]);
        }
    }

    /** Qualquer situacao que nao seja "ativa" desliga o cupom na hora. @param array<string,mixed> $p */
    private function mudarStatus(array $p, string $status, ?string $motivo, int $adm = 0): void
    {
        $this->db->beginTransaction();
        try {
            $this->gravar((int) $p['id'], ['status' => $status, 'motivo' => $motivo, 'pausada_adm' => $adm]);
            if ($p['id_cupom'] !== null) {
                $this->db->prepare('UPDATE cupons SET ativo = 0 WHERE id = ? AND id_restaurante = ?')->execute([$p['id_cupom'], $p['id_restaurante']]);
            }
            $this->db->commit();
        } catch (Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
    }

    /** @param array<string,mixed> $v */
    private function gravar(int $id, array $v): void
    {
        $this->db->prepare('UPDATE influenciador_parcerias SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($v))) . ' WHERE id = ?')->execute([...array_values($v), $id]);
    }

    private function erroCodigo(int $idRestaurante, string $codigo, ?int $idCupom): ?string
    {
        if (strlen($codigo) < 3 || strlen($codigo) > 20) {
            return 'Use de 3 a 20 letras ou números (ex.: ANA10).';
        }
        $q = $this->db->prepare('SELECT 1 FROM cupons WHERE id_restaurante = ? AND codigo = ? AND id <> ?');
        $q->execute([$idRestaurante, $codigo, $idCupom ?? 0]);
        return $q->fetchColumn() === false ? null : 'Este código já existe neste restaurante. Escolha outro.';
    }

    /** Influenciador que trabalha no proprio restaurante: nao impede, mas o gerente e o adm veem o aviso. @param array<string,mixed> $conta */
    private function alertaEquipe(array $conta, int $idRestaurante): ?string
    {
        $q = $this->db->prepare("SELECT nome FROM `user` WHERE id_restaurante = ? AND excluido_em IS NULL AND (email = ? OR (whatsapp IS NOT NULL AND whatsapp = ?) OR (cpf IS NOT NULL AND cpf = ?)) LIMIT 1");
        $q->execute([$idRestaurante, $conta['email'], $conta['whatsapp'], Cripto::decifrar((string) $conta['cpf_cifrado'])]);
        $nome = $q->fetchColumn();
        return $nome === false ? null : 'Mesmos dados de ' . $nome . ', da equipe deste restaurante.';
    }

    /** @param array<string,mixed> $p */
    private function avisarInfluenciador(array $p, string $assunto, string $texto): void
    {
        Mailer::agendar((string) $p['email'], $assunto . ' · ' . marca() . ' Parceiros', 'Olá, ' . explode(' ', (string) $p['influenciador'])[0] . "!\n\n" . $texto . "\n\n" . Programa::url('/inicio') . "\n");
    }
}
