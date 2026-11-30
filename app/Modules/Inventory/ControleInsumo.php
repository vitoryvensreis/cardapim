<?php

declare(strict_types=1);

namespace Cardapim\Modules\Inventory;

use Cardapim\Core\Config;
use Cardapim\Shared\Esquema;
use PDO;

/**
 * Disponibilidade (ativo) e controle quantitativo sao independentes.
 * A flag operacional protege novas configuracoes, nao a leitura de dados persistidos.
 */
final class ControleInsumo
{
    public static function liberado(PDO $db): bool
    {
        return Config::get('INSUMO_SEM_CONTROLE_ATIVO', '1') === '1'
            && Esquema::tem($db, 'insumo_sem_controle');
    }

    /** Normaliza a linha, mantendo a intencao individual mesmo quando o insumo nao contabiliza. */
    public static function linha(string $texto, mixed $flag, bool $insumoControla, bool $liberado, int $anterior = 1): array
    {
        if ($flag !== null && (!$liberado || !in_array($flag, ['0', '1'], true))) {
            throw new \InvalidArgumentException('Controle da ficha invalido.');
        }
        $controla = $flag === null ? $anterior : (int) $flag;
        if ($texto === '' && ($controla === 0 || !$insumoControla)) {
            return ['quantidade' => null, 'linha_controla_estoque' => 0];
        }
        $m = Quantidade::paraMilesimos($texto);
        if ($m <= 0 || $m > 999_999_999_999) {
            throw new \InvalidArgumentException('Quantidade invalida.');
        }
        return ['quantidade' => Quantidade::paraDecimal($m), 'linha_controla_estoque' => $controla];
    }

    /** Quantidade potencial da linha; o flag geral sera revalidado sob trava na baixa. */
    public static function consumoPotencial(array $linha): int
    {
        return (int) ($linha['linha_controla_estoque'] ?? 1) === 1
            ? Quantidade::paraMilesimos((string) $linha['quantidade']) : 0;
    }

    /** Compatibilidade: flags ausentes em dados antigos equivalem a controle ligado. */
    public static function contabiliza(array $linha): bool
    {
        return (int) ($linha['insumo_controla_estoque'] ?? 1) === 1
            && (int) ($linha['linha_controla_estoque'] ?? 1) === 1;
    }
}
