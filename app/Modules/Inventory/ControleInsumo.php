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
        return Config::get('INSUMO_SEM_CONTROLE_ATIVO', '0') === '1'
            && Esquema::tem($db, 'insumo_sem_controle');
    }

    /** Compatibilidade: flags ausentes em dados antigos equivalem a controle ligado. */
    public static function contabiliza(array $linha): bool
    {
        return (int) ($linha['insumo_controla_estoque'] ?? 1) === 1
            && (int) ($linha['linha_controla_estoque'] ?? 1) === 1;
    }
}
