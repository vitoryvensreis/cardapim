<?php
declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

use Cardapim\Shared\Esquema;
use Cardapim\Shared\Seguranca\Cripto;
use PDO;

final class MetaRestauranteRepository
{
    public function __construct(private readonly PDO $db) {}

    public function buscar(int $loja): ?array
    {
        $q = $this->db->prepare('SELECT * FROM meta_restaurantes WHERE id_restaurante = ?');
        $q->execute([$loja]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /** $aplicativo = a loja continua usando o WhatsApp Business no celular: o numero ja vem registrado. */
    public function vincular(int $loja, string $waba, string $phone, string $numero, string $token, bool $aplicativo = false, ?int $expira = null): void
    {
        $cifra = Cripto::cifrar($token);
        // Não usa ON DUPLICATE KEY: uma colisão de ativo de outra loja jamais pode atualizar aquela loja.
        $atual = $this->buscar($loja);
        if ($atual === null) {
            $this->db->prepare('INSERT INTO meta_restaurantes (id_restaurante,waba_id,phone_id,numero,credenciais) VALUES (?,?,?,?,?)')
                ->execute([$loja,$waba,$phone,$numero,$cifra]);
        } elseif ($atual['waba_id'] === $waba && $atual['phone_id'] === $phone) {
            $this->db->prepare('UPDATE meta_restaurantes SET credenciais=?, numero=?, inscrito=0 WHERE id_restaurante=? AND waba_id=? AND phone_id=?')
                ->execute([$cifra,$numero,$loja,$waba,$phone]);
        } elseif (empty($atual['credenciais'])) {
            // Desconectou antes: pode trocar de número.
            $this->db->prepare('UPDATE meta_restaurantes SET waba_id=?, phone_id=?, credenciais=?, numero=?, registrado=0, inscrito=0 WHERE id_restaurante=? AND credenciais IS NULL')
                ->execute([$waba,$phone,$cifra,$numero,$loja]);
        } else {
            throw new \DomainException('Esta loja já está conectada a outro número. Desconecte antes de trocar.');
        }
        if (Esquema::tem($this->db, 'meta_oficial')) {
            $agora = date('Y-m-d H:i:s');
            $this->db->prepare('UPDATE meta_restaurantes SET coexistencia=?, registrado=IF(?=1,1,registrado), token_em=?, expira_em=?, verificado_em=?, alerta=NULL WHERE id_restaurante=?')
                ->execute([$aplicativo ? 1 : 0, $aplicativo ? 1 : 0, $agora, self::data($expira), $agora, $loja]);
        }
    }

    private static function data(?int $em): ?string
    {
        return $em === null ? null : date('Y-m-d H:i:s', $em);
    }

    /** Autorizações para conferir hoje; perto do vencimento, a cada 6 horas. @return list<array<string,mixed>> */
    public function paraConferir(int $limite): array
    {
        $q = $this->db->prepare('SELECT * FROM meta_restaurantes WHERE credenciais IS NOT NULL
            AND (verificado_em IS NULL OR verificado_em < ? OR (expira_em < ? AND verificado_em < ?)) ORDER BY verificado_em LIMIT ' . max(1, $limite));
        $q->execute([self::data(time() - 86400), self::data(time() + 15 * 86400), self::data(time() - 6 * 3600)]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function conferida(int $loja): void
    {
        $this->db->prepare('UPDATE meta_restaurantes SET verificado_em=? WHERE id_restaurante=?')->execute([date('Y-m-d H:i:s'),$loja]);
    }

    public function validade(int $loja, ?int $expira): void
    {
        $this->db->prepare('UPDATE meta_restaurantes SET expira_em=? WHERE id_restaurante=?')->execute([self::data($expira),$loja]);
    }

    public function alerta(int $loja, ?string $alerta): void
    {
        $this->db->prepare('UPDATE meta_restaurantes SET alerta=? WHERE id_restaurante=?')->execute([$alerta,$loja]);
    }

    /** false = a loja conectou de novo enquanto renovava: vale a autorização dela. @param array<string,mixed> $conta */
    public function trocarToken(array $conta, string $novo): bool
    {
        $q = $this->db->prepare('UPDATE meta_restaurantes SET credenciais=?, token_em=? WHERE id_restaurante=? AND credenciais=?');
        $q->execute([Cripto::cifrar($novo), date('Y-m-d H:i:s'), (int) $conta['id_restaurante'], $conta['credenciais']]);
        return $q->rowCount() === 1;
    }

    /** @return list<int> */
    public function conectadasNaWaba(string $waba): array
    {
        $q = $this->db->prepare('SELECT id_restaurante FROM meta_restaurantes WHERE waba_id=? AND credenciais IS NOT NULL');
        $q->execute([$waba]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    public function marcar(int $loja, string $campo, array $conta): void
    {
        if (!in_array($campo, ['registrado','inscrito'], true)) {
            throw new \InvalidArgumentException('Campo inválido.');
        }
        $q = $this->db->prepare("UPDATE meta_restaurantes SET $campo=1 WHERE id_restaurante=? AND credenciais=? AND phone_id=?");
        $q->execute([$loja,$conta['credenciais'],$conta['phone_id']]);
    }

    public function desconectar(int $loja): void
    {
        $this->db->prepare('UPDATE meta_restaurantes SET credenciais=NULL, inscrito=0 WHERE id_restaurante=?')->execute([$loja]);
    }

    public function criarEnvio(int $loja, string $phone): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO meta_restaurante_envios (id,id_restaurante,phone_id) VALUES (?,?,?)')->execute([$id,$loja,$phone]);
        return $id;
    }

    public function status(int $loja, string $phone, ?string $id, string $mensagem, int $estado): void
    {
        $hash = hash('sha256', $mensagem);
        if ($id !== null) {
            $q = $this->db->prepare('UPDATE meta_restaurante_envios SET message_hash=COALESCE(message_hash,?), situacao=GREATEST(situacao,?) WHERE id_restaurante=? AND phone_id=? AND id=? AND (message_hash IS NULL OR message_hash=?)');
            $q->execute([$hash,$estado,$loja,$phone,$id,$hash]);
        } else {
            $q = $this->db->prepare('UPDATE meta_restaurante_envios SET situacao=GREATEST(situacao,?) WHERE id_restaurante=? AND phone_id=? AND message_hash=?');
            $q->execute([$estado,$loja,$phone,$hash]);
        }
    }

    public function falha(int $loja, string $id): void
    {
        $this->db->prepare('UPDATE meta_restaurante_envios SET situacao=3 WHERE id_restaurante=? AND id=? AND situacao=0')->execute([$loja,$id]);
    }

    public function recentes(int $loja): array
    {
        $q = $this->db->prepare('SELECT situacao,criado_em FROM meta_restaurante_envios WHERE id_restaurante=? ORDER BY criado_em DESC,id DESC LIMIT 20');
        $q->execute([$loja]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function contasPorWaba(string $waba): array
    {
        $q = $this->db->prepare('SELECT id_restaurante,phone_id FROM meta_restaurantes WHERE waba_id=? AND inscrito=1 AND credenciais IS NOT NULL');
        $q->execute([$waba]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
