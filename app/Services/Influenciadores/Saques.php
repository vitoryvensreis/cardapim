<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Descontos\Desconto;
use Cardapim\Services\Email\Mailer;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Numero;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use PDOException;
use Throwable;

/**
 * Saque: um por mes, do saldo disponivel inteiro. O Pix e feito a mao pelo adm, que registra o codigo da transacao.
 * O saldo e recalculado com a conta travada: dois pedidos ao mesmo tempo nunca tiram mais do que existe.
 */
final class Saques
{
    public const STATUS = ['pedido' => 'Aguardando o Pix', 'pago' => 'Pago', 'recusado' => 'Recusado'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** Por que nao da para sacar agora. null = pode. @param array<string,mixed> $conta @param array<string,int> $saldo */
    public function impedimento(array $conta, array $saldo): ?string
    {
        $minimo = Numero::centavos((string) (new Programa($this->db))->config()['saque_minimo']);
        $q = $this->db->prepare('SELECT 1 FROM influenciador_saques WHERE id_influenciador = ? AND mes_ativo = ?');
        $q->execute([$conta['id'], date('Y-m')]);
        $libera = Conta::pixLiberaEm($conta);
        return match (true) {
            $q->fetchColumn() !== false => 'Você já pediu o saque deste mês. O próximo libera em ' . date('d/m', (int) strtotime('first day of next month')) . '.',
            $conta['email_confirmado_em'] === null => 'Confirme seu e-mail para sacar.',
            $conta['pix_cifrada'] === null => 'Cadastre sua chave Pix para sacar.',
            $libera !== null => 'Você trocou a chave Pix. Por segurança, o saque libera em ' . date('d/m \à\s H:i', $libera) . '.',
            $saldo['disponivel'] < $minimo => 'O saque mínimo é de ' . Numero::reais(Desconto::dec($minimo)) . '. O valor fica guardado até lá.',
            default => null,
        };
    }

    /** @param array<string,mixed> $conta */
    public function pedir(array $conta, string $codigo): Resultado
    {
        $erro = $this->impedimento($conta, (new Comissoes($this->db))->saldo((int) $conta['id']));
        if ($erro !== null) {
            return Resultado::falha($erro);
        }
        if (!(new Conta($this->db))->conferirCodigo((int) $conta['id'], 'saque', $codigo)) {
            return Resultado::falha('Código incorreto ou vencido. Peça outro.', ['codigo' => 'Código incorreto ou vencido.']);
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM influenciadores WHERE id = ? FOR UPDATE');
            $q->execute([$conta['id']]);
            $conta = $q->fetch(PDO::FETCH_ASSOC);
            $saldo = (new Comissoes($this->db))->saldo((int) $conta['id']);
            $erro = $this->impedimento($conta, $saldo);
            if ($erro !== null) {
                $this->db->rollBack();
                return Resultado::falha($erro);
            }
            $mes = date('Y-m');
            $valor = Desconto::dec($saldo['disponivel']);
            $this->db->prepare('INSERT INTO influenciador_saques (id_influenciador, competencia, mes_ativo, valor, pix_tipo, pix_cifrada, pedido_em) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$conta['id'], $mes, $mes, $valor, $conta['pix_tipo'], $conta['pix_cifrada'], date('Y-m-d H:i:s')]);
            $this->db->commit();
        } catch (Throwable $erro) {
            $this->db->rollBack();
            if ($erro instanceof PDOException && $erro->getCode() === '23000') {
                return Resultado::falha('Você já pediu o saque deste mês.');
            }
            throw $erro;
        }
        Mailer::agendar((string) $conta['email'], 'Saque pedido · ' . marca() . ' Parceiros', 'Olá, ' . Conta::primeiroNome($conta) . "!\n\nRecebemos seu pedido de saque de " . Numero::reais($valor) . ". Avisamos quando o Pix for feito.\nSe não foi você, troque sua senha e fale com o suporte agora.\n");
        return Resultado::sucesso('Saque de ' . Numero::reais($valor) . ' pedido. Avisamos por e-mail quando o Pix for feito.');
    }

    /* ---------- Adm ---------- */

    public function pagar(int $id, string $codigoPix, UsuarioLogado $autor): Resultado
    {
        $codigoPix = strtoupper(trim($codigoPix));
        if (preg_match('/\A[A-Z0-9._-]{8,80}\z/', $codigoPix) !== 1) {
            return Resultado::falha('Digite o código da transação do Pix (está no comprovante do banco).');
        }
        $s = $this->buscar($id);
        if ($s === null || $s['status'] !== 'pedido') {
            return Resultado::falha('Este saque já foi decidido.');
        }
        // Houve estorno depois do pedido: pagar agora deixaria o saldo negativo.
        if ((new Comissoes($this->db))->saldo((int) $s['id_influenciador'])['disponivel'] < 0) {
            return Resultado::falha('O saldo ficou menor que este saque por causa de um estorno. Recuse o saque e confira a fatura estornada.');
        }
        try {
            $u = $this->db->prepare("UPDATE influenciador_saques SET status = 'pago', codigo_pix = ?, decidido_em = ?, decidido_por = ? WHERE id = ? AND status = 'pedido'");
            $u->execute([$codigoPix, date('Y-m-d H:i:s'), $autor->id, $id]);
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '23000') {
                throw $erro;
            }
            return Resultado::falha('Este código de transação já foi usado em outro repasse. Confira o comprovante.');
        }
        if ($u->rowCount() !== 1) {
            return Resultado::falha('Este saque já foi decidido.');
        }
        Auditoria::registrar($autor, 'Repasse pago', $s['nome'] . ': ' . Numero::reais((string) $s['valor']) . ', transação ' . $codigoPix . '.');
        Mailer::agendar((string) $s['email'], 'Seu Pix foi feito · ' . marca() . ' Parceiros', 'Olá, ' . Conta::primeiroNome($s) . "!\n\nFizemos o Pix de " . Numero::reais((string) $s['valor']) . ".\nCódigo da transação: " . $codigoPix . "\n");
        return Resultado::sucesso('Repasse de ' . Numero::reais((string) $s['valor']) . ' para ' . $s['nome'] . ' registrado.');
    }

    /** Devolve o valor ao saldo e libera outro pedido no mesmo mes. */
    public function recusar(int $id, string $motivo, UsuarioLogado $autor): Resultado
    {
        $motivo = mb_substr(trim($motivo), 0, 200);
        if (mb_strlen($motivo) < 5) {
            return Resultado::falha('Conte o motivo. O influenciador vai ver.');
        }
        $s = $this->buscar($id);
        $u = $this->db->prepare("UPDATE influenciador_saques SET status = 'recusado', mes_ativo = NULL, motivo = ?, decidido_em = ?, decidido_por = ? WHERE id = ? AND status = 'pedido'");
        $u->execute([$motivo, date('Y-m-d H:i:s'), $autor->id, $id]);
        if ($s === null || $u->rowCount() !== 1) {
            return Resultado::falha('Este saque já foi decidido.');
        }
        Auditoria::registrar($autor, 'Repasse recusado', $s['nome'] . ': ' . Numero::reais((string) $s['valor']) . '. Motivo: ' . $motivo . '.');
        Mailer::agendar((string) $s['email'], 'Seu saque não foi feito · ' . marca() . ' Parceiros', 'Olá, ' . Conta::primeiroNome($s) . "!\n\nSeu saque de " . Numero::reais((string) $s['valor']) . ' não foi feito. Motivo: ' . $motivo . "\nO valor voltou para o seu saldo.\n");
        return Resultado::sucesso('Saque recusado. O valor voltou para o saldo.');
    }

    /** Chave completa: so para fazer o Pix, e a consulta fica registrada. */
    public function chaveCompleta(int $id, UsuarioLogado $autor): ?string
    {
        $s = $this->buscar($id);
        if ($s === null || $s['status'] !== 'pedido') {
            return null;
        }
        Auditoria::registrar($autor, 'Chave Pix consultada', 'Repasse #' . $id . ' de ' . $s['nome'] . '.');
        return Cripto::decifrar((string) $s['pix_cifrada']);
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $id): ?array
    {
        return $this->listar('s.id = ?', [$id])[0] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function doInfluenciador(int $id): array
    {
        return $this->listar('s.id_influenciador = ?', [$id]);
    }

    /** @return list<array<string,mixed>> */
    public function todos(): array
    {
        return $this->listar('1 = 1', []);
    }

    /** @param list<mixed> $p @return list<array<string,mixed>> */
    private function listar(string $onde, array $p): array
    {
        $q = $this->db->prepare("SELECT s.*, i.nome, i.email, i.cpf_final, i.status AS conta FROM influenciador_saques s JOIN influenciadores i ON i.id = s.id_influenciador
            WHERE $onde ORDER BY s.status = 'pedido' DESC, s.id DESC LIMIT 500");
        $q->execute($p);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
