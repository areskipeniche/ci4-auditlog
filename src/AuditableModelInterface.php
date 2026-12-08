<?php

declare(strict_types=1);

namespace AuditLog;

use CodeIgniter\Database\BaseConnection;

interface AuditableModelInterface
{
    public function auditTableName(): string;

    public function auditPrimaryKey(): string;

    public function auditDatabase(): BaseConnection;

    /**
     * @param array<string, mixed> $row
     */
    public function auditIsSoftDeleted(array $row): bool;
}
