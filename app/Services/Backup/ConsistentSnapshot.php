<?php

namespace App\Services\Backup;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Liest in einem Schnappschuss der Datenbank (Konzept.md "#### Ressourcen": Ein Export ist
 * in sich stimmig, auch wenn währenddessen jemand arbeitet). Eine Lese-Transaktion sieht
 * den Stand ihres ersten Lesezugriffs und keine späteren Änderungen anderer:
 *
 * - SQLite (WAL): jede Transaktion ist ein Schnappschuss; Schreibende warten nicht.
 * - MariaDB/MySQL: REPEATABLE READ (Standard von InnoDB), vor dem Beginn gesetzt.
 * - PostgreSQL: REPEATABLE READ, als erste Anweisung der Transaktion.
 *
 * Geschrieben wird darin nichts; die Transaktion wird am Ende zurückgenommen. Läuft
 * schon eine Transaktion (z. B. in einer Anfrage ohne Queue), wird nur darin gelesen.
 */
class ConsistentSnapshot
{
    private const MYSQL_DRIVERS = ['mysql', 'mariadb'];

    private const PGSQL_DRIVER = 'pgsql';

    private const REPEATABLE_READ = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function read(callable $callback): mixed
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() > 0) {
            return $callback();
        }

        $this->begin($connection);

        try {
            return $callback();
        } finally {
            $connection->rollBack();
        }
    }

    private function begin(Connection $connection): void
    {
        $driver = $connection->getDriverName();

        if (in_array($driver, self::MYSQL_DRIVERS, true)) {
            $connection->statement(self::REPEATABLE_READ);
        }

        $connection->beginTransaction();

        if ($driver === self::PGSQL_DRIVER) {
            $connection->statement(self::REPEATABLE_READ.' READ ONLY');
        }
    }
}
