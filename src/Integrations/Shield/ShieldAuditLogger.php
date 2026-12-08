<?php

declare(strict_types=1);

namespace AuditLog\Integrations\Shield;

use AuditLog\Config\AuditLog as AuditLogConfig;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

final class ShieldAuditLogger
{
    /**
     * @param array<string, mixed> $newValues
     * @param array<string, mixed> $context
     * @param array<string, mixed> $oldValues
     */
    public static function record(
        string $event,
        int|string|null $userId,
        array $newValues = [],
        array $context = [],
        array $oldValues = [],
        ?BaseConnection $db = null,
    ): void {
        $action = AuditLogConfig::SHIELD_AUDIT_ACTIONS[$event] ?? null;

        if ($action === null) {
            throw new InvalidArgumentException('Unsupported Shield audit event: ' . $event);
        }

        $config = config('AuditLog');
        $table  = config('Auth')->tables['users'] ?? 'users';
        $db ??= db_connect($config->searchDatabaseGroup);
        $auditLog = service('auditLog');

        if (! $auditLog->shouldRecord($action, $table)) {
            return;
        }

        $auditLog->recordCustomAction(
            $action,
            $table,
            $userId,
            $newValues,
            ['source' => 'codeigniter-shield', ...$context],
            $db,
            $oldValues,
        );
    }
}
