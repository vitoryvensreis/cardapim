<?php
declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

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

    public function vincular(int $loja, string $waba, string $phone, string $numero, string $token): void
    {
        $cifra = Cripto::cifrar($token);
        // Não usa ON DUPLICATE KEY: uma colisão de ativo de outra loja jamais pode atualizar aquela loja.
        $atual = $this->buscar($loja);
        if ($atual === null) {
            $q = $this->db->prepare('INSERT INTO meta_restaurantes (id_restaurante,waba_id,phone_id,numero,credenciais) VALUES (?,?,?,?,?)');
            $q->execute([$loja,$waba,$phone,$numero,$cifra]);
        } else {
            if ($atual['waba_id'] !== $waba || $atual['phone_id'] !== $phone) {
                throw new \DomainException('Esta loja já tem um número reservado. Procure o suporte para trocar.');
            }
            $q = $this->db->prepare('UPDATE meta_restaurantes SET credenciais=?, numero=?, inscrito=0 WHERE id_restaurante=? AND waba_id=? AND phone_id=?');
            $q->execute([$cifra,$numero,$loja,$waba,$phone]);
        }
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
