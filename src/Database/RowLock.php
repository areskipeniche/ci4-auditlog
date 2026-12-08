<?php

declare(strict_types=1);

namespace AuditLog\Database;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

final class RowLock
{
    /**
     * Fetch one row with a write lock where the database supports row locking.
     *
     * SQLite serializes competing writes when a transaction is upgraded to a
     * write transaction, so its SELECT statement does not need a lock clause.
     *
     * @return array<string, mixed>|null
     */
    public static function fetchOne(BaseConnection $db, BaseBuilder $builder): ?array
    {
        $sql = $builder->getCompiledSelect();

        if ($db->DBDriver === 'SQLSRV') {
            $sql = preg_replace(
                '/(\bFROM\s+[^\s]+)(?=\s|$)/i',
                '$1 WITH (UPDLOCK, ROWLOCK)',
                $sql,
                1,
                $count,
            );
            if ($count !== 1 || ! is_string($sql)) {
                throw new RuntimeException('Unable to add a SQL Server row lock to the audit query.');
            }
        } elseif (in_array($db->DBDriver, ['MySQLi', 'Postgre', 'OCI8'], true)) {
            $sql .= ' FOR UPDATE';
        } elseif ($db->DBDriver !== 'SQLite3') {
            throw new RuntimeException('Audited writes do not support row locking for database driver ' . $db->DBDriver . '.');
        }

        $result = $db->query($sql);
        if ($result === false) {
            throw new RuntimeException('Unable to lock the row for an audited operation.');
        }

        return $result->getRowArray();
    }
}
