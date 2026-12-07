<?php

declare(strict_types=1);

namespace Cardapim\Core;

use PDO;
use RuntimeException;

final class Database
{
    private static ?PDO $connection = null;
    private static ?\Throwable $failure = null;
    private static bool $contaDeMigracao = false;

    /**
     * Scripts de linha de comando que mudam a estrutura do banco (migrations) usam a conta
     * DB_MIGRATE_USERNAME, que tem CREATE/ALTER. O site continua com DB_USERNAME, que so le e
     * grava dados. Sem DB_MIGRATE_USERNAME no .env, tudo segue com a conta do site (como antes).
     */
    public static function usarContaDeMigracao(): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Conta de migracao disponivel apenas na linha de comando.');
        }
        self::$contaDeMigracao = true;
        self::$connection = null;
        self::$failure = null;
    }

    /**
     * Uma conexao por requisicao. Se a primeira tentativa falhar, a mesma falha e
     * reaproveitada para nao somar varios timeouts na mesma pagina.
     */
    public static function connect(): PDO
    {
        if (self::$connection !== null) {
            return self::$connection;
        }
        if (self::$failure !== null) {
            throw self::$failure;
        }
        try {
            return self::$connection = self::open();
        } catch (\Throwable $exception) {
            self::$failure = $exception;
            throw $exception;
        }
    }

    /** Conexao nova e independente, para processos longos (servidor de tempo real) reconectarem. */
    public static function novaConexao(): PDO
    {
        return self::open();
    }

    private static function open(): PDO
    {
        $file = dirname(__DIR__, 2) . '/.env';
        $environment = is_file($file) ? parse_ini_file($file, false, INI_SCANNER_RAW) : [];
        if (!is_array($environment)) {
            throw new RuntimeException('Arquivo de configuracao do banco invalido.');
        }

        $get = static function (string $key, string $default = '') use ($environment): string {
            $value = getenv($key);
            return $value === false ? (string) ($environment[$key] ?? $default) : $value;
        };

        $host = $get('DB_HOST', '127.0.0.1');
        $port = $get('DB_PORT', '3306');
        $name = $get('DB_DATABASE');
        $user = $get('DB_USERNAME');
        $password = $get('DB_PASSWORD');
        if (self::$contaDeMigracao && $get('DB_MIGRATE_USERNAME') !== '') {
            $user = $get('DB_MIGRATE_USERNAME');
            $password = $get('DB_MIGRATE_PASSWORD');
        }

        if ($host === '' || $name === '' || $user === '' || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('Configuracao de banco incompleta.');
        }

        return new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int) $port, $name),
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ],
        );
    }
}
