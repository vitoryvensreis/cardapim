<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

use Cardapim\Shared\Esquema;
use PDO;

/** Formas de pagamento, modos de pedido (entrega/retirada), areas de entrega e localizacao do restaurante. */
final class EntregaPagamentoRepository
{
    public const PAGAMENTOS = ['pag_pix_online', 'pag_pix_entrega', 'pag_debito', 'pag_credito', 'pag_dinheiro'];
    private const CAMPOS = ['aceita_entrega', 'aceita_retirada', 'entrega_minutos_min', 'entrega_minutos_max', 'retirada_minutos', ...self::PAGAMENTOS];
    /** Pix pela chave (BR Code estatico): colunas da migration 20261205100000. */
    public const PIX_CHAVE = ['pix_chave_tipo', 'pix_chave', 'pix_recebedor', 'pix_cidade', 'pix_whatsapp'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** O Pix pela chave ja existe no banco (codigo publicado antes da migration continua funcionando sem ele). */
    public function pixChaveDisponivel(): bool
    {
        return Esquema::tem($this->db, 'pix_chave');
    }

    /** Formas de medir a distancia das faixas de km. 'trajeto' e o padrao (comportamento anterior). */
    public const CALCULOS = ['trajeto', 'reta'];

    /** A escolha da forma de calculo ja existe no banco (antes da migration tudo funciona como 'trajeto'). */
    public function calculoDistanciaDisponivel(): bool
    {
        return Esquema::tem($this->db, 'calculo_distancia');
    }

    /** 'trajeto' (pelas ruas quando o Google da plataforma esta ligado) ou 'reta'. */
    public function calculoDistancia(int $idRestaurante): string
    {
        if (!$this->calculoDistanciaDisponivel()) {
            return 'trajeto';
        }
        $q = $this->db->prepare('SELECT calculo_distancia FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
        $q->execute([$idRestaurante]);
        $v = $q->fetchColumn();
        return $v === 'reta' ? 'reta' : 'trajeto';
    }

    public function salvarCalculoDistancia(int $idRestaurante, string $calculo): void
    {
        if (!in_array($calculo, self::CALCULOS, true)) {
            throw new \InvalidArgumentException('Forma de cálculo inválida.');
        }
        $existe = $this->db->prepare('SELECT 1 FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
        $existe->execute([$idRestaurante]);
        if ($existe->fetchColumn() !== false) {
            $this->db->prepare('UPDATE restaurante_entrega_pagamento SET calculo_distancia = ?, atualizado_em = CURRENT_TIMESTAMP WHERE id_restaurante = ?')
                ->execute([$calculo, $idRestaurante]);
            return;
        }
        $this->db->prepare('INSERT INTO restaurante_entrega_pagamento (id_restaurante, calculo_distancia) VALUES (?, ?)')->execute([$idRestaurante, $calculo]);
    }

    /** @return list<string> */
    private function campos(): array
    {
        return $this->pixChaveDisponivel() ? [...self::CAMPOS, 'pag_pix_comprovante'] : self::CAMPOS;
    }

    /** @return array<string,mixed> configuracao (padrao tudo desligado se ainda nao salvou) + 'salvo' */
    public function config(int $idRestaurante): array
    {
        $campos = $this->campos();
        $q = $this->db->prepare('SELECT ' . implode(', ', $campos) . ' FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
        $q->execute([$idRestaurante]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $config = ['salvo' => $row !== false, 'pag_pix_comprovante' => 0];
        foreach ($campos as $campo) {
            $v = $row[$campo] ?? null;
            $config[$campo] = str_contains($campo, 'minutos') ? ($v !== null ? (int) $v : null) : (int) ($v ?? 0);
        }
        return $config;
    }

    /** @param array<string,int|null> $c */
    public function salvarConfig(int $idRestaurante, array $c): void
    {
        $campos = $this->campos();
        if (array_key_exists('pix_chave', $c) && $this->pixChaveDisponivel()) {
            $campos = [...$campos, ...self::PIX_CHAVE];
        }
        $valores = array_map(static fn (string $campo) => $c[$campo] ?? null, $campos);
        $existe = $this->db->prepare('SELECT 1 FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
        $existe->execute([$idRestaurante]);
        if ($existe->fetchColumn() !== false) {
            $this->db->prepare('UPDATE restaurante_entrega_pagamento SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $campos))
                . ', atualizado_em = CURRENT_TIMESTAMP WHERE id_restaurante = ?')->execute([...$valores, $idRestaurante]);
            return;
        }
        $this->db->prepare('INSERT INTO restaurante_entrega_pagamento (id_restaurante, ' . implode(', ', $campos) . ') VALUES (?'
            . str_repeat(', ?', count($campos)) . ')')->execute([$idRestaurante, ...$valores]);
    }

    /**
     * Dados do Pix pela chave. 'pronto' = tem tudo para gerar o codigo; 'ligado' = a opcao esta marcada.
     * @return array{tipo:string,chave:string,recebedor:string,cidade:string,whatsapp:string,pronto:bool,ligado:bool}
     */
    public function pixChave(int $idRestaurante): array
    {
        $vazio = ['tipo' => '', 'chave' => '', 'recebedor' => '', 'cidade' => '', 'whatsapp' => '', 'pronto' => false, 'ligado' => false];
        if (!$this->pixChaveDisponivel()) {
            return $vazio;
        }
        $q = $this->db->prepare('SELECT pag_pix_comprovante, ' . implode(', ', self::PIX_CHAVE) . ' FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
        $q->execute([$idRestaurante]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r === false) {
            return $vazio;
        }
        $d = [
            'tipo' => (string) ($r['pix_chave_tipo'] ?? ''), 'chave' => (string) ($r['pix_chave'] ?? ''),
            'recebedor' => (string) ($r['pix_recebedor'] ?? ''), 'cidade' => (string) ($r['pix_cidade'] ?? ''),
            'whatsapp' => (string) ($r['pix_whatsapp'] ?? ''),
        ];
        $pronto = $d['tipo'] !== '' && $d['chave'] !== '' && $d['recebedor'] !== '' && $d['cidade'] !== '';
        return $d + ['pronto' => $pronto, 'ligado' => $pronto && (int) $r['pag_pix_comprovante'] === 1];
    }

    /**
     * O entregador ve no painel dele quanto ganhou em taxas? Padrao sim (sem linha salva ou antes da migration).
     */
    public function entregadorVeValores(int $idRestaurante): bool
    {
        try {
            $q = $this->db->prepare('SELECT entregador_ve_valores FROM restaurante_entrega_pagamento WHERE id_restaurante = ?');
            $q->execute([$idRestaurante]);
            $v = $q->fetchColumn();
        } catch (\PDOException) {
            return true; // coluna ainda nao criada (migration 20261120180000 pendente)
        }
        return $v === false || (int) $v === 1;
    }

    public function salvarEntregadorVeValores(int $idRestaurante, bool $ve): void
    {
        $this->db->prepare('INSERT INTO restaurante_entrega_pagamento (id_restaurante, entregador_ve_valores) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE entregador_ve_valores = VALUES(entregador_ve_valores), atualizado_em = CURRENT_TIMESTAMP')
            ->execute([$idRestaurante, $ve ? 1 : 0]);
    }

    /** @return list<array<string,mixed>> bairros por nome, depois faixas de km em ordem crescente */
    public function areas(int $idRestaurante): array
    {
        $q = $this->db->prepare('SELECT id, tipo, bairro, cidade, raio_km, taxa, pedido_minimo, ativo FROM restaurante_areas_entrega
            WHERE id_restaurante = ? ORDER BY tipo, raio_km, bairro, id');
        $q->execute([$idRestaurante]);
        return array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'ativo' => (int) $a['ativo']] + $a, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed>|null */
    public function area(int $idRestaurante, int $idArea): ?array
    {
        foreach ($this->areas($idRestaurante) as $a) {
            if ($a['id'] === $idArea) {
                return $a;
            }
        }
        return null;
    }

    public function chaveExiste(int $idRestaurante, string $tipo, string $chave, int $ignorarId = 0): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM restaurante_areas_entrega WHERE id_restaurante = ? AND tipo = ? AND chave = ? AND id <> ?');
        $q->execute([$idRestaurante, $tipo, $chave, $ignorarId]);
        return $q->fetchColumn() !== false;
    }

    /** @param array{tipo:string,bairro:?string,cidade:?string,raio_km:?string,chave:string,taxa:string,pedido_minimo:?string} $a */
    public function criarArea(int $idRestaurante, array $a): int
    {
        $this->db->prepare('INSERT INTO restaurante_areas_entrega (id_restaurante, tipo, bairro, cidade, raio_km, chave, taxa, pedido_minimo, ativo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)')->execute([$idRestaurante, $a['tipo'], $a['bairro'], $a['cidade'], $a['raio_km'], $a['chave'], $a['taxa'], $a['pedido_minimo']]);
        $q = $this->db->prepare('SELECT id FROM restaurante_areas_entrega WHERE id_restaurante = ? AND tipo = ? AND chave = ?');
        $q->execute([$idRestaurante, $a['tipo'], $a['chave']]);
        return (int) $q->fetchColumn();
    }

    /** @param array{bairro:?string,cidade:?string,raio_km:?string,chave:string,taxa:string,pedido_minimo:?string} $a */
    public function atualizarArea(int $idRestaurante, int $idArea, array $a): void
    {
        $this->db->prepare('UPDATE restaurante_areas_entrega SET bairro = ?, cidade = ?, raio_km = ?, chave = ?, taxa = ?, pedido_minimo = ?, atualizado_em = CURRENT_TIMESTAMP
            WHERE id = ? AND id_restaurante = ?')->execute([$a['bairro'], $a['cidade'], $a['raio_km'], $a['chave'], $a['taxa'], $a['pedido_minimo'], $idArea, $idRestaurante]);
    }

    public function ativarArea(int $idRestaurante, int $idArea, bool $ativo): void
    {
        $this->db->prepare('UPDATE restaurante_areas_entrega SET ativo = ?, atualizado_em = CURRENT_TIMESTAMP WHERE id = ? AND id_restaurante = ?')
            ->execute([$ativo ? 1 : 0, $idArea, $idRestaurante]);
    }

    public function excluirArea(int $idRestaurante, int $idArea): void
    {
        $this->db->prepare('DELETE FROM restaurante_areas_entrega WHERE id = ? AND id_restaurante = ?')->execute([$idArea, $idRestaurante]);
    }

    /** @return array{latitude:?float,longitude:?float,logradouro:string,numero:string,bairro:string,cidade:string,estado:string,cep:string} */
    public function local(int $idRestaurante): array
    {
        $q = $this->db->prepare('SELECT latitude, longitude, logradouro, numero, bairro, cidade, estado, cep FROM restaurantes WHERE id = ?');
        $q->execute([$idRestaurante]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $temCoord = isset($r['latitude'], $r['longitude']) && $r['latitude'] !== '' && $r['longitude'] !== '';
        return [
            'latitude' => $temCoord ? (float) $r['latitude'] : null,
            'longitude' => $temCoord ? (float) $r['longitude'] : null,
        ] + array_map(static fn ($v): string => (string) ($v ?? ''), array_intersect_key($r, array_flip(['logradouro', 'numero', 'bairro', 'cidade', 'estado', 'cep'])))
          + ['logradouro' => '', 'numero' => '', 'bairro' => '', 'cidade' => '', 'estado' => '', 'cep' => ''];
    }

    public function salvarLocal(int $idRestaurante, ?float $lat, ?float $lon): void
    {
        $this->db->prepare('UPDATE restaurantes SET latitude = ?, longitude = ? WHERE id = ?')->execute([
            $lat !== null ? number_format($lat, 7, '.', '') : null,
            $lon !== null ? number_format($lon, 7, '.', '') : null,
            $idRestaurante,
        ]);
    }
}
