<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use Cardapim\Shared\Seguranca\Cripto;
use PDO;
use RuntimeException;

final class MetaOtpRepository
{
    private const CHAVE = 'meta_otp_global';

    public function __construct(private readonly PDO $db)
    {
    }

    public function buscar(): ?array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $q->execute([self::CHAVE]);
        $valor = $q->fetchColumn();
        if ($valor === false) {
            return null;
        }
        $dados = json_decode(Cripto::decifrar((string) $valor), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($dados)) {
            throw new RuntimeException('Configuração Meta inválida.');
        }
        return $dados;
    }

    public function salvar(array $dados): void
    {
        $valor = Cripto::cifrar(json_encode($dados, JSON_THROW_ON_ERROR));
        $q = $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', ?) ON DUPLICATE KEY UPDATE valor = ?");
        $q->execute([self::CHAVE, $valor, 'Meta Cloud API para autenticacao (cifrada)', $valor]);
    }
}
